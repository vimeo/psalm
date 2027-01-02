<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallTargetsVars;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\MixedMethodCall;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_map;
use function array_merge;
use function array_shift;
use function array_values;
use function count;
use function strtolower;

/**
 * This is a bunch of complex logic to handle the potential for missing methods,
 * use of intersection types and/or mixins, together with handling for fallback magic
 * methods.
 *
 * The happy path (i.e 99% of method calls) is handled in ExistingAtomicMethodCallAnalyzer
 *
 * @internal
 */
final class AtomicMethodCallAnalyzer extends CallAnalyzer
{
    /**
     * The generic bound of a template of the trait a method is declared in, with the type arguments the type the
     * `@use` of the class gives the template has for it: the receiver still has only the methods of the bound
     */
    private static function bindBoundOfTraitTemplateToUse(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        TTemplateParam $template,
        TNamedObject $bound,
    ): TNamedObject {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer) {
            return $bound;
        }

        if (!$codebase->classlike_storage_provider->has($template->defining_class)) {
            return $bound;
        }

        $declared_bound = $codebase->classlike_storage_provider->get($template->defining_class)
            ->template_types[$template->param_name][$template->defining_class] ?? null;

        if ($declared_bound === null) {
            return $bound;
        }

        $use_type = FunctionLikeAnalyzer::bindTraitTemplatesToUse(
            $codebase,
            $source->getFunctionLikeStorage($statements_analyzer),
            $context,
            new Union([$template->replaceAs($declared_bound)]),
        );

        if (!$use_type->isSingleAtomic()) {
            return $bound;
        }

        $use_atomic_type = $use_type->getSingleAtomic();

        if (!$use_atomic_type instanceof TNamedObject
            || !$codebase->classOrInterfaceExists($use_atomic_type->value)
        ) {
            return $bound;
        }

        $extra_types = [];

        foreach ($bound->extra_types as $key => $extra_type) {
            $extra_types[$key] = $extra_type instanceof TNamedObject
                ? self::mapBoundMemberToUse($codebase, $use_atomic_type, $extra_type)
                : $extra_type;
        }

        $mapped_bound = self::mapBoundMemberToUse($codebase, $use_atomic_type, $bound);

        return $extra_types === [] ? $mapped_bound : $mapped_bound->setIntersectionTypes($extra_types);
    }

    /**
     * The member of a bound of a trait template with the type arguments the type of the `@use` has for it, or the
     * member itself where the type is not one of its subtypes or says nothing certain about its arguments
     */
    private static function mapBoundMemberToUse(
        Codebase $codebase,
        TNamedObject $use_atomic_type,
        TNamedObject $member,
    ): TNamedObject {
        if (!TypeExpander::isOrExtends($codebase, $use_atomic_type->value, $member->value)) {
            return $member;
        }

        $input_star_offsets = [];
        $input_unbound_offsets = [];

        $type_params = TemplateStandinTypeReplacer::getMappedGenericTypeParams(
            $codebase,
            $use_atomic_type,
            $member,
            input_star_offsets: $input_star_offsets,
            input_unbound_offsets: $input_unbound_offsets,
        );

        if ($type_params === [] || $input_star_offsets !== [] || $input_unbound_offsets !== []) {
            return $member;
        }

        return $member instanceof TGenericObject
            ? $member->setTypeParams($type_params)
            : new TGenericObject(
                $member->value,
                $type_params,
                is_static: $member->is_static,
                extra_types: $member->extra_types,
                from_docblock: $member->from_docblock,
            );
    }

    /**
     * A bound of a template as the value of an intersection of the template (`T&Foo`): the bound with the other
     * members, or these alone when the bound says nothing of the methods of an object (`mixed`, `object`,
     * `iterable`). A bound that is never an object (`null`, `int`) stays alone.
     *
     * @param non-empty-array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $rest
     * @psalm-pure
     */
    private static function intersectBound(Atomic $bound, array $rest): Atomic
    {
        if (!self::mayBeAnObject($bound)) {
            return $bound;
        }

        if ($bound instanceof TCallable) {
            // an object that is callable
            $bound = new TCallableObject($bound->from_docblock, $bound);
        }

        if (!$bound instanceof TNamedObject
            && !$bound instanceof TTemplateParam
            && !$bound instanceof TObjectWithProperties
            && !$bound instanceof TCallableObject
        ) {
            return self::intersectMembers($rest);
        }

        return $bound->setIntersectionTypes([...$bound->getIntersectionTypes(), ...$rest]);
    }

    /**
     * @param non-empty-array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $rest
     * @psalm-pure
     */
    private static function intersectMembers(
        array $rest,
    ): TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject {
        $first = array_shift($rest);

        return $rest !== [] ? $first->setIntersectionTypes([...$first->getIntersectionTypes(), ...$rest]) : $first;
    }

    /**
     * The receivers a type stands for, one for each type of the union that bounds a template in it: `T of A|B` is
     * called as `A|B` is, `Foo&T` as `(Foo&A)|(Foo&B)`. The templates of each have a single type as their bound.
     *
     * @param bool $is_intersection whether the type is a member of an intersection, or the bound of one
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    public static function splitUnionBounds(Atomic $type, bool $is_intersection = false): array
    {
        if (!$type instanceof TNamedObject
            && !$type instanceof TTemplateParam
            && !$type instanceof TIterable
            && !$type instanceof TCallableObject
            // the methods of a shape are looked up in the classes it is intersected with
            && (!$type instanceof TObjectWithProperties || !array_any(
                $type->extra_types,
                static fn(Atomic $member): bool => $member instanceof TNamedObject,
            ))
        ) {
            return [$type];
        }

        return self::splitUnionBoundsOfMembers($type, $is_intersection);
    }

    /**
     * @return non-empty-list<TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject>
     * @psalm-pure
     */
    private static function splitUnionBoundsOfMembers(
        TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $type,
        bool $is_intersection,
    ): array {
        $receivers = [$type];

        if ($type instanceof TTemplateParam) {
            $is_intersection = $is_intersection || $type->extra_types !== [];
            $bounds = array_values($type->as->getAtomicTypes());

            // `T&Foo` with `T of A|null` is never null
            if ($is_intersection) {
                $bounds = array_values(array_filter($bounds, self::mayBeAnObject(...))) ?: $bounds;
            }

            $split_bounds = array_merge(...array_map(
                static fn(Atomic $bound): array => self::splitUnionBounds($bound, $is_intersection),
                $bounds,
            ));

            if ($split_bounds !== [$type->as->getSingleAtomic()]) {
                $receivers = array_map(
                    static fn(Atomic $bound): TTemplateParam => $type->replaceAs(new Union([$bound])),
                    $split_bounds,
                );
            }
        }

        foreach ($type->extra_types as $key => $member) {
            $split_members = self::splitUnionBoundsOfMembers($member, true);

            if ($split_members === [$member]) {
                continue;
            }

            $receivers_with_member = [];

            foreach ($receivers as $receiver) {
                foreach ($split_members as $split_member) {
                    $receivers_with_member[] = $receiver->setIntersectionTypes(
                        [...$receiver->extra_types, $key => $split_member],
                    );
                }
            }

            $receivers = $receivers_with_member;
        }

        return $receivers;
    }

    /**
     * @psalm-pure
     */
    public static function isTemplateOrIntersectsOne(Atomic $type): bool
    {
        return $type instanceof TTemplateParam
            || (($type instanceof TNamedObject
                    || $type instanceof TObjectWithProperties
                    || $type instanceof TIterable
                    || $type instanceof TCallableObject)
                && array_any(
                    $type->extra_types,
                    static fn(Atomic $member): bool => $member instanceof TTemplateParam,
                ));
    }

    /**
     * @psalm-pure
     */
    private static function mayBeAnObject(Atomic $type): bool
    {
        return $type instanceof TNamedObject
            || $type instanceof TObject
            || $type instanceof TTemplateParam
            || $type instanceof TConditional
            || $type instanceof TMixed
            || $type instanceof TIterable
            || $type instanceof TCallable;
    }

    /**
     * @param  TNamedObject|TTemplateParam|null $static_type
     * @param  list<Atomic> $intersection_siblings the other members of the intersection the receiver is a member of
     * @param non-falsy-string|null $lhs_var_id
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        Union $lhs_type,
        Atomic $lhs_type_part,
        ?Atomic $static_type,
        bool $is_intersection,
        ?string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $inferred_template_result = null,
        array $intersection_siblings = [],
    ): void {
        $members_vars = null;

        self::analyzeMember(
            $statements_analyzer,
            $stmt,
            $codebase,
            $context,
            $lhs_type,
            $lhs_type_part,
            $static_type,
            $is_intersection,
            $lhs_var_id,
            $result,
            $inferred_template_result,
            $intersection_siblings,
            $members_vars,
        );

        // the other members of an intersection receiver were analysed from the context the call starts in, and so
        // was this one: the arguments are evaluated once, and what each member says of a variable holds
        if ($members_vars !== null) {
            $members_vars->endTarget($context);
            $members_vars->endCall($context, $codebase);
        }
    }

    /**
     * @param  TNamedObject|TTemplateParam|null $static_type
     * @param  list<Atomic> $intersection_siblings the other members of the intersection the receiver is a member of
     * @param  CallTargetsVars|null $members_vars the variables of the members of an intersection receiver, the
     *      other members of which were analysed
     * @param non-falsy-string|null $lhs_var_id
     * @psalm-suppress ComplexMethod it's really complex, but unavoidably so
     */
    private static function analyzeMember(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        Union $lhs_type,
        Atomic $lhs_type_part,
        ?Atomic $static_type,
        bool $is_intersection,
        ?string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $inferred_template_result,
        array $intersection_siblings,
        ?CallTargetsVars &$members_vars,
    ): void {
        if ($lhs_type_part instanceof TTemplateParam
            && ($lhs_type_part->extra_types || !$lhs_type_part->as->isMixed())
        ) {
            $template = $lhs_type_part;
            $lhs_type_part = $template->as->getSingleAtomic();

            if ($lhs_type_part instanceof TNamedObject) {
                $lhs_type_part = self::bindBoundOfTraitTemplateToUse(
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $template,
                    $lhs_type_part,
                );
            }

            if ($template->extra_types) {
                $lhs_type_part = self::intersectBound($lhs_type_part, $template->extra_types);
            }

            // a template bounded by another template is bounded by that one's bound
            if ($lhs_type_part instanceof TTemplateParam) {
                self::analyze(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $lhs_type,
                    $lhs_type_part,
                    $static_type,
                    $is_intersection,
                    $lhs_var_id,
                    $result,
                    $inferred_template_result,
                    $intersection_siblings,
                );

                return;
            }

            $lhs_type_part = $lhs_type_part->setFromDocblock(true);
        }

        if ($lhs_type_part instanceof TNamedObject) {
            $lhs_type_part = $codebase->classlikes->withRequiredParentClass($lhs_type_part);
        }

        // an iterable says nothing of the methods of an intersection, the other parts decide
        if ($lhs_type_part instanceof TIterable) {
            $other_parts = array_filter(
                $lhs_type_part->extra_types,
                static fn(Atomic $part): bool => !$part instanceof TIterable,
            );

            if ($other_parts !== []) {
                // last, so that `static` is still iterable
                $other_parts = self::intersectMembers([
                    ...$other_parts,
                    $lhs_type_part->getKey() => $lhs_type_part->setIntersectionTypes([]),
                ]);

                self::analyze(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $lhs_type,
                    $other_parts,
                    $static_type ?? ($other_parts instanceof TNamedObject || $other_parts instanceof TTemplateParam
                        ? $other_parts
                        : null),
                    $is_intersection,
                    $lhs_var_id,
                    $result,
                    $inferred_template_result,
                    $intersection_siblings,
                );

                return;
            }

            if ($is_intersection) {
                return;
            }
        }

        $calls_invoke = $stmt->name instanceof PhpParser\Node\Identifier
            && $stmt->name->toLowerString() === '__invoke';

        if ($lhs_type_part instanceof TCallable) {
            // a string or an array has no methods, an object may have any
            $result->invalid_method_call_types[] = (string) $lhs_type_part;

            if (!$calls_invoke) {
                $result->has_mixed_method_call = true;
                $result->unresolved_target_capabilities = Capabilities::ALL;

                return;
            }

            self::handleCallableObject(
                $statements_analyzer,
                $stmt,
                $context,
                $lhs_type_part,
                $result,
                $inferred_template_result,
            );

            return;
        }

        if ($calls_invoke && $lhs_type_part instanceof TObjectWithProperties) {
            $called_member = CallableTypeComparator::getCalledMember($codebase, $lhs_type_part);

            if ($called_member instanceof TCallableObject) {
                $lhs_type_part = $called_member;
            }
        }

        if ($lhs_type_part instanceof TCallableObject) {
            // only __invoke() is the callable: other methods of a callable object are unknown, as those of an object
            if ($calls_invoke) {
                self::handleCallableObject(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $lhs_type_part->callable,
                    $result,
                    $inferred_template_result,
                );
                return;
            }

            // a part of an intersection: it says nothing of its other methods, the other parts decide
            if ($is_intersection && !$lhs_type_part->extra_types) {
                return;
            }

            // the other parts of `callable-object&Foo` have its other methods
            if ($lhs_type_part->extra_types) {
                $lhs_type_part = self::intersectMembers($lhs_type_part->extra_types);
            }
        }

        // a named member resolves the method: `object{a: int}&Foo` is called as `Foo&object{a: int}` is
        if ($lhs_type_part instanceof TObjectWithProperties) {
            $named_object = $lhs_type_part->getIntersectionWithClassFirst();
            if ($named_object instanceof TNamedObject) {
                $lhs_type_part = $named_object;
                $static_type ??= $lhs_type_part;
            }
        }

        if (!$lhs_type_part instanceof TNamedObject) {
            self::handleInvalidClass(
                $statements_analyzer,
                $codebase,
                $stmt,
                $lhs_type,
                $lhs_type_part,
                $lhs_var_id,
                $context,
                $is_intersection,
                $result,
            );

            return;
        }

        $statements_analyzer->countMixed($context, false);

        $result->has_valid_method_call_type = true;

        $fq_class_name = $lhs_type_part->value;

        $is_mock = ExpressionAnalyzer::isMock($fq_class_name);

        if ($fq_class_name === 'static') {
            $fq_class_name = (string) $context->self;
        }

        if ($is_mock ||
            $context->isPhantomClass($fq_class_name)
        ) {
            // next to a member of an intersection whose class is known, that member decides
            if (!$is_intersection) {
                $result->has_mixed_method_call = true;
                $result->unresolved_target_capabilities = Capabilities::ALL;
            }

            $result->return_type = $stmt->isFirstClassCallable()
                ? Type::combineUnionTypes($result->return_type, Type::getClosure())
                : Type::getMixed();

            self::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);

            return;
        }

        $source = $statements_analyzer->getSource();

        // a docblock can give `$this` a class that does not exist
        if ($lhs_var_id === '$this' && $codebase->classlike_storage_provider->has($fq_class_name)) {
            $does_class_exist = true;
        } else {
            $does_class_exist = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $statements_analyzer,
                $fq_class_name,
                new CodeLocation($source, $stmt->var),
                $context,
                $statements_analyzer->getSuppressedIssues(),
                new ClassLikeNameOptions(true, from_docblock: $lhs_type_part->from_docblock, of_a_value: true),
                $context->check_classes,
            );
        }

        if (!$does_class_exist) {
            $result->has_missing_class = $result->has_missing_class || $does_class_exist === false;
            $result->unresolved_target_capabilities = Capabilities::ALL;

            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $result->check_visibility = $result->check_visibility && !$class_storage->override_method_visibility;

        $intersection_types = $lhs_type_part->getIntersectionTypes();
        // the receiver is a member of the intersection the other members are analysed next to, even when the call
        // goes through its mixin
        $receiver_type_part = $lhs_type_part;

        if (!$stmt->name instanceof PhpParser\Node\Identifier) {
            self::handleUnknownMethodName(
                $statements_analyzer,
                $codebase,
                $stmt,
                $context,
                $lhs_type_part,
                $fq_class_name,
                $class_storage,
                $result,
            );

            return;
        }

        $method_name_lc = strtolower($stmt->name->name);

        $method_id = $codebase->methods->getCalledMethodId($fq_class_name, $method_name_lc, $context->self, false);

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        $naive_method_id = $method_id;

        $name_location = new CodeLocation($source, $stmt->name);
        $collected_location = $codebase->collect_locations ? $name_location : null;

        // this tells us whether or not we can stay on the happy path
        $naive_method_exists = $codebase->methodExists(
            $method_id,
            $context->calling_method_id,
            $collected_location,
            !$context->collect_initializations
                ? $statements_analyzer
                : null,
            $statements_analyzer->getFilePath(),
            false,
            $context->insideUse(),
        );

        if ($naive_method_exists && !$context->collect_initializations) {
            $codebase->methods->addUseOfRecursiveCallResult(
                $codebase,
                $method_id,
                $context,
                $collected_location,
                $statements_analyzer->getFilePath(),
            );
        }

        $fake_method_exists = false;
        // the class whose @mixin the method is found through, as the call goes through its __call()
        $mixin_user_class = null;
        $mixin_user_type_params = null;
        $mixin_method_id = null;
        // the mixin whose `@method` is called
        $pseudo_method_mixin = null;
        // the class using the mixin has no __call(): the method runs on the object as the mixin, which the object may
        // not be
        $runs_on_mixin = false;

        // the caller can't access the method, so PHP calls __call() of the class, which forwards to its mixins
        $hidden_by_magic_call = $naive_method_exists
            && isset($class_storage->declaring_method_ids['__call'])
            && !MethodAnalyzer::isMethodVisible($method_id, $context, $statements_analyzer);

        // what a return type provider of the class gives the call through __call(), asked once
        $return_type_provider_asked = $hidden_by_magic_call && !$stmt->isFirstClassCallable();
        $provided_return_type = $return_type_provider_asked
            ? MethodCallReturnTypeFetcher::getReturnTypeOfProvider(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null,
            )
            : null;

        if (!$naive_method_exists || $hidden_by_magic_call) {
            // if the method doesn't exist we check for any method existence providers
            if (!$naive_method_exists && $codebase->methods->existence_provider->has($fq_class_name)) {
                $method_exists = $codebase->methods->existence_provider->doesMethodExist(
                    $fq_class_name,
                    $method_id->method_name,
                    $statements_analyzer,
                    null,
                );

                if ($method_exists) {
                    $fake_method_exists = true;
                }
            }

            // a `@method` of the class, of its parent classes or of its interfaces, a method an existence provider
            // adds to the class, or a return type a provider of the class gives the call through __call(), wins over
            // its mixins, and so does a method another member of an intersection receiver declares, as PHP calls it
            // without reaching __call()
            if (!$fake_method_exists
                && MissingMethodCallHandler::findPseudoMethodAndClassStorages(
                    $codebase,
                    $class_storage,
                    $method_name_lc,
                ) === null
                && $provided_return_type === null
                && !self::hasVisibleIntersectionMethod(
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $method_id,
                    [...$intersection_siblings, ...array_values($intersection_types)],
                )
            ) {
                [$mixin, $mixin_method_exists] = self::findMixinWithMethod(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $class_storage,
                    $lhs_type_part,
                    $method_name_lc,
                    $lhs_var_id === '$this',
                );

                if ($mixin !== null) {
                    if ($mixin_method_exists || $class_storage->is_interface) {
                        $runs_on_mixin = !isset($class_storage->declaring_method_ids['__call']);
                        $mixin_user_class = $fq_class_name;
                        $mixin_user_type_params = $lhs_type_part instanceof TGenericObject
                            ? $lhs_type_part->type_params
                            : null;
                        // a provider of the interface types a `@method` of its mixin first, as it does a method the
                        // mixin declares (see MethodCallReturnTypeFetcher::fetch()); the mixin's provider comes next
                        $provided_return_type = !$mixin_method_exists && !$stmt->isFirstClassCallable()
                            ? MethodCallReturnTypeFetcher::getReturnTypeOfProvider(
                                $statements_analyzer,
                                $stmt,
                                $context,
                                $method_id,
                                $mixin_user_type_params,
                            )
                            : null;
                        $return_type_provider_asked = $provided_return_type !== null;
                        ['type' => $lhs_type_part, 'storage' => $class_storage] = $mixin;
                        $fq_class_name = $class_storage->name;
                        $method_id = new MethodIdentifier($fq_class_name, $method_name_lc);
                        $mixin_method_id = $method_id;
                        $naive_method_exists = $mixin_method_exists;

                        // an interface has no __call(): a `@method` of its mixin goes through the mixin's
                        if (!$mixin_method_exists) {
                            $naive_method_id = $method_id;
                        }
                    } else {
                        // the call goes through the __call() of the class, with `$this` the class
                        $pseudo_method_mixin = $mixin;
                    }
                }
            }
        }

        $all_intersection_return_type = null;
        $all_intersection_existent_method_ids = [];
        $intersects_with_missing_class = false;

        // intersection types are also fun, they also complicate matters
        if ($intersection_types) {
            $members_vars = CallTargetsVars::startCall($context, count($intersection_types) + 1, true);

            [$all_intersection_return_type, $all_intersection_existent_method_ids, $intersects_with_missing_class]
                = self::getIntersectionReturnType(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $lhs_type,
                    $lhs_type_part,
                    $receiver_type_part,
                    $lhs_var_id,
                    $result,
                    $intersection_types,
                    $intersection_siblings,
                    $members_vars,
                );

            // this member is analysed last
            $members_vars?->startTarget($context);
        }

        // `static` in what a `@method` returns: a template is still itself, unless the call goes to its mixin
        $pseudo_method_static_type = $static_type instanceof TTemplateParam && $mixin_user_class === null
            ? $static_type
            : $lhs_type_part;

        if (!$naive_method_exists || !MethodAnalyzer::isMethodVisible($method_id, $context, $statements_analyzer)) {
            $interface_has_method = false;

            if ($class_storage->abstract && $class_storage->class_implements) {
                foreach ($class_storage->class_implements as $interface_fqcln_lc => $_) {
                    $interface_storage = $codebase->classlikes->getStorageFor($interface_fqcln_lc);

                    if ($interface_storage && isset($interface_storage->methods[$method_name_lc])) {
                        $interface_has_method = true;
                        $fq_class_name = $interface_storage->name;
                        $method_id = new MethodIdentifier(
                            $fq_class_name,
                            $method_name_lc,
                        );
                        break;
                    }
                }
            }

            if (!$interface_has_method
                && !$all_intersection_existent_method_ids
                && $codebase->methodExists(
                    new MethodIdentifier($fq_class_name, '__call'),
                    $context->calling_method_id,
                    $collected_location,
                    !$context->collect_initializations
                        ? $statements_analyzer
                        : null,
                    $statements_analyzer->getFilePath(),
                    true,
                    $context->insideUse(),
                )
            ) {
                // the call goes through __call(), which returns a reference only if it is declared to
                if ($codebase->methods->getMethodReturnsByRef(new MethodIdentifier($fq_class_name, '__call'))) {
                    $result->returns_by_ref = true;
                } else {
                    $result->returns_by_value = true;
                }

                $new_call_context = MissingMethodCallHandler::handleMagicMethod(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $stmt->name,
                    $method_id,
                    $class_storage,
                    $context,
                    $all_intersection_return_type,
                    $result,
                    $lhs_type_part,
                    $pseudo_method_static_type,
                    $lhs_var_id,
                    $pseudo_method_mixin,
                    $provided_return_type,
                    $return_type_provider_asked,
                    $runs_on_mixin,
                );

                if (!$new_call_context) {
                    return;
                }

                $method_id = $new_call_context->method_id;
                $args = $new_call_context->args;
            }
        }

        $cased_method_id = $fq_class_name . '::' . $stmt->name->name;

        // on an object of a class extending this one, `$this->` runs the method of that class, but `self::` the one of
        // this class. What a constructor initialises is read for each class extending this one: the issues of its body
        // are the same for all of them.
        if ($lhs_var_id === '$this'
            && $context->self
            && $fq_class_name !== $context->self
            && (!$codebase->classExtends($fq_class_name, $context->self)
                || (DataFlowNode::$body_suffix === null
                    && (self::isCallOfNamedClass($stmt) || self::collectsInitializations($statements_analyzer))))
            && $codebase->methodExists(
                new MethodIdentifier($context->self, $method_name_lc),
            )
        ) {
            $method_id = new MethodIdentifier($context->self, $method_name_lc);
            $cased_method_id = $context->self . '::' . $stmt->name->name;
            $fq_class_name = $context->self;
        }

        $corrected_method_exists = ($naive_method_exists && $method_id === $naive_method_id)
            || ($method_id !== $naive_method_id
                && $codebase->methodExists($method_id, $context->calling_method_id, $collected_location));

        if (!$corrected_method_exists
            || ($codebase->config->use_phpdoc_method_without_magic_or_parent
                && isset($class_storage->pseudo_methods[$method_name_lc]))
        ) {
            // the missing class may have the method
            if ($intersects_with_missing_class && !$all_intersection_existent_method_ids) {
                $result->has_missing_class = true;
                $result->unresolved_target_capabilities = Capabilities::ALL;

                return;
            }

            MissingMethodCallHandler::handleMissingOrMagicMethod(
                $statements_analyzer,
                $codebase,
                $stmt,
                $stmt->name,
                $method_id,
                $codebase->interfaceExists($fq_class_name, null, $context),
                $context,
                $all_intersection_return_type,
                $all_intersection_existent_method_ids,
                $intersection_types
                    ? '(' . $lhs_type_part->getId() . ')'  . '::' . $stmt->name->name
                    : $cased_method_id,
                $result,
                $lhs_type_part,
                $pseudo_method_static_type,
            );

            // the body of a `@method` or of the method of another member of the intersection is not known to return the
            // same value each time
            if ($all_intersection_existent_method_ids || isset($result->existent_method_ids[(string) $method_id])) {
                MethodCallPurityAnalyzer::markUnmemoizable($stmt, $result);
            }

            return;
        }

        // PHP iterates a native Traversable without the methods foreach is analysed as calling
        if (!$context->inside_type_only_call) {
            MethodAnalyzer::checkMethodAvailability(
                $codebase,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
                false,
                $context,
            );
        }

        $return_type_candidate = ExistingAtomicMethodCallAnalyzer::analyze(
            $statements_analyzer,
            $stmt,
            $stmt->name,
            $name_location,
            $args,
            $codebase,
            $context,
            $lhs_type_part,
            $static_type,
            $lhs_var_id,
            $method_id,
            $result,
            $inferred_template_result,
            $method_id === $mixin_method_id ? $mixin_user_class : null,
            self::getIntersectionMethodIds(
                $codebase,
                $method_id,
                [...$intersection_siblings, ...array_values($intersection_types)],
            ),
            $mixin_user_type_params,
            $runs_on_mixin,
        );

        if ($result->check_visibility) {
            MethodVisibilityAnalyzer::analyze(
                $method_id,
                $context,
                $statements_analyzer,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        self::updateResultReturnType(
            $result,
            $return_type_candidate,
            $all_intersection_return_type,
            $codebase,
        );
    }

    /**
     * Whether the code, or the one around the closure it is in, is followed to collect the properties a constructor
     * initialises
     *
     * @psalm-mutation-free
     */
    private static function collectsInitializations(StatementsAnalyzer $statements_analyzer): bool
    {
        $source = $statements_analyzer;

        while ($source instanceof StatementsAnalyzer) {
            if ($source->collects_initializations) {
                return true;
            }

            $function_like = $source->getSource();
            $source = $function_like instanceof ClosureAnalyzer ? $function_like->getSource() : null;
        }

        return false;
    }

    /**
     * Whether $stmt stands for a static call of `self` or of a class, which runs the method of that class
     *
     * @psalm-mutation-free
     */
    private static function isCallOfNamedClass(PhpParser\Node\Expr\MethodCall $stmt): bool
    {
        /** @var PhpParser\Node\Expr\StaticCall|null $static_call set by AtomicStaticCallAnalyzer */
        $static_call = $stmt->getAttribute(self::FORWARDED_STATIC_CALL_ATTRIBUTE);

        return $static_call !== null
            && $static_call->class instanceof PhpParser\Node\Name
            && $static_call->class->toLowerString() !== 'static';
    }

    /**
     * A call of a method whose name isn't known, `$object->$name()`
     */
    private static function handleUnknownMethodName(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        TNamedObject $lhs_type_part,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        if (!$context->ignore_variable_method) {
            $codebase->analyzer->addMixedMemberName(
                strtolower($fq_class_name) . '::',
                $context->calling_method_id ?: $statements_analyzer->getFileName(),
            );
        }

        if ($stmt->isFirstClassCallable()) {
            $result->return_type = Type::combineUnionTypes($result->return_type, Type::getClosure());

            return;
        }

        self::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result);

        $intersection_types = $lhs_type_part->getIntersectionTypes();

        $unknown_method_capabilities = MethodCallPurityAnalyzer::getUnknownMethodCapabilities(
            $statements_analyzer,
            $stmt->var,
            $class_storage,
            $intersection_types,
        );

        $result->unresolved_target_capabilities |= $unknown_method_capabilities;

        $statements_analyzer->signalMutation(
            ByRefArgumentAnalyzer::adjustUnknownParamsCapabilities(
                $statements_analyzer,
                $context,
                $unknown_method_capabilities,
                $stmt->getArgs(),
            ),
            $context,
            'method '
                . ($intersection_types ? '(' . (string) $lhs_type_part . ')' : $class_storage->name)
                . '::{unknown}',
            ImpureMethodCall::class,
            $stmt,
        );

        // the name may be that of no method of the class
        $result->magic_call_classes[$fq_class_name . '::{unknown}'] = $fq_class_name;

        $result->return_type = Type::getMixed();
    }

    /**
     * @param  TNamedObject|TTemplateParam $lhs_type_part
     * @param  TNamedObject|TTemplateParam $receiver_type_part
     * @param   array<string, Atomic> $intersection_types
     * @param   list<Atomic> $intersection_siblings
     * @param non-falsy-string|null $lhs_var_id
     * @return  array{?Union, array<string, bool>, bool} the last one is whether the class of a member is missing
     */
    private static function getIntersectionReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        Union $lhs_type,
        Atomic $lhs_type_part,
        Atomic $receiver_type_part,
        ?string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        array $intersection_types,
        array $intersection_siblings,
        ?CallTargetsVars $members_vars,
    ): array {
        $all_intersection_return_type = null;
        $all_intersection_existent_method_ids = [];
        $intersects_with_missing_class = false;

        foreach ($intersection_types as $key => $intersection_type) {
            $siblings = $intersection_types;
            unset($siblings[$key]);

            $members_vars?->startTarget($context);

            $intersection_result = clone $result;

            /** @var ?Union $intersection_result->return_type */
            $intersection_result->return_type = null;
            $intersection_result->existent_method_ids = [];
            $intersection_result->has_missing_class = false;

            self::analyze(
                $statements_analyzer,
                $stmt,
                $codebase,
                $context,
                $lhs_type,
                $intersection_type,
                $lhs_type_part,
                true,
                $lhs_var_id,
                $intersection_result,
                null,
                [
                    $receiver_type_part->setIntersectionTypes([]),
                    ...array_values($siblings),
                    ...$intersection_siblings,
                ],
            );

            $members_vars?->endTarget($context);

            $result->returns_by_ref = $intersection_result->returns_by_ref;
            $result->returns_by_value = $intersection_result->returns_by_value;
            $result->has_valid_method_call_type = $intersection_result->has_valid_method_call_type;
            $result->has_mixed_method_call = $intersection_result->has_mixed_method_call;
            $result->invalid_method_call_types = $intersection_result->invalid_method_call_types;
            $result->check_visibility = $intersection_result->check_visibility;
            $result->too_many_arguments = $intersection_result->too_many_arguments;
            $result->too_many_arguments_method_ids = $intersection_result->too_many_arguments_method_ids;
            $result->magic_call_classes += $intersection_result->magic_call_classes;
            // the object has one method, which does no more than any part of its type allows
            $result->target_may_have_effect = $intersection_result->target_may_have_effect;
            $intersects_with_missing_class = $intersects_with_missing_class
                || $intersection_result->has_missing_class;

            $all_intersection_existent_method_ids = array_merge(
                $all_intersection_existent_method_ids,
                $intersection_result->existent_method_ids,
            );

            if ($intersection_result->return_type) {
                if (!$all_intersection_return_type || $all_intersection_return_type->isMixed()) {
                    $all_intersection_return_type = $intersection_result->return_type;
                } else {
                    $all_intersection_return_type = Type::intersectUnionTypes(
                        $all_intersection_return_type,
                        $intersection_result->return_type,
                        $codebase,
                    ) ?? Type::getMixed();
                }
            }
        }

        return [$all_intersection_return_type, $all_intersection_existent_method_ids, $intersects_with_missing_class];
    }

    /**
     * Whether another member of an intersection receiver declares the method, visible from the call
     *
     * @param list<Atomic> $intersection_siblings
     */
    private static function hasVisibleIntersectionMethod(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        MethodIdentifier $method_id,
        array $intersection_siblings,
    ): bool {
        return array_any(
            self::getIntersectionMethodIds($codebase, $method_id, $intersection_siblings),
            static fn(MethodIdentifier $sibling_method_id): bool => MethodAnalyzer::isMethodVisible(
                $sibling_method_id,
                $context,
                $statements_analyzer,
            ),
        );
    }

    /**
     * The declarations of the method by the other members of an intersection receiver, other than the one called
     *
     * @param  list<Atomic> $intersection_siblings
     * @return list<MethodIdentifier>
     * @psalm-capabilities read-props
     */
    private static function getIntersectionMethodIds(
        Codebase $codebase,
        MethodIdentifier $method_id,
        array $intersection_siblings,
    ): array {
        if ($intersection_siblings === []) {
            return [];
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;

        $method_ids = [];

        foreach ($intersection_siblings as $sibling) {
            if (!$sibling instanceof TNamedObject
                || !$codebase->classlike_storage_provider->has(strtolower($sibling->value))
            ) {
                continue;
            }

            $sibling_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($sibling->value, $method_id->method_name),
            );

            if ($sibling_method_id !== null
                && (string) $sibling_method_id !== (string) $declaring_method_id
                && $codebase->methods->hasStorage($sibling_method_id)
            ) {
                $method_ids[(string) $sibling_method_id] = $sibling_method_id;
            }
        }

        return array_values($method_ids);
    }

    private static function updateResultReturnType(
        AtomicMethodCallAnalysisResult $result,
        Union $return_type_candidate,
        ?Union $all_intersection_return_type,
        Codebase $codebase,
    ): void {
        if ($all_intersection_return_type) {
            $return_type_candidate = Type::intersectUnionTypes(
                $all_intersection_return_type,
                $return_type_candidate,
                $codebase,
            ) ?? Type::getMixed();
        }

        $result->return_type = Type::combineUnionTypes($return_type_candidate, $result->return_type);
    }

    /**
     * @param non-falsy-string|null $lhs_var_id
     */
    private static function handleInvalidClass(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        Union $lhs_type,
        Atomic $lhs_type_part,
        ?string $lhs_var_id,
        Context $context,
        bool $is_intersection,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        if ($is_intersection
            && $lhs_type_part instanceof TObjectWithProperties
            && !isset($lhs_type_part->methods['__call'])
            && !($stmt->name instanceof PhpParser\Node\Identifier
                && isset($lhs_type_part->methods[strtolower($stmt->name->name)]))
        ) {
            // a shape that declares neither the method nor __call() says nothing about it; the other parts decide
            return;
        }

        switch ($lhs_type_part::class) {
            case TNull::class:
            case TFalse::class:
                // handled above
                $result->target_may_have_effect = false;

                return;

            case TTemplateParam::class:
            case TEmptyMixed::class:
            case TNever::class:
            case TMixed::class:
            case TNonEmptyMixed::class:
            case TObject::class:
            case TObjectWithProperties::class:
            case TCallableObject::class:
                $statements_analyzer->countMixed($context, true);

                $result->has_mixed_method_call = true;

                if ($lhs_type_part instanceof TNever) {
                    $result->target_may_have_effect = false;
                }

                if ($lhs_type_part instanceof TObjectWithProperties
                    && $stmt->name instanceof PhpParser\Node\Identifier
                    && isset($lhs_type_part->methods[strtolower($stmt->name->name)])
                ) {
                    $method_id = $lhs_type_part->methods[strtolower($stmt->name->name)];
                    $result->existent_method_ids[$method_id] = true;
                    $codebase->analyzer->addMixedMemberName(
                        strtolower($stmt->name->name),
                        $context->calling_method_id ?? $statements_analyzer->getFileName(),
                    );
                } elseif (!$is_intersection) {
                    $result->unresolved_target_capabilities = Capabilities::ALL;

                    if ($stmt->name instanceof PhpParser\Node\Identifier) {
                        $codebase->analyzer->addMixedMemberName(
                            strtolower($stmt->name->name),
                            $context->calling_method_id ?: $statements_analyzer->getFileName(),
                        );
                    }

                    if ($context->check_methods && !GuardedClasses::isMethodChecked($context, $stmt->name)) {
                        // `object` and an object shape are known types that have no method table; the wording is
                        // that of the whole receiver, so that all its parts give one message
                        $known_type = $lhs_type_part instanceof TObject
                            && !array_any(
                                $lhs_type->getAtomicTypes(),
                                static fn(Atomic $part): bool => $part instanceof TMixed
                                    || ($part instanceof TTemplateParam
                                        && ($part->as->hasMixed() || $part->as->hasTemplate())),
                            )
                            ? ' (' . $lhs_type_part->getId() . ')'
                            : '';
                        $what = $known_type !== '' ? 'the methods of' : 'the type of';

                        $message = 'Cannot determine ' . $what . ' the object'
                            . ' on the left hand side of this expression' . $known_type;

                        if ($lhs_var_id) {
                            $message = 'Cannot determine ' . $what . ' '
                                . NullsafeAnalyzer::getDisplayName($lhs_var_id, $statements_analyzer->getFilePath())
                                . $known_type;

                            if ($stmt->name instanceof PhpParser\Node\Identifier) {
                                $message .= ' when calling method ' . $stmt->name->name;
                            }
                        }

                        $name_code_location = new CodeLocation($statements_analyzer, $stmt->name);

                        IssueBuffer::maybeAdd(
                            new MixedMethodCall(
                                $message,
                                $name_code_location,
                                $statements_analyzer->variable_use_graph?->getOriginLocation(
                                    $lhs_type,
                                    $name_code_location,
                                ),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }

                if ($stmt->isFirstClassCallable()) {
                    $result->return_type = Type::getClosure();
                } else {
                    if (!self::analyzeArgumentsOnce($statements_analyzer, $stmt, $context, $result)) {
                        return;
                    }

                    if ($lhs_type_part instanceof TObjectWithProperties
                        && $stmt->name instanceof PhpParser\Node\Identifier
                        && $stmt->name->toLowerString() === '__tostring'
                        && isset($lhs_type_part->methods['__tostring'])
                    ) {
                        $result->return_type = Type::combineUnionTypes($result->return_type, Type::getString());
                    } else {
                        // a method of a value that can't exist is never called (a loop's first pass narrowing null
                        // away), and one of a value a loop may not have set yet (isset() in its first pass) returns
                        // such a value
                        $result->return_type = $lhs_type_part instanceof TNever
                            ? CastAnalyzer::getNeverFrom($lhs_type)
                            : Type::getMixed($lhs_type_part instanceof TMixed && $lhs_type_part->from_loop_isset);
                    }
                }
                return;

            default:
                $result->invalid_method_call_types[] = (string)$lhs_type_part;

                // an `iterable` may be a generator
                if (!self::mayBeAnObject($lhs_type_part)) {
                    $result->target_may_have_effect = false;
                }

                return;
        }
    }

    /**
     * Analyses the arguments of a call that finds no method, unless another type of the receiver already did. A
     * first-class callable has none.
     *
     * @return bool false if the analysis of the arguments failed
     */
    public static function analyzeArgumentsOnce(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        AtomicMethodCallAnalysisResult $result,
    ): bool {
        if (!$result->arguments_analyzed && !$stmt->isFirstClassCallable()) {
            $result->arguments_analyzed = true;

            $result->arguments_analysis_failed = ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            ) === false;
        }

        return !$result->arguments_analysis_failed;
    }

    /**
     * The mixin with the method, bound for the receiver, and whether the method is a real one rather than a
     * `@method`, which is only reached through the `__call()` of the class. Methods existence providers add to a
     * mixin are not looked for: a provider forwarding the call back to the class would recurse.
     *
     * @param lowercase-string $method_name_lc
     * @return array{
     *     array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam}|null,
     *     bool,
     * }
     */
    private static function findMixinWithMethod(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        ClassLikeStorage $class_storage,
        TNamedObject $lhs_type_part,
        string $method_name_lc,
        bool $self_call,
    ): array {
        $method_exists = static fn(ClassLikeStorage $mixin_storage): bool => $codebase->methodExists(
            new MethodIdentifier($mixin_storage->name, $method_name_lc),
            $context->calling_method_id,
            $codebase->collect_locations
                ? new CodeLocation($statements_analyzer, $stmt->name)
                : null,
            !$context->collect_initializations
                ? $statements_analyzer
                : null,
            $statements_analyzer->getFilePath(),
            false,
            $context->insideUse(),
        );

        /**
         * @var array{
         *     class: string,
         *     mixin: array{type: TNamedObject, storage: ClassLikeStorage, declared: TNamedObject|TTemplateParam},
         * }|null $static_mixin set by AtomicStaticCallAnalyzer
         */
        $static_mixin = $stmt->getAttribute(CallAnalyzer::STATIC_MIXIN_ATTRIBUTE);

        // a static call forwarded here reaches the method through the mixin its own lookup found on the class, not on
        // the other members of an intersection
        if ($static_mixin !== null
            && strtolower($static_mixin['class']) === strtolower($class_storage->name)
            && $method_exists($static_mixin['mixin']['storage'])
        ) {
            return [$static_mixin['mixin'], true];
        }

        $mixin_method_exists = false;
        $is_interface = $class_storage->is_interface;
        $has_magic_call = isset($class_storage->declaring_method_ids['__call']);

        $mixin = MixinLookup::findMember(
            $codebase,
            $class_storage,
            $lhs_type_part,
            static function (ClassLikeStorage $mixin_storage) use (
                $codebase,
                $method_exists,
                $method_name_lc,
                $is_interface,
                $has_magic_call,
                &$mixin_method_exists,
            ): bool {
                $mixin_method_exists = $method_exists($mixin_storage);

                // an interface has no __call(): a `@method` of its mixin goes through the mixin's
                return $mixin_method_exists
                    || (MissingMethodCallHandler::findPseudoMethodAndClassStorages(
                        $codebase,
                        $mixin_storage,
                        $method_name_lc,
                    ) !== null
                        && ($is_interface ? isset($mixin_storage->declaring_method_ids['__call']) : $has_magic_call));
            },
            $self_call,
        );

        return [$mixin, $mixin_method_exists];
    }

    private static function handleCallableObject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        ?TCallable $lhs_type_part_callable,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $inferred_template_result,
    ): void {
        $method_id = 'object::__invoke';
        $result->existent_method_ids[$method_id] = true;
        $result->has_valid_method_call_type = true;

        if ($stmt->isFirstClassCallable()) {
            $result->return_type = Type::combineUnionTypes(
                $lhs_type_part_callable === null
                    ? Type::getClosure()
                    : new Union([new TClosure(
                        $lhs_type_part_callable->params,
                        $lhs_type_part_callable->return_type,
                        $lhs_type_part_callable->purity,
                        templates: $lhs_type_part_callable->templates,
                    )]),
                $result->return_type,
            );

            return;
        }

        if ($lhs_type_part_callable !== null) {
            $result->return_type = Type::combineUnionTypes(
                $lhs_type_part_callable->return_type ?? Type::getMixed(),
                $result->return_type,
            );
            $template_result = $inferred_template_result ?? new TemplateResult([], []);

            if (ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                $lhs_type_part_callable->params,
                $method_id,
                $context,
                $template_result,
            ) === false) {
                return;
            }

            if ($lhs_type_part_callable->params !== null) {
                ArgumentsAnalyzer::checkArgumentsMatch(
                    $statements_analyzer,
                    $stmt->getArgs(),
                    $method_id,
                    $lhs_type_part_callable->params,
                    null,
                    null,
                    $template_result,
                    // `$c()` is a virtual call of __invoke(): only its name has a location
                    new CodeLocation($statements_analyzer, $stmt->name),
                    $context,
                );
            }
        } else {
            // the object may accept anything, but the arguments are evaluated all the same
            ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            );
        }

        // the call costs what a call of its callable type would; without one, the object may do anything
        $capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            $lhs_type_part_callable === null
                ? Capabilities::ALL
                : CallPurityResolver::resolvePurity($lhs_type_part_callable->purity, $statements_analyzer),
            $lhs_type_part_callable?->params,
            $stmt->getArgs(),
        );

        $statements_analyzer->signalMutation(
            $capabilities,
            $context,
            'method callable-object::__invoke',
            ImpureMethodCall::class,
            // `$c()` is a virtual call without a location of its own
            $stmt->getAttribute('startFilePos') !== null ? $stmt : $stmt->name,
        );

        if (($capabilities & Capabilities::READ_GLOBALS) !== 0) {
            $stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
        }

        GlobalStateAnalyzer::checkArguments(
            $statements_analyzer,
            $context,
            $stmt->getArgs(),
            $lhs_type_part_callable?->params,
            $capabilities,
            ImpureMethodCall::class,
            'method callable-object::__invoke',
        );

        FunctionCallAnalyzer::forgetWhatCallablesMayWrite(
            $context,
            $statements_analyzer->codebase->config,
            MethodCallPurityAnalyzer::getCapabilitiesForReceiver($capabilities, false, false),
            [],
        );
    }
}

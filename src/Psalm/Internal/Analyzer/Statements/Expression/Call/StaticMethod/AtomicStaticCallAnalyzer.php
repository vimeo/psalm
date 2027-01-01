<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\StaticMethod;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\MethodComparator;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentMapPopulator;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MagicCallTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallProhibitionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodVisibilityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MissingMethodCallHandler;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\MethodCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\MixedMethodCall;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UndefinedMethod;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;

use function array_any;
use function array_find;
use function count;
use function in_array;
use function ltrim;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class AtomicStaticCallAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        Atomic $lhs_type_part,
        bool $ignore_nullable_issues,
        bool &$moved_call,
        bool &$has_existing_method,
        bool &$args_analyzed,
        ?TemplateResult $inferred_template_result = null,
        bool &$class_is_missing = false,
    ): void {
        // A literal class name is not just an opaque string when the option allows it.
        // Analyze the actual target so method existence, visibility and arguments are checked.
        if ($lhs_type_part::class === TLiteralString::class
            && $statements_analyzer->codebase->config->allow_string_standin_for_class
        ) {
            $class_name = ltrim($lhs_type_part->value, '\\');
            if ($statements_analyzer->codebase->classlike_storage_provider->has($class_name)) {
                $lhs_type_part = new TLiteralClassString($class_name);
            }
        }

        $intersection_types = [];

        if ($lhs_type_part instanceof TNamedObject) {
            $lhs_type_part = ClassLikeAnalyzer::putExistingClassFirst(
                $statements_analyzer->codebase,
                $lhs_type_part,
                static fn(ClassLikeStorage $storage): bool => !$stmt->name instanceof PhpParser\Node\Identifier
                    || ClassLikeAnalyzer::declaresMethod($storage, $stmt->name->name),
            );
            $fq_class_name = $lhs_type_part->value;

            // StaticCallAnalyzer reports calling a method directly on a trait
            if (!$statements_analyzer->codebase->classlikes->traitExists($fq_class_name)
                && ($class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $fq_class_name,
                    new CodeLocation($statements_analyzer, $stmt->class),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(
                        $stmt->class instanceof PhpParser\Node\Name
                            && count($stmt->class->getParts()) === 1
                            && in_array(strtolower($stmt->class->toString()), ['self', 'static'], true),
                        context: $context,
                        of_a_value: !$stmt->class instanceof PhpParser\Node\Name,
                    ),
                )) !== true
            ) {
                $class_is_missing = $class_exists === false;

                return;
            }

            $intersection_types = $lhs_type_part->extra_types;
        } elseif ($lhs_type_part instanceof TClassString
            && ($lhs_type_part->as_type
                || ($lhs_type_part->is_enum
                    && $stmt->name instanceof PhpParser\Node\Identifier
                    && $statements_analyzer->codebase->methodExists('UnitEnum::' . $stmt->name->name)
                )
            )
        ) {
            // any enum implements UnitEnum, but only what UnitEnum declares is known of an unspecified one
            $fq_class_name = $lhs_type_part->as_type->value ?? 'UnitEnum';

            $class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $statements_analyzer,
                $fq_class_name,
                new CodeLocation($statements_analyzer, $stmt->class),
                $context,
                $statements_analyzer->getSuppressedIssues(),
                new ClassLikeNameOptions(context: $context),
            );

            if ($class_exists !== true) {
                $class_is_missing = $class_exists === false;

                return;
            }

            $intersection_types = $lhs_type_part->as_type->extra_types ?? [];
        } elseif ($lhs_type_part instanceof TDependentGetClass
            && !$lhs_type_part->as_type->hasObject()
        ) {
            $typeof_type_atomic = $lhs_type_part->as_type->isSingleAtomic()
                ? $lhs_type_part->as_type->getSingleAtomic()
                : null;

            if (!$typeof_type_atomic instanceof TNamedObject) {
                return;
            }

            $typeof_type_atomic = ClassLikeAnalyzer::putExistingClassFirst(
                $statements_analyzer->codebase,
                $typeof_type_atomic,
                static fn(ClassLikeStorage $storage): bool => !$stmt->name instanceof PhpParser\Node\Identifier
                    || ClassLikeAnalyzer::declaresMethod($storage, $stmt->name->name),
            );
            $fq_class_name = $typeof_type_atomic->value;

            if (!$statements_analyzer->codebase->classlikes->traitExists($fq_class_name)) {
                $class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $fq_class_name,
                    new CodeLocation($statements_analyzer, $stmt->class),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(context: $context),
                );

                if ($class_exists !== true) {
                    $class_is_missing = $class_exists === false;

                    return;
                }
            }

            $intersection_types = $typeof_type_atomic->extra_types;
        } elseif ($lhs_type_part instanceof TLiteralClassString) {
            $fq_class_name = $lhs_type_part->value;

            $class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $statements_analyzer,
                $fq_class_name,
                new CodeLocation($statements_analyzer, $stmt->class),
                $context,
                $statements_analyzer->getSuppressedIssues(),
                new ClassLikeNameOptions(context: $context),
            );

            if ($class_exists !== true) {
                $class_is_missing = $class_exists === false;

                return;
            }
        } elseif ($lhs_type_part instanceof TTemplateParam) {
            $intersection_types = $lhs_type_part->extra_types;
            $bound = $lhs_type_part->as;

            // `U of T` is what `T` is
            while ($bound->isSingleAtomic()
                && ($outer_template = $bound->getSingleAtomic()) instanceof TTemplateParam
            ) {
                $intersection_types = [...$outer_template->extra_types, ...$intersection_types];
                $bound = $outer_template->as;
            }

            $bound_object = $bound->getSingleAtomic();

            if ($bound->isMixed() || $bound->hasObject()) {
                // `T&A`, as `$t instanceof A` gives
                $bound_object = array_find(
                    $intersection_types,
                    static fn(Atomic $type): bool => $type instanceof TNamedObject,
                );

                if ($bound_object === null) {
                    self::handleNonObjectCall(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $lhs_type_part,
                        $ignore_nullable_issues,
                    );

                    return;
                }
            }

            if (!$bound_object instanceof TNamedObject
                || ($bound !== $lhs_type_part->as && !$bound->isSingleAtomic())
            ) {
                return;
            }

            $fq_class_name = $bound_object->value;
            $intersection_types = [...$bound_object->extra_types, ...$intersection_types];

            if (!$statements_analyzer->codebase->classlikes->traitExists($fq_class_name)) {
                $class_exists = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $fq_class_name,
                    new CodeLocation($statements_analyzer, $stmt->class),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(context: $context),
                );

                if ($class_exists !== true) {
                    $class_is_missing = $class_exists === false;

                    return;
                }
            }
        } else {
            self::handleNonObjectCall(
                $statements_analyzer,
                $stmt,
                $context,
                $lhs_type_part,
                $ignore_nullable_issues,
            );

            return;
        }

        $codebase = $statements_analyzer->codebase;

        $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

        $is_mock = ExpressionAnalyzer::isMock($fq_class_name);

        if ($stmt->name instanceof PhpParser\Node\Identifier && !$is_mock) {
            $had_existing_method = $has_existing_method;
            $has_existing_method = false;

            self::handleNamedCall(
                $statements_analyzer,
                $stmt,
                $stmt->name,
                $context,
                $lhs_type_part,
                $intersection_types,
                $fq_class_name,
                $moved_call,
                $has_existing_method,
                $args_analyzed,
                $inferred_template_result,
            );

            if (!$has_existing_method) {
                self::taintMagicCall($statements_analyzer, $stmt, $fq_class_name, $context);
            }

            $has_existing_method = $has_existing_method || $had_existing_method;
        } else {
            if (!$context->ignore_variable_method) {
                $codebase->analyzer->addMixedMemberName(
                    strtolower($fq_class_name) . '::',
                    $context->calling_method_id ?: $statements_analyzer->getFileName(),
                );
            }

            if ($stmt->isFirstClassCallable()) {
                $statements_analyzer->node_data->setType($stmt, Type::getClosure());

                return;
            }

            if (ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            ) === false) {
                return;
            }

            // the name may be that of no method of the class
            if ($stmt->name instanceof PhpParser\Node\Expr) {
                $statements_analyzer->node_data->setType(
                    $stmt,
                    Type::combineUnionTypes($statements_analyzer->node_data->getType($stmt), Type::getMixed()),
                );

                self::taintMagicCall($statements_analyzer, $stmt, $fq_class_name, $context);
            }
        }

        if ($codebase->alter_code
            && $fq_class_name
            && !$moved_call
            && $stmt->class instanceof PhpParser\Node\Name
            && !in_array($stmt->class->toString(), ['parent', 'static'], true)
        ) {
            $codebase->classlikes->handleClassLikeReferenceInMigration(
                $codebase,
                $statements_analyzer,
                $stmt->class,
                $fq_class_name,
                $context,
                false,
                $stmt->class->toString() === 'self',
            );
        }
    }

    /**
     * @param array<Atomic> $intersection_types
     * @psalm-suppress ComplexMethod to be refactored
     */
    private static function handleNamedCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        Atomic $lhs_type_part,
        array $intersection_types,
        string $fq_class_name,
        bool &$moved_call,
        bool &$has_existing_method,
        bool &$args_analyzed,
        ?TemplateResult $inferred_template_result = null,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        $method_name_lc = strtolower($stmt_name->name);
        $method_id = $codebase->methods->getCalledMethodId($fq_class_name, $method_name_lc, $context->self, true);

        if ($codebase->store_node_types
            && !$stmt->isFirstClassCallable()
            && !$context->collect_initializations
        ) {
            ArgumentMapPopulator::recordArgumentPositions(
                $statements_analyzer,
                $stmt,
                $codebase,
                (string) $method_id,
            );
        }

        if ($intersection_types
            && !$codebase->methodExists($method_id)
        ) {
            foreach ($intersection_types as $intersection_type) {
                if (!$intersection_type instanceof TNamedObject) {
                    continue;
                }

                $intersection_method_id = $codebase->methods->getCalledMethodId(
                    $intersection_type->value,
                    $method_name_lc,
                    $context->self,
                    true,
                );

                if ($codebase->methodExists($intersection_method_id)) {
                    $method_id = $intersection_method_id;
                    $fq_class_name = $intersection_type->value;
                    break;
                }
            }
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $naive_method_exists = $codebase->methodExists(
            $method_id,
            $context->calling_method_id,
            $codebase->collect_locations
                ? new CodeLocation($statements_analyzer, $stmt_name)
                : null,
            $statements_analyzer,
            $statements_analyzer->getFilePath(),
            false,
            $context->insideUse(),
        );

        if ($method_id->fq_class_name !== $fq_class_name) {
            // the call runs the method of the named class once that class declares it
            $codebase->methodExists(
                new MethodIdentifier($fq_class_name, $method_name_lc),
                $context->calling_method_id,
                null,
                $statements_analyzer,
                $statements_analyzer->getFilePath(),
                false,
            );
        }

        if ($naive_method_exists && !$context->collect_initializations) {
            $codebase->methods->addUseOfRecursiveCallResult(
                $codebase,
                $method_id,
                $context,
                $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt_name) : null,
                $statements_analyzer->getFilePath(),
            );
        }

        $fake_method_exists = false;

        if (!$naive_method_exists
            && $codebase->methods->existence_provider->has($fq_class_name)
        ) {
            $fake_method_exists = $codebase->methods->existence_provider->doesMethodExist(
                $fq_class_name,
                $method_id->method_name,
                $statements_analyzer,
                null,
            ) ?? false;
        }

        // method_exists() found the method, in a child we don't know: a final class has none
        if (!$naive_method_exists
            && self::hasCheckedMethod($intersection_types, $method_name_lc)
            && !self::hasFinalClass($codebase, $fq_class_name, $intersection_types)
        ) {
            $fake_method_exists = true;
            $codebase->analyzer->addMixedMemberName(
                $method_name_lc,
                $context->calling_method_id ?? $statements_analyzer->getFileName(),
            );
        }

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        $method_visible = $naive_method_exists
            && MethodAnalyzer::isMethodVisible($method_id, $context, $statements_analyzer);

        // the caller can't access the method, so PHP calls __callStatic() of the class, which forwards to its mixins
        $hidden_by_magic_call = $naive_method_exists
            && !$method_visible
            && isset($class_storage->declaring_method_ids['__callstatic'])
            && $stmt->getAttribute(ClassAnalyzer::FAKE_CONSTRUCTOR_CALL_ATTRIBUTE) !== true;

        $receiver = self::getReceiver($lhs_type_part, $fq_class_name, $statements_analyzer->getTemplateTypeMap());
        $type_params = $receiver instanceof TGenericObject
            && strtolower($receiver->value) === strtolower($fq_class_name)
                ? $receiver->type_params
                : null;

        // what a return type provider of the class gives the call through __callStatic(), asked once
        $return_type_provider_asked = $hidden_by_magic_call
            && !$stmt->isFirstClassCallable()
            && $codebase->methods->return_type_provider->has($fq_class_name);
        $provided_return_type = $return_type_provider_asked
            ? $codebase->methods->return_type_provider->getReturnType(
                $statements_analyzer,
                $fq_class_name,
                $method_name_lc,
                $stmt,
                $context,
                new CodeLocation($statements_analyzer, $stmt_name),
                $type_params,
                null,
                $method_name_lc,
            )
            : null;

        // a `@method static` of the class or of its interfaces, or a return type a provider of the class gives the
        // call through __callStatic(), wins over its mixins
        if ((!$naive_method_exists || $hidden_by_magic_call)
            && self::findPseudoMethodAndClassStorages($codebase, $class_storage, $method_name_lc, $method_id, false)
                === null
            && $provided_return_type === null
        ) {
            $has_member = static fn(ClassLikeStorage $mixin_storage): bool => $codebase->methodExists(
                new MethodIdentifier($mixin_storage->name, $method_name_lc),
                $context->calling_method_id,
                $codebase->collect_locations
                    ? new CodeLocation($statements_analyzer, $stmt_name)
                    : null,
                !$context->collect_initializations
                    ? $statements_analyzer
                    : null,
                $statements_analyzer->getFilePath(),
                true,
                $context->insideUse(),
            );

            // a `@mixin T` the class-string binds to what lacks the method (`Host<A|B>`) is looked up through `T`'s
            // bound, as without template params, at its place among the mixins
            $mixin = MixinLookup::findMember(
                $codebase,
                $class_storage,
                $receiver,
                $has_member,
                false,
                $receiver !== $lhs_type_part ? $lhs_type_part : null,
            );

            // as is a template the class-string binds further down (`@mixin Wrapper<T>`)
            if ($mixin === null && $receiver !== $lhs_type_part) {
                $mixin = MixinLookup::findMember($codebase, $class_storage, $lhs_type_part, $has_member);

                if ($mixin !== null) {
                    $receiver = $lhs_type_part;
                }
            }

            // the call goes to the mixin; through a generic mixin it is analysed as the instance call on the class,
            // which binds the mixin's type arguments (`Builder<static>`) for the class and asks the providers of the
            // class and of the mixin, through the mixin found here
            // the forwarded call is analysed in the caller's context, so that the assertions of the method and its
            // writes to by-ref arguments apply after the static call too; the receiver lives only for the call
            if ($mixin !== null && $mixin['declared'] instanceof TGenericObject) {
                $has_existing_method = true;
                $args_analyzed = true;
                $context->vars_in_scope['$__tmp_mixin_var__'] = new Union([
                    $receiver instanceof TNamedObject ? $receiver : new TNamedObject($fq_class_name),
                ]);

                $forwarded = self::forwardCallToInstanceMethod(
                    $statements_analyzer,
                    $stmt,
                    $stmt_name,
                    $context,
                    '__tmp_mixin_var__',
                    true,
                    [CallAnalyzer::STATIC_MIXIN_ATTRIBUTE => ['class' => $fq_class_name, 'mixin' => $mixin]],
                );

                $context->remove('$__tmp_mixin_var__');

                // the call also runs __callStatic(), which the arguments reach
                self::taintMagicCall($statements_analyzer, $stmt, $fq_class_name, $context);

                return $forwarded;
            }

            if ($mixin !== null) {
                $has_existing_method = true;
                $args_analyzed = true;
                $context->vars_in_scope['$__tmp_mixin_var__'] = new Union([$mixin['type']]);

                $forwarded = self::forwardCallToInstanceMethod(
                    $statements_analyzer,
                    $stmt,
                    $stmt_name,
                    $context,
                    '__tmp_mixin_var__',
                    true,
                    // as for an instance call, a provider of the class types the call before the mixin does
                    !$return_type_provider_asked && $codebase->methods->return_type_provider->has($fq_class_name)
                        ? [
                            CallAnalyzer::STATIC_MIXIN_HOST_ATTRIBUTE => $type_params !== null
                                ? new TGenericObject($fq_class_name, $type_params)
                                : new TNamedObject($fq_class_name),
                        ]
                        : [],
                );

                $context->remove('$__tmp_mixin_var__');

                // the call also runs __callStatic(), which the arguments reach
                self::taintMagicCall($statements_analyzer, $stmt, $fq_class_name, $context);

                return $forwarded;
            }
        }

        $found_method_and_class_storage = self::findPseudoMethodAndClassStorages(
            $codebase,
            $class_storage,
            $method_name_lc,
            $method_id,
            $method_visible,
        );

        self::recordCallStaticReference($statements_analyzer, $stmt, $context, $method_id, $method_visible);

        if ($stmt->isFirstClassCallable()) {
            // a closure of the method (`A::m(...)`) gives the same access to it as a call, unless __callStatic
            // takes the call instead
            if (!$hidden_by_magic_call) {
                $codebase->analyzer->addMethodCallable($codebase, $method_id);

                if ($naive_method_exists && !$found_method_and_class_storage) {
                    if (ExistingAtomicStaticCallAnalyzer::migrateCall(
                        $statements_analyzer,
                        $stmt,
                        $stmt_name,
                        $context,
                        $codebase->methods->getDeclaringMethodId($method_id),
                    )) {
                        $moved_call = true;
                    }

                    self::checkStatic($statements_analyzer, $stmt, $context, $method_id, $fq_class_name);

                    ClassLikeAnalyzer::checkClassReferenceProhibitions(
                        $statements_analyzer,
                        $context,
                        $class_storage,
                        $fq_class_name,
                        $stmt->class,
                        new CodeLocation($statements_analyzer, $stmt),
                    );

                    MethodVisibilityAnalyzer::analyze(
                        $method_id,
                        $context,
                        $statements_analyzer,
                        new CodeLocation($statements_analyzer, $stmt),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    self::checkPrivateMethodThroughStatic($statements_analyzer, $stmt, $context, $method_id);

                    ExistingAtomicStaticCallAnalyzer::checkAbstractCall(
                        $statements_analyzer,
                        $stmt,
                        $method_id,
                        new CodeLocation($statements_analyzer, $stmt),
                    );
                }

                MethodCallProhibitionAnalyzer::analyze(
                    $statements_analyzer,
                    $context,
                    $method_id,
                    $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName(),
                    new CodeLocation($statements_analyzer, $stmt),
                    $statements_analyzer->getSuppressedIssues(),
                );

                MethodCallProhibitionAnalyzer::checkDeprecatedStaticCall(
                    $statements_analyzer,
                    $method_id,
                    new CodeLocation($statements_analyzer, $stmt),
                );
            }

            $self_fq_class_name = $stmt->class instanceof PhpParser\Node\Name && $stmt->class->getParts() === ['parent']
                ? (string) $statements_analyzer->getFQCLN()
                : $fq_class_name;
            // getMethodReturnType() sets $self_fq_class_name to the class declaring the method
            $called_fq_class_name = $self_fq_class_name;
            $declaring_class_storage = $class_storage;
            $pseudo_method_class_storage = null;

            if ($found_method_and_class_storage) {
                [$method_storage, $defining_class_storage] = $found_method_and_class_storage;
                $declaring_class_storage = self::getDeclaringPseudoStaticStorage(
                    $codebase,
                    $defining_class_storage,
                    $method_name_lc,
                );
                $pseudo_method_class_storage = $declaring_class_storage;

                $closure = new TClosure(
                    $method_storage->params,
                    $method_storage->return_type,
                    self::getPseudoMethodClosureCapabilities($codebase, $method_id, $method_storage, $method_visible),
                );
                $method_template_types = $method_storage->template_types ?? [];
            } else {
                $method_exists = $naive_method_exists
                    || $fake_method_exists
                    || isset($class_storage->methods[$method_name_lc]);

                if ($method_exists) {
                    $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
                    $declaring_class_storage = $codebase->classlike_storage_provider->get(
                        $declaring_method_id->fq_class_name,
                    );

                    if ($codebase->methods->hasStorage($declaring_method_id)) {
                        $declaring_method_storage = $codebase->methods->getStorage($declaring_method_id);

                        // Without a source, as getInheritedClosure() builds it: a call of the closure infers the
                        // method's templates only when the two signatures match.
                        $closure = new TClosure(
                            $codebase->methods->getMethodParams($method_id),
                            $codebase->getMethodReturnType($method_id, $self_fq_class_name),
                            $declaring_method_storage->capabilities,
                            callable_id: strtolower((string) $declaring_method_id),
                        );
                        $method_template_types = $declaring_method_storage->template_types ?? [];
                    } else {
                        // Confirmed only by an existence provider: there is no storage to fall back
                        // to when no params provider answers, and a call dispatches through __callStatic.
                        $closure = new TClosure(
                            $codebase->methods->params_provider->getMethodParams(
                                $method_id->fq_class_name,
                                $method_id->method_name,
                                null,
                                $statements_analyzer,
                                $context,
                            ),
                            $codebase->getMethodReturnType($method_id, $self_fq_class_name),
                            self::getCallStaticCapabilities($codebase, $method_id->fq_class_name),
                        );
                        $method_template_types = [];
                    }
                } elseif ($stmt->class instanceof PhpParser\Node\Name && $stmt->class->toString() === 'parent'
                    && !$statements_analyzer->isStatic()
                    && isset($class_storage->pseudo_methods[$method_name_lc])
                    && $codebase->methodExists(
                        new MethodIdentifier($method_id->fq_class_name, '__call'),
                        is_used: false,
                    )
                ) {
                    // Same instance-context fallback as ordinary parent::xxx() calls below:
                    // the closure is bound to $this and dispatches through __call
                    $pseudo_method_storage = $class_storage->pseudo_methods[$method_name_lc];
                    $declaring_method_id = $class_storage->declaring_pseudo_method_ids[$method_name_lc] ?? null;
                    $pseudo_method_class_storage = $declaring_method_id !== null
                        ? $codebase->classlikes->getStorageFor($declaring_method_id->fq_class_name)
                        : null;
                    $closure = new TClosure(
                        $pseudo_method_storage->params,
                        $pseudo_method_storage->return_type,
                        $pseudo_method_storage->capabilities,
                    );
                    $method_template_types = $pseudo_method_storage->template_types ?? [];
                } elseif ($codebase->methodExists(
                    $call_static_method_id = new MethodIdentifier($method_id->fq_class_name, '__callstatic'),
                    is_used: false,
                )) {
                    $call_static_declaring_id = $codebase->methods->getDeclaringMethodId($call_static_method_id)
                        ?? $call_static_method_id;
                    $closure = new TClosure(
                        null,
                        $codebase->getMethodReturnType($call_static_method_id, $self_fq_class_name),
                        self::getCallStaticCapabilities($codebase, $method_id->fq_class_name),
                    );
                    // an existence provider can confirm a __callStatic the class doesn't declare
                    $method_template_types = $codebase->methods->hasStorage($call_static_declaring_id)
                        ? $codebase->methods->getStorage($call_static_declaring_id)->template_types ?? []
                        : [];
                } else {
                    if (IssueBuffer::acceptsOrRecords(
                        new UndefinedMethod(
                            'Method ' . $method_id . ' does not exist',
                            new CodeLocation($statements_analyzer, $stmt),
                            (string) $method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    )) {
                        return false;
                    }

                    $statements_analyzer->node_data->setType(
                        $stmt,
                        Type::combineUnionTypes($statements_analyzer->node_data->getType($stmt), Type::getClosure()),
                    );

                    return true;
                }
            }

            $trait_self_storage = $pseudo_method_class_storage?->is_trait
                ? MethodComparator::getSelfStorage($codebase, $pseudo_method_class_storage, $class_storage)
                : null;

            // a callable of one of several methods (`$class::a(...)`, `A::$name(...)`) is a closure of any of them
            $statements_analyzer->node_data->setType(
                $stmt,
                Type::combineUnionTypes(
                    $statements_analyzer->node_data->getType($stmt),
                    self::getFirstClassCallableType(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $lhs_type_part,
                        $method_id,
                        $declaring_class_storage,
                        $class_storage,
                        $closure,
                        $method_template_types,
                        $called_fq_class_name,
                        $self_fq_class_name,
                        $inferred_template_result,
                        $trait_self_storage,
                    ),
                    $codebase,
                ),
            );

            return true;
        }

        $callstatic_id = new MethodIdentifier(
            $fq_class_name,
            '__callstatic',
        );

        $callstatic_method_exists = $codebase->methodExists($callstatic_id);

        $with_pseudo = $callstatic_method_exists
            || $codebase->config->use_phpdoc_method_without_magic_or_parent;

        // PHP doesn't call a method the caller can't access, but __callStatic()
        $forwarded_to_callstatic = $naive_method_exists
            && !$method_visible
            && $callstatic_method_exists
            && $stmt->getAttribute(ClassAnalyzer::FAKE_CONSTRUCTOR_CALL_ATTRIBUTE) !== true;

        if (!$forwarded_to_callstatic
            && $codebase->methods->getDeclaringMethodId($method_id, $with_pseudo)
            && self::checkStatic($statements_analyzer, $stmt, $context, $method_id, $fq_class_name)
        ) {
            self::checkPrivateMethodThroughStatic($statements_analyzer, $stmt, $context, $method_id);

            ExistingAtomicStaticCallAnalyzer::checkAbstractCall(
                $statements_analyzer,
                $stmt,
                $method_id,
                new CodeLocation($statements_analyzer, $stmt),
            );

            // the forwarded instance call analyses the arguments
            $args_analyzed = true;

            return self::forwardCallToInstanceMethod(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $context,
            );
        }

        if (!$method_visible || $found_method_and_class_storage) {
            $callstatic_capabilities = $callstatic_method_exists
                ? self::getCallStaticCapabilities($codebase, $fq_class_name)
                : null;

            if ($callstatic_method_exists) {
                $return_type_provider = $codebase->methods->return_type_provider;
                $return_type_candidate = $return_type_provider_asked
                    ? $provided_return_type
                    : ($return_type_provider->has($fq_class_name)
                        ? $return_type_provider->getReturnType(
                            $statements_analyzer,
                            $method_id->fq_class_name,
                            $method_id->method_name,
                            $stmt,
                            $context,
                            new CodeLocation($statements_analyzer, $stmt_name),
                            $type_params,
                            null,
                            $method_name_lc,
                        )
                        : null);

                // `parent::` or an ancestor called from an instance method, typed by an instance `@method`
                $instance_pseudo_method = !$return_type_candidate
                    && $found_method_and_class_storage === null
                    && !$statements_analyzer->isStatic()
                    && $context->self !== null
                    && $codebase->classExtends($context->self, $fq_class_name)
                        ? MissingMethodCallHandler::findPseudoMethodAndClassStorages(
                            $codebase,
                            $class_storage,
                            $method_name_lc,
                        )
                        : null;

                // as for a method the class inherits, the provider of the class declaring the `@method` comes next;
                // the storage found can hold a copy of the `@method` of a parent
                $declaring_class_name = match (true) {
                    $found_method_and_class_storage !== null
                        => $found_method_and_class_storage[1]->declaring_pseudo_static_method_ids[$method_name_lc]
                            ->fq_class_name ?? $found_method_and_class_storage[1]->name,
                    $instance_pseudo_method !== null
                        => $instance_pseudo_method[1]->declaring_pseudo_method_ids[$method_name_lc]->fq_class_name
                            ?? $instance_pseudo_method[1]->name,
                    default => null,
                };

                if (!$return_type_candidate
                    && $declaring_class_name !== null
                    && strtolower($declaring_class_name) !== strtolower($fq_class_name)
                    && $return_type_provider->has($declaring_class_name)
                ) {
                    $return_type_candidate = $return_type_provider->getReturnType(
                        $statements_analyzer,
                        $declaring_class_name,
                        $method_name_lc,
                        $stmt,
                        $context,
                        new CodeLocation($statements_analyzer, $stmt_name),
                        null,
                        $fq_class_name,
                        $stmt_name->name,
                    );
                }

                if ($return_type_candidate) {
                    $args_analyzed = true;

                    MissingMethodCallHandler::checkMagicCallArgs(
                        $statements_analyzer,
                        $codebase,
                        $stmt,
                        $method_id,
                        $context,
                        $found_method_and_class_storage
                            ? static fn(): array|false => self::analyzePseudoMethodArgs(
                                $statements_analyzer,
                                $stmt,
                                $method_id,
                                $args,
                                $found_method_and_class_storage[1],
                                $class_storage,
                                $lhs_type_part,
                                $found_method_and_class_storage[0],
                                $context,
                            )
                            : null,
                    );

                    $callee_capabilities = $method_visible
                        ? self::getRefinedMethodCapabilities($statements_analyzer, $stmt, $context, $method_id, $args)
                        : $callstatic_capabilities ?? Capabilities::NONE;
                    NewAnalyzer::addCalleeCapabilities($stmt, $callee_capabilities);

                    $statements_analyzer->signalMutation(
                        $callee_capabilities,
                        $context,
                        'method ' . $class_storage->name . '::' . $stmt_name->name,
                        ImpureMethodCall::class,
                        $stmt->name,
                    );

                    // the call on another class of a union has typed the call already
                    $statements_analyzer->node_data->setType(
                        $stmt,
                        Type::combineUnionTypes(
                            $statements_analyzer->node_data->getType($stmt),
                            $return_type_candidate,
                            $codebase,
                        ),
                    );

                    return true;
                }
            }

            if ($found_method_and_class_storage && ($naive_method_exists || $with_pseudo)) {
                [$pseudo_method_storage, $defining_class_storage] = $found_method_and_class_storage;

                $args_analyzed = true;

                if (self::checkPseudoMethod(
                    $statements_analyzer,
                    $stmt,
                    $method_id,
                    $fq_class_name,
                    $args,
                    $defining_class_storage,
                    $class_storage,
                    $lhs_type_part,
                    $pseudo_method_storage,
                    $context,
                    $callstatic_capabilities,
                    $method_visible,
                ) === false
                ) {
                    return false;
                }

                if ($pseudo_method_storage->return_type) {
                    return true;
                }
            } elseif ($callstatic_method_exists) {
                if (!$args_analyzed) {
                    $args_analyzed = true;

                    if (ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $args,
                        null,
                        null,
                        $context,
                    ) === false) {
                        return false;
                    }
                }
            } elseif ($stmt->class instanceof PhpParser\Node\Name && $stmt->class->toString() === 'parent'
                && !$codebase->methodExists($method_id)
                && !$statements_analyzer->isStatic()
            ) {
                // In case of parent::xxx() call on instance method context (i.e. not static context)
                // with nonexistent method, we try to forward to instance method call for resolve pseudo method.

                // Use parent type as static type for the method call, late static as `parent::` forwards `$this`
                $tmp_context = clone $context;
                $tmp_context->vars_in_scope['$__tmp_parent_var__'] = new Union([
                    $lhs_type_part instanceof TNamedObject ? $lhs_type_part->setIsStatic(true) : $lhs_type_part,
                ]);

                if (self::forwardCallToInstanceMethod(
                    $statements_analyzer,
                    $stmt,
                    $stmt_name,
                    $tmp_context,
                    '__tmp_parent_var__',
                ) === false) {
                    return false;
                }

                // Keep exceptions thrown by the forwarded pseudo-method call
                $context->possibly_thrown_exceptions = $tmp_context->possibly_thrown_exceptions;

                // Resolve actual static return type according to caller (i.e. $this) static type
                if (isset($context->vars_in_scope['$this'])
                    && $method_call_type = $statements_analyzer->node_data->getType($stmt)
                ) {
                    $method_call_type = $method_call_type->getBuilder();

                    foreach ($method_call_type->getAtomicTypes() as $name => $type) {
                        if ($type instanceof TNamedObject && $type->is_static && $type->value === $fq_class_name) {
                            // Replace parent&static type to actual static type
                            $method_call_type->removeType($name);
                            $method_call_type->addType($context->vars_in_scope['$this']->getSingleAtomic());
                        }
                    }

                    $statements_analyzer->node_data->setType($stmt, $method_call_type->freeze());
                }

                return true;
            }

            // the call of a method the caller can't access is the call of __callStatic()
            if ($forwarded_to_callstatic) {
                $callstatic_self_class = null;
                $callstatic_return_type = $codebase->methods->getMethodReturnType(
                    $codebase,
                    $callstatic_id,
                    $callstatic_self_class,
                );

                if ($callstatic_return_type !== null) {
                    $statements_analyzer->node_data->setType(
                        $stmt,
                        Type::combineUnionTypes(
                            $statements_analyzer->node_data->getType($stmt),
                            TypeExpander::expandUnion(
                                $codebase,
                                $callstatic_return_type,
                                $callstatic_self_class ?? $fq_class_name,
                                $fq_class_name,
                                $codebase->methods->getParentClassInSignature($callstatic_id),
                            ),
                            $codebase,
                        ),
                    );

                    return true;
                }
            }

            if ($fake_method_exists) {
                if (!$args_analyzed && ArgumentsAnalyzer::analyze(
                    $statements_analyzer,
                    $args,
                    null,
                    null,
                    $context,
                ) === false) {
                    return false;
                }

                $args_analyzed = true;

                return true;
            }

            if (!$context->check_methods
                || (!$naive_method_exists && GuardedClasses::isMethodChecked($context, $stmt_name))
            ) {
                if (!$args_analyzed && ArgumentsAnalyzer::analyze(
                    $statements_analyzer,
                    $args,
                    null,
                    null,
                    $context,
                ) === false) {
                    return false;
                }

                $args_analyzed = true;

                return true;
            }
        }

        $code_location = new CodeLocation($statements_analyzer, $stmt);

        if (!$forwarded_to_callstatic
            && ($naive_method_exists
                || !$callstatic_method_exists
                || $class_storage->hasSealedMethods($codebase->config))
        ) {
            $does_method_exist = MethodAnalyzer::checkMethodExists(
                $codebase,
                $method_id,
                $code_location,
                $statements_analyzer->getSuppressedIssues(),
                $context->calling_method_id,
                $with_pseudo,
                $context,
                // at the name, like the check of $naive_method_exists: a reference at the whole call too would list
                // each call twice
                new CodeLocation($statements_analyzer, $stmt_name),
            );
        } else {
            $does_method_exist = null;
        }

        if (!$does_method_exist) {
            if (!$args_analyzed && ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $args,
                null,
                null,
                $context,
            ) === false) {
                return false;
            }

            $args_analyzed = true;

            return true;
        }

        ClassLikeAnalyzer::checkClassReferenceProhibitions(
            $statements_analyzer,
            $context,
            $class_storage,
            $fq_class_name,
            $stmt->class,
            $code_location,
        );

        // the implicit call of the parent constructor only collects the properties it initialises: whether the class
        // can be constructed is checked where it is
        if ($stmt->getAttribute(ClassAnalyzer::FAKE_CONSTRUCTOR_CALL_ATTRIBUTE) !== true
            && MethodVisibilityAnalyzer::analyze(
                $method_id,
                $context,
                $statements_analyzer,
                $code_location,
                $statements_analyzer->getSuppressedIssues(),
            ) === false
        ) {
            return false;
        }

        self::checkPrivateMethodThroughStatic($statements_analyzer, $stmt, $context, $method_id);

        $has_existing_method = true;
        $args_analyzed = true;

        ExistingAtomicStaticCallAnalyzer::analyze(
            $statements_analyzer,
            $stmt,
            $stmt_name,
            $code_location,
            $args,
            $context,
            $lhs_type_part,
            $method_id,
            $fq_class_name . '::' . $stmt_name->name,
            $class_storage,
            $moved_call,
            $inferred_template_result,
        );

        return true;
    }

    private static function checkPrivateMethodThroughStatic(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $method_storage = $declaring_method_id !== null ? $codebase->methods->getStorage($declaring_method_id) : null;

        if ($method_storage?->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
            ClassLikeAnalyzer::checkPrivateMemberThroughStatic(
                $statements_analyzer,
                $context,
                $stmt->class,
                'method',
                ($method_storage->cased_name ?? $method_id->method_name) . '()',
            );
        }
    }

    /**
     * Reports a static call of an instance method, unless there is a `$this` to run it on
     *
     * @return bool whether the call runs the method on `$this`, an object of the class
     */
    private static function checkStatic(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        string $fq_class_name,
    ): bool {
        $codebase = $statements_analyzer->codebase;
        $is_static = $statements_analyzer->isStatic();

        if (!$is_static
            && (($stmt->class instanceof PhpParser\Node\Name && $stmt->class->toString() === 'parent')
                || ($context->self !== null
                    && $codebase->classExtends($context->self, $method_id->fq_class_name)))
        ) {
            return false;
        }

        MethodAnalyzer::checkStatic(
            $method_id,
            ($stmt->class instanceof PhpParser\Node\Name
                && in_array(strtolower($stmt->class->toString()), ['self', 'static'], true))
            || $context->self === $fq_class_name,
            !$is_static,
            $codebase,
            new CodeLocation($statements_analyzer, $stmt),
            $statements_analyzer->getSuppressedIssues(),
            $is_dynamic_this_method,
        );

        return $is_dynamic_this_method === true;
    }

    /**
     * Records the `__callStatic` reference where PHP may call it: `m` is missing or not visible here, and no `$this`
     * is known to be an instance of a class with `__call`.
     */
    private static function recordCallStaticReference(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        bool $method_visible,
    ): void {
        if ($method_visible) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $fq_class_name = $method_id->fq_class_name;
        $this_type = $context->vars_in_scope['$this'] ?? null;

        if ($this_type !== null
            && !$statements_analyzer->isStatic()
            && $codebase->methodExists(
                new MethodIdentifier($fq_class_name, '__call'),
                use_method_existence_provider: false,
            )
            && UnionTypeComparator::isContainedBy(
                $codebase,
                $this_type,
                new Union([new TNamedObject($fq_class_name)]),
            )
        ) {
            return;
        }

        $codebase->methodExists(
            new MethodIdentifier($fq_class_name, '__callstatic'),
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
    }

    /**
     * A call of a method no class has may run __callStatic(), or __call() from an object of the class
     */
    private static function taintMagicCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        string $fq_class_name,
        Context $context,
    ): void {
        $type = $statements_analyzer->node_data->getType($stmt);

        // from an object of the class, PHP calls __call() if there is one
        $forwards_this = $context->self !== null
            && !$statements_analyzer->isStatic()
            && (strtolower($context->self) === strtolower($fq_class_name)
                || $statements_analyzer->codebase->classExtends($context->self, $fq_class_name));

        foreach ($forwards_this ? ['__call', '__callstatic'] : ['__callstatic'] as $magic_method_name) {
            $type = MagicCallTaints::taintCall(
                $statements_analyzer,
                $stmt,
                $fq_class_name,
                $magic_method_name,
                $type,
                $forwards_this ? $context->vars_in_scope['$this']->parent_nodes ?? [] : [],
            );
        }

        if ($type !== null) {
            $statements_analyzer->node_data->setType($stmt, $type);
        }
    }

    /**
     * The arguments of a call of a `@method static`, matched against the overload the call selects, with the template
     * params of the class it's called on
     *
     * @param  list<PhpParser\Node\Arg> $args
     * @return array{MethodStorage, TemplateResult, ClassLikeStorage}|false
     */
    private static function analyzePseudoMethodArgs(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        array $args,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $static_class_storage,
        Atomic $lhs_type_part,
        MethodStorage $pseudo_method_storage,
        Context $context,
    ): array|false {
        $codebase = $statements_analyzer->codebase;

        $declaring_class_storage = self::getDeclaringPseudoStaticStorage(
            $codebase,
            $class_storage,
            $method_id->method_name,
        );
        $self_class_storage = $declaring_class_storage->is_trait
            ? MethodComparator::getSelfStorage($codebase, $declaring_class_storage, $static_class_storage)
            : $class_storage;
        $named_receiver = $lhs_type_part instanceof TNamedObject ? $lhs_type_part : null;

        // a class that inherits a `@method` has no copy of its overloads
        $pseudo_method_storage = MissingMethodCallHandler::selectOverload(
            $statements_analyzer,
            $codebase,
            $args,
            $context,
            $declaring_class_storage->pseudo_static_method_overloads[$method_id->method_name] ?? null,
            $pseudo_method_storage,
            // `static` in the params is the class the method is called on: that class itself when the call names it,
            // a subclass too when it is called on an object or through `self::`/`parent::`. For a trait tag on a
            // class-string receiver, bind only `self` and `parent` here.
            $named_receiver !== null
                || ($declaring_class_storage->is_trait && ($lhs_type_part instanceof TClassString
                    || $lhs_type_part instanceof TLiteralClassString || $lhs_type_part instanceof TDependentGetClass))
                ? static fn(MethodStorage $storage): MethodStorage => MissingMethodCallHandler::resolveStaticInParams(
                    $codebase,
                    $storage,
                    $self_class_storage,
                    $named_receiver,
                    $named_receiver !== null && ($static_class_storage->final
                        || ($stmt->class instanceof PhpParser\Node\Name
                            && !$named_receiver->is_static
                            && !in_array($stmt->class->toLowerString(), ['self', 'parent'], true))),
                    // `static` in what `parent::` returns is the calling class, not the parent
                    !$stmt->class instanceof PhpParser\Node\Name || $stmt->class->toLowerString() !== 'parent',
                )
                : null,
        );

        if (!$context->isSuppressingExceptions($statements_analyzer)) {
            $context->mergeFunctionExceptions(
                $pseudo_method_storage,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->codebase,
            );
        }

        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $static_class_storage,
            $method_id->method_name,
            $lhs_type_part,
            !$statements_analyzer->isStatic() && $method_id->fq_class_name === $context->self,
        );

        // the pseudo-method's own templates are the purity templates of its `_` params
        $template_result = new TemplateResult(
            $pseudo_method_storage->template_types ?? [],
            $found_generic_params ?? [],
        );

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $args,
            $pseudo_method_storage->params,
            (string) $method_id,
            $context,
            $template_result->template_types !== [] || $template_result->lower_bounds !== []
                ? $template_result
                : null,
        ) === false) {
            return false;
        }

        ArgumentsAnalyzer::checkArgumentsMatch(
            $statements_analyzer,
            $args,
            $method_id,
            $pseudo_method_storage->params,
            $pseudo_method_storage,
            null,
            $template_result,
            new CodeLocation($statements_analyzer, $stmt),
            $context,
        );

        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $static_class_storage,
            $lhs_type_part,
            $found_generic_params,
        );

        return [$pseudo_method_storage, $template_result, $self_class_storage];
    }

    /**
     * @param  list<PhpParser\Node\Arg> $args
     * @param CapabilitySet|null $callstatic_capabilities null without a `__callStatic`
     * @param bool $method_visible Whether the call reaches a real method instead of `__callStatic`
     * @return false|null
     */
    private static function checkPseudoMethod(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        string $static_fq_class_name,
        array $args,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $static_class_storage,
        Atomic $lhs_type_part,
        MethodStorage $pseudo_method_storage,
        Context $context,
        ?int $callstatic_capabilities,
        bool $method_visible,
    ): ?bool {
        $codebase = $statements_analyzer->codebase;

        $analyzed = self::analyzePseudoMethodArgs(
            $statements_analyzer,
            $stmt,
            $method_id,
            $args,
            $class_storage,
            $static_class_storage,
            $lhs_type_part,
            $pseudo_method_storage,
            $context,
        );

        if ($analyzed === false) {
            return false;
        }

        [$pseudo_method_storage, $template_result, $self_class_storage] = $analyzed;

        $callee_capabilities = $method_visible
            ? self::getRefinedMethodCapabilities($statements_analyzer, $stmt, $context, $method_id, $args)
            : $callstatic_capabilities;

        // what the method or `__callStatic` the call runs does, and what the purity
        // templates of the pseudo-method (`@method static int run(Closure[_](): int $f)`) are bound to
        $capabilities = CallPurityResolver::getCallCapabilities(
            $statements_analyzer,
            $codebase,
            $pseudo_method_storage,
            $callee_capabilities ?? Capabilities::NONE,
            $template_result,
        );

        if ($callee_capabilities !== null || $capabilities !== Capabilities::NONE) {
            NewAnalyzer::addCalleeCapabilities($stmt, $capabilities);
        }

        $statements_analyzer->signalMutation(
            $capabilities,
            $context,
            'method ' . $class_storage->name . '::' . ($pseudo_method_storage->cased_name ?? $method_id->method_name),
            ImpureMethodCall::class,
            $stmt->name,
        );

        $method_storage = null;

        if ($statements_analyzer->data_flow_graph && $codebase->methods->hasStorage($method_id)) {
            $method_storage = $codebase->methods->getStorage($method_id);

            // __callStatic() takes the arguments instead of a method the caller can't access, but may pass them on to
            // it: only their taints matter then
            $edits_before = !$method_visible && $callstatic_capabilities !== null
                ? IssueBuffer::startDiscardedRecording()
                : null;

            if (ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $args,
                $method_storage->params,
                (string) $method_id,
                $context,
            ) !== false) {
                ArgumentsAnalyzer::checkArgumentsMatch(
                    $statements_analyzer,
                    $args,
                    $method_id,
                    $method_storage->params,
                    $method_storage,
                    null,
                    new TemplateResult([], []),
                    new CodeLocation($statements_analyzer, $stmt),
                    $context,
                );
            }

            if ($edits_before !== null) {
                IssueBuffer::stopDiscardedRecording($edits_before);
            }
        }

        if ($pseudo_method_storage->return_type) {
            $return_type_candidate = MethodCallReturnTypeFetcher::replaceTemplateTypes(
                $pseudo_method_storage->return_type,
                $template_result,
                $method_id,
                count($args),
                $codebase,
            );

            [$static_type, $final] = ExistingAtomicStaticCallAnalyzer::getStaticClassType(
                $codebase,
                $stmt,
                $lhs_type_part,
                $context,
                $static_fq_class_name,
                $static_class_storage,
                $pseudo_method_storage->return_type,
                $method_id,
            );

            $return_type_candidate = TypeExpander::expandUnion(
                $codebase,
                $return_type_candidate,
                $self_class_storage->name,
                $static_type,
                $self_class_storage->parent_class,
                final: $final,
            );

            if ($method_storage) {
                StaticCallAnalyzer::taintReturnType(
                    $statements_analyzer,
                    $stmt,
                    $method_id,
                    (string) $method_id,
                    $return_type_candidate,
                    $method_storage,
                    null,
                    $context,
                );
            }

            $stmt_type = $statements_analyzer->node_data->getType($stmt);

            $statements_analyzer->node_data->setType(
                $stmt,
                Type::combineUnionTypes(
                    $return_type_candidate,
                    $stmt_type,
                ),
            );
        }

        return null;
    }

    /**
     * Whether a `method_exists()` check gave one of the types the method
     *
     * @param array<Atomic> $types
     * @param lowercase-string $method_name_lc
     * @psalm-pure
     */
    private static function hasCheckedMethod(array $types, string $method_name_lc): bool
    {
        return array_any(
            $types,
            static fn(Atomic $type): bool => $type instanceof TObjectWithProperties
                && isset($type->methods[$method_name_lc]),
        );
    }

    /**
     * Whether one of the classes of an object can have no child
     *
     * @param array<Atomic> $intersection_types
     * @psalm-capabilities read-props
     */
    private static function hasFinalClass(Codebase $codebase, string $fq_class_name, array $intersection_types): bool
    {
        foreach ([new TNamedObject($fq_class_name), ...$intersection_types] as $type) {
            if (!$type instanceof TNamedObject || !$codebase->classlike_storage_provider->has($type->value)) {
                continue;
            }

            $storage = $codebase->classlike_storage_provider->get($type->value);

            if ($storage->final && !$storage->final_from_docblock) {
                return true;
            }
        }

        return false;
    }

    private static function handleNonObjectCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        Atomic $lhs_type_part,
        bool $ignore_nullable_issues,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($lhs_type_part instanceof TMixed
            || $lhs_type_part instanceof TTemplateParam
            || $lhs_type_part instanceof TClassString
            || $lhs_type_part instanceof TObject
        ) {
            if ($stmt->name instanceof PhpParser\Node\Identifier) {
                $codebase->analyzer->addMixedMemberName(
                    strtolower($stmt->name->name),
                    $context->calling_method_id ?: $statements_analyzer->getFileName(),
                );

                if (self::hasCheckedMethod(
                    $lhs_type_part instanceof TTemplateParam ? $lhs_type_part->as->getAtomicTypes() : [$lhs_type_part],
                    strtolower($stmt->name->name),
                )) {
                    if ($stmt->isFirstClassCallable()) {
                        $statements_analyzer->node_data->setType(
                            $stmt,
                            Type::combineUnionTypes(
                                $statements_analyzer->node_data->getType($stmt),
                                Type::getClosure(),
                            ),
                        );
                    }

                    return;
                }
            }

            IssueBuffer::maybeAdd(
                new MixedMethodCall(
                    'Cannot call method on an unknown class',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        $lhs_type_part = NewAnalyzer::getStringPart($lhs_type_part);

        if ($lhs_type_part instanceof TString) {
            NewAnalyzer::checkStringNamesClass($statements_analyzer, $stmt, $lhs_type_part);

            return;
        }

        if ($lhs_type_part instanceof TNull
            && $ignore_nullable_issues
        ) {
            return;
        }

        if ($lhs_type_part instanceof TNever) {
            // `static` is the class of $this
            $lhs_type = $stmt->class instanceof PhpParser\Node\Expr
                ? $statements_analyzer->node_data->getType($stmt->class)
                : $context->vars_in_scope['$this'] ?? null;

            ExpressionAnalyzer::reportNoValue(
                $statements_analyzer,
                $lhs_type ?? Type::getNever(),
                $stmt,
                'class name',
            );

            return;
        }

        IssueBuffer::maybeAdd(
            new UndefinedClass(
                'Type ' . $lhs_type_part . ' cannot be called as a class',
                new CodeLocation($statements_analyzer, $stmt),
                (string) $lhs_type_part,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The closure of a first-class callable of a static call, typed as the call (see
     * MethodCallReturnTypeFetcher::getFirstClassCallableType())
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     */
    private static function getFirstClassCallableType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        Atomic $lhs_type_part,
        MethodIdentifier $method_id,
        ClassLikeStorage $declaring_class_storage,
        ClassLikeStorage $class_storage,
        TClosure $closure,
        array $method_template_types,
        string $called_fq_class_name,
        ?string $self_fq_class_name,
        ?TemplateResult $inferred_template_result,
        ?ClassLikeStorage $trait_self_storage,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        [$static_type, $final] = ExistingAtomicStaticCallAnalyzer::getStaticClassType(
            $codebase,
            $stmt,
            $lhs_type_part,
            $context,
            $called_fq_class_name,
            $class_storage,
            $closure,
            $method_id,
        );

        $found_generic_params = ExistingAtomicStaticCallAnalyzer::collectClassTemplateParams(
            $codebase,
            $stmt,
            $context,
            $lhs_type_part,
            $method_id,
            $declaring_class_storage,
            $class_storage,
        );

        $template_result = new TemplateResult([], $found_generic_params ?? []);
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $class_storage,
            $lhs_type_part,
            $found_generic_params,
        );

        if ($inferred_template_result) {
            $template_result->addMissingLowerBounds($inferred_template_result->lower_bounds);
        }

        return MethodCallReturnTypeFetcher::getFirstClassCallableType(
            $codebase,
            $stmt,
            $closure,
            $template_result,
            $method_template_types,
            $trait_self_storage->name ?? $self_fq_class_name,
            $static_type,
            $trait_self_storage !== null
                ? $trait_self_storage->parent_class
                : $codebase->methods->getParentClassInSignature($method_id),
            $final,
        );
    }

    /**
     * Try to find matching pseudo method over ancestors (including interfaces).
     *
     * Returns the pseudo method if exists, with its defining class storage.
     * If the method is not declared, null is returned.
     *
     * @param ClassLikeStorage $static_class_storage The called class
     * @param lowercase-string $method_name_lc
     * @param bool $method_visible Whether the call reaches a real method instead of `__callStatic`
     * @return array{MethodStorage, ClassLikeStorage}|null
     * @psalm-mutation-free
     */
    private static function findPseudoMethodAndClassStorages(
        Codebase $codebase,
        ClassLikeStorage $static_class_storage,
        string $method_name_lc,
        MethodIdentifier $method_id,
        bool $method_visible,
    ): ?array {
        $pseudo_method_storage = $static_class_storage->pseudo_static_methods[$method_name_lc] ?? null;

        // the class already has the ones of its parents that its own public methods don't override, and the ones of
        // its interfaces don't override a method the call reaches
        if ($method_visible) {
            return $pseudo_method_storage !== null
                && $codebase->methods->pseudoMethodWinsOverMethod($method_id, true)
                ? [$pseudo_method_storage, $static_class_storage]
                : null;
        }

        if ($pseudo_method_storage !== null) {
            return [$pseudo_method_storage, $static_class_storage];
        }

        return self::findPseudoStaticMethodInImplements($codebase, $static_class_storage, $method_name_lc);
    }

    /**
     * The `@method static` of an interface the class implements
     *
     * @param lowercase-string $method_name_lc
     * @return array{MethodStorage, ClassLikeStorage}|null
     * @psalm-mutation-free
     */
    public static function findPseudoStaticMethodInImplements(
        Codebase $codebase,
        ClassLikeStorage $static_class_storage,
        string $method_name_lc,
    ): ?array {
        foreach ($static_class_storage->class_implements as $fq_class_name => $_) {
            $class_storage = $codebase->classlikes->getStorageFor($fq_class_name);

            if ($class_storage && isset($class_storage->pseudo_static_methods[$method_name_lc])) {
                return [
                    $class_storage->pseudo_static_methods[$method_name_lc],
                    $class_storage,
                ];
            }
        }

        return null;
    }

    /**
     * The class whose docblock declares a `@method static` found on the given storage
     *
     * @param lowercase-string $method_name_lc
     * @psalm-mutation-free
     */
    public static function getDeclaringPseudoStaticStorage(
        Codebase $codebase,
        ClassLikeStorage $defining_class_storage,
        string $method_name_lc,
    ): ClassLikeStorage {
        $declaring_method_id = $defining_class_storage->declaring_pseudo_static_method_ids[$method_name_lc] ?? null;

        return $declaring_method_id
            ? $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)
            : $defining_class_storage;
    }

    /**
     * The class a static call is made on, with its template params: the one a `class-string<Host<int>>` names, or the
     * class of an object (`get_class($host)`) or of a template (`T of Host<int>`) bound to it. A template with several
     * classes in its bound (`T of A<int>|B`) is not typed by the first one, and the method of an intersection can be
     * found on another of its classes.
     *
     * @param array<string, array<string, Union>>|null $template_type_map
     * @psalm-pure
     */
    private static function getReceiver(
        Atomic $lhs_type_part,
        string $fq_class_name,
        ?array $template_type_map,
    ): Atomic {
        // a `class-string<T>` only holds the first class of the bound of `T`
        $template_bound = $lhs_type_part instanceof TTemplateParamClass
            ? $template_type_map[$lhs_type_part->param_name][$lhs_type_part->defining_class] ?? null
            : null;

        $bound = match (true) {
            $lhs_type_part instanceof TTemplateParamClass
                => $template_bound !== null && $template_bound->isSingleAtomic()
                    ? $template_bound->getAtomicTypes()
                    : [],
            $lhs_type_part instanceof TClassString => $lhs_type_part->as_type !== null ? [$lhs_type_part->as_type] : [],
            $lhs_type_part instanceof TDependentGetClass => $lhs_type_part->as_type->getAtomicTypes(),
            $lhs_type_part instanceof TTemplateParam && $lhs_type_part->as->isSingleAtomic()
                => $lhs_type_part->as->getAtomicTypes(),
            default => [],
        };

        foreach ($bound as $atomic) {
            if ($atomic instanceof TNamedObject && strtolower($atomic->value) === strtolower($fq_class_name)) {
                return $atomic->setIntersectionTypes([]);
            }
        }

        return $lhs_type_part;
    }

    /**
     * Forward static call to instance call, using `VirtualMethodCall` and `MethodCallAnalyzer::analyze()`
     * The resolved method return type will be set as type of the $stmt node.
     *
     * @param string $virtual_var_name Temporary var name to use for create the fake MethodCall statement.
     * @param bool $always_set_node_type If true, when the method has no declared typed, mixed will be set on node.
     * @param array<string, mixed> $attributes more attributes of the fake MethodCall statement
     * @return bool Result of analysis. False if the call is invalid.
     * @see MethodCallAnalyzer::analyze()
     */
    private static function forwardCallToInstanceMethod(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        string $virtual_var_name = 'this',
        bool $always_set_node_type = false,
        array $attributes = [],
    ): bool {
        $fake_method_call_expr = new VirtualMethodCall(
            new VirtualVariable($virtual_var_name, $stmt->class->getAttributes()),
            $stmt_name,
            $stmt->args,
            [...$stmt->getAttributes(), CallAnalyzer::FORWARDED_STATIC_CALL_ATTRIBUTE => $stmt, ...$attributes],
        );

        if (MethodCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_method_call_expr,
            $context,
        ) === false) {
            return false;
        }

        ReturnsThisAnalyzer::forwardReturnsThis($fake_method_call_expr, $stmt);
        GlobalStateAnalyzer::forwardCall($fake_method_call_expr, $stmt);

        $fake_method_call_type = $statements_analyzer->node_data->getType($fake_method_call_expr);

        // a call forwarded to `$this` keeps the conditional assertions of the instance call, on `$this` too
        if ($virtual_var_name === 'this') {
            $if_true_assertions = $statements_analyzer->node_data->getIfTrueAssertions($fake_method_call_expr);
            $if_false_assertions = $statements_analyzer->node_data->getIfFalseAssertions($fake_method_call_expr);

            if ($if_true_assertions !== null) {
                $statements_analyzer->node_data->setIfTrueAssertions($stmt, $if_true_assertions);
            }

            if ($if_false_assertions !== null) {
                $statements_analyzer->node_data->setIfFalseAssertions($stmt, $if_false_assertions);
            }
        }

        // the call on another class of a union of class-strings (`class-string<A>|class-string<B>`) has typed the
        // call already: this class's call is one more of the types it may have
        $forwarded_type = $fake_method_call_type ?? ($always_set_node_type ? Type::getMixed() : null);

        if ($forwarded_type) {
            $statements_analyzer->node_data->setType(
                $stmt,
                Type::combineUnionTypes($statements_analyzer->node_data->getType($stmt), $forwarded_type),
            );
        }

        return true;
    }

    /**
     * Capabilities of the __callStatic a magic static call dispatches through, read from the
     * declaring class because an inherited __callStatic has no storage on the subclass.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private static function getCallStaticCapabilities(Codebase $codebase, string $fq_class_name): int
    {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($fq_class_name, '__callstatic'),
        );

        if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
            return Capabilities::ALL;
        }

        return $codebase->methods->getStorage($declaring_method_id)->capabilities;
    }

    /**
     * What a call of the closure of a `@method static` does: it runs the method or the `__callStatic` behind it, and
     * what the purity templates stand for
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private static function getPseudoMethodClosureCapabilities(
        Codebase $codebase,
        MethodIdentifier $method_id,
        MethodStorage $pseudo_method_storage,
        bool $method_visible,
    ): int {
        if ($pseudo_method_storage->purity_from_templates !== []) {
            return $pseudo_method_storage->capabilities;
        }

        if (!$method_visible) {
            return self::getCallStaticCapabilities($codebase, $method_id->fq_class_name);
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        $method_storage = $declaring_method_id !== null && $codebase->methods->hasStorage($declaring_method_id)
            ? $codebase->methods->getStorage($declaring_method_id)
            : null;

        // the closure can't tell that what the method does depends on its arguments
        return $method_storage !== null
            && $method_storage->purity_from_templates === []
            && $method_storage->conditional_capabilities === []
                ? $method_storage->capabilities
                : $pseudo_method_storage->capabilities;
    }

    /**
     * What a call of the method that a `@method static` refines does, with the arguments analysed already
     *
     * @param  list<PhpParser\Node\Arg> $args
     * @return CapabilitySet
     */
    private static function getRefinedMethodCapabilities(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        array $args,
    ): int {
        $codebase = $statements_analyzer->codebase;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
            return Capabilities::ALL;
        }

        $method_storage = $codebase->methods->getStorage($declaring_method_id);
        $template_result = new TemplateResult($method_storage->template_types ?? [], []);

        if ($method_storage->conditional_capabilities !== [] || $method_storage->purity_from_templates !== []) {
            // binds the templates its capabilities depend on; the arguments are checked against the `@method`
            $edits_before = IssueBuffer::startDiscardedRecording();

            ArgumentsAnalyzer::checkArgumentsMatch(
                $statements_analyzer,
                $args,
                $method_id,
                $method_storage->params,
                $method_storage,
                null,
                $template_result,
                new CodeLocation($statements_analyzer, $stmt),
                $context,
            );

            IssueBuffer::stopDiscardedRecording($edits_before);
        }

        return ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            CallPurityResolver::getCallCapabilities(
                $statements_analyzer,
                $codebase,
                $method_storage,
                CallPurityResolver::getOwnCapabilities($codebase, $method_storage, $template_result),
                $template_result,
                args: $args,
            ),
            $method_storage->params,
            $args,
        );
    }
}

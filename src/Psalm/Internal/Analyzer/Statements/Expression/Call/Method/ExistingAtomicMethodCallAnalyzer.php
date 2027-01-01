<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentMapPopulator;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\BuiltinCallArguments;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\MismatchReasonPrinter;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\TypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\IfThisIsMismatch;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InvalidPropertyAssignmentValue;
use Psalm\Issue\MixedPropertyTypeCoercion;
use Psalm\Issue\PossiblyInvalidPropertyAssignmentValue;
use Psalm\Issue\PropertyTypeCoercion;
use Psalm\Issue\UndefinedThisPropertyAssignment;
use Psalm\Issue\UndefinedThisPropertyFetch;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualFuncCall;
use Psalm\Node\VirtualNode;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_filter;
use function array_values;
use function count;
use function explode;
use function in_array;
use function strtolower;

/**
 * @internal
 */
final class ExistingAtomicMethodCallAnalyzer extends CallAnalyzer
{
    /**
     * @param  TNamedObject|TTemplateParam|null  $static_type
     * @param  list<PhpParser\Node\Arg> $args
     * @param  ?string $mixin_user_class the class whose `@mixin` the method was found through
     * @param  list<MethodIdentifier> $intersection_method_ids the method as the other members of an intersection
     *                                                         receiver declare it
     * @param  ?non-empty-list<Union> $mixin_user_type_params the template params of `$mixin_user_class` on the receiver
     * @param  bool $runs_on_mixin the method runs on the object as the mixin, not through the __call() of the class
     *                             using the mixin
     * @param non-falsy-string|null $lhs_var_id
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        CodeLocation $name_location,
        array $args,
        Codebase $codebase,
        Context $context,
        TNamedObject $lhs_type_part,
        ?Atomic $static_type,
        ?string $lhs_var_id,
        MethodIdentifier $method_id,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $inferred_template_result,
        ?string $mixin_user_class,
        array $intersection_method_ids,
        ?array $mixin_user_type_params,
        bool $runs_on_mixin,
    ): Union {
        $fq_class_name = $lhs_type_part->value;

        if ($fq_class_name === 'static') {
            $fq_class_name = (string) $context->self;
        }

        $method_name_lc = $method_id->method_name;

        // a call through __call() runs its body
        $cased_method_id = $fq_class_name . '::'
            . ($method_name_lc === strtolower($stmt_name->name) ? $stmt_name->name : '__call');

        $result->existent_method_ids[$method_id->__toString()] = true;

        if ($context->collect_initializations && $context->calling_method_id) {
            $initialization_context = clone $context;
            [$calling_method_class] = explode('::', $context->calling_method_id);
            $initialization_context->calling_method_id = $calling_method_class . '::__construct';
            $codebase->addReferenceToFunctionLike(
                strtolower((string) $method_id),
                new CodeLocation($statements_analyzer, $stmt),
                $initialization_context,
            );
        }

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

        if ($fq_class_name === 'Closure' && $method_name_lc === '__invoke') {
            MethodCallProhibitionAnalyzer::checkForbidden(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );

            return self::analyzeAsFunctionCall(
                $statements_analyzer,
                $stmt,
                $stmt->isFirstClassCallable() ? $stmt->args : $args,
                $context,
            );
        }

        if ($fq_class_name === 'Closure'
            && $method_name_lc === 'call'
            && !$stmt->isFirstClassCallable()
            && ($new_this_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'newThis')) !== null
            // it is analysed first
            && ($new_this_arg === ($args[0] ?? null)
                || !BuiltinCallArguments::dependOnTheirOrder($statements_analyzer, $args))
        ) {
            MethodCallProhibitionAnalyzer::checkForbidden(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );

            return self::analyzeClosureCall(
                $statements_analyzer,
                $stmt,
                $new_this_arg->value,
                array_values(array_filter(
                    $args,
                    static fn(PhpParser\Node\Arg $arg): bool => $arg !== $new_this_arg,
                )),
                $context,
            );
        }

        $source = $statements_analyzer->getSource();

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt_name,
                $method_id . '()',
            );
        }

        $fq_class_name = $codebase->classlikes->getUnAliasedName($fq_class_name);

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        // `$this->m()` in a trait declaring `m` takes the templates of the trait
        $template_method_id = $method_id;

        if ($lhs_var_id === '$this' && $source instanceof FunctionLikeAnalyzer) {
            $grandparent_source = $source->getSource();

            if ($grandparent_source instanceof TraitAnalyzer) {
                $trait_storage = $codebase->classlike_storage_provider->get($grandparent_source->getFQCLN());

                if (isset($trait_storage->methods[$method_name_lc])) {
                    $template_method_id = new MethodIdentifier($trait_storage->name, $method_name_lc);
                }
            }
        }

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $codebase->methods->getClassLikeStorageForMethod($template_method_id),
            $class_storage,
            $method_name_lc,
            $lhs_type_part,
            $lhs_var_id === '$this',
        );

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        try {
            $method_storage = $codebase->methods->getStorage($declaring_method_id ?? $method_id);
        } catch (UnexpectedValueException) {
            $method_storage = null;
        }

        self::renameCall($statements_analyzer, $stmt_name, $declaring_method_id);

        $method_template_params = [];
        $if_this_is_type = null;

        if ($method_storage && $method_storage->method_details?->if_this_is_type) {
            // in a trait, `self` is the class using it
            $self_class = $codebase->methods->getAppearingMethodId($method_id)->fq_class_name ?? $fq_class_name;
            $if_this_is_type = TypeExpander::expandUnion(
                $codebase,
                $method_storage->method_details?->if_this_is_type,
                $self_class,
                $fq_class_name,
                $codebase->classlike_storage_provider->get($self_class)->parent_class,
                final: true,
            );

            $method_template_result = new TemplateResult($method_storage->template_types ?: [], []);

            TemplateStandinTypeReplacer::fillTemplateResult(
                $if_this_is_type,
                $method_template_result,
                $codebase,
                null,
                new Union([$lhs_type_part]),
            );

            $method_template_params = $method_template_result->lower_bounds;
        }

        $template_result = new TemplateResult([], $class_template_params ?: []);
        $template_result->receiver_bindings = $class_template_params ?? [];
        $template_result->addMissingLowerBounds($method_template_params);

        if ($inferred_template_result) {
            $template_result->addMissingLowerBounds($inferred_template_result->lower_bounds);
        }
        if ($method_storage && $method_storage->template_types) {
            $template_result->template_types += $template_result->bindReceiverTemplatesInBounds(
                $method_storage->template_types,
                $codebase,
            );
        }

        // a template (or intersection) receiver keeps `static` as declared, which the return type expansion resolves,
        // and so does the class using a trait the call is in, whose closures every class using it shares
        if ($static_type instanceof TNamedObject
            && !$static_type->extra_types
            && (strtolower($static_type->value) === strtolower($method_id->fq_class_name)
                || $codebase->classExtendsOrImplements($static_type->value, $method_id->fq_class_name))
        ) {
            $static_class_is_final = $codebase->classlike_storage_provider->get($static_type->value)->hasFlag(ClassLikeStorage::FINAL);

            // a static method has no instance: its `static` is the class of the receiver, as for the return type
            if ($method_storage !== null && $method_storage->hasFlag(FunctionLikeStorage::IS_STATIC)) {
                $static_type = MethodCallReturnTypeFetcher::getStaticMethodReceiver($static_type);
            }

            if (self::isStaticOfTraitUser(
                $statements_analyzer,
                $context,
                $static_type->value,
                $static_type->is_static,
            )) {
                $template_result->trait_user_static_type = $static_type;
            } else {
                $template_result->static_class_type = $static_type;
            }

            $template_result->static_class_is_final = $static_class_is_final;
        } elseif ($mixin_user_class !== null) {
            // what a closure argument is given is an object of the mixin, whether __call() forwards the call to one or
            // the object runs the method as the mixin
            $template_result->static_class_type = $lhs_type_part;
            $template_result->static_class_is_final = $class_storage->hasFlag(ClassLikeStorage::FINAL);
        }

        // what is read from a `*` receiver is as unknown as the receiver, and what is written to it is never
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $class_storage,
            $lhs_type_part,
            $class_template_params,
        );

        $is_first_class_callable = $stmt->isFirstClassCallable();

        if ($is_first_class_callable) {
            $codebase->analyzer->addMethodCallable($codebase, $method_id);
        }

        $overload = null;

        if ($method_storage && ($method_storage->details?->overloads ?? []) !== [] && !$is_first_class_callable) {
            $overload = OverloadSelector::selectOrReal(
                $statements_analyzer,
                $codebase,
                $args,
                $context,
                $method_storage->details?->overloads ?? [],
                $method_storage,
                $template_result->static_class_type ?? $method_id->fq_class_name,
                $template_result->static_class_type !== null
                    ? $template_result->static_class_is_final
                    : $class_storage->hasFlag(ClassLikeStorage::FINAL),
            );
        }

        $args_checked = $is_first_class_callable || self::checkMethodArgs(
            $method_id,
            $args,
            $template_result,
            $context,
            $name_location,
            $statements_analyzer,
            false,
            $overload,
            $intersection_method_ids,
            $class_storage,
        );

        // `$this->__construct()` of a final class runs the constructor the class declares or inherits
        if ($declaring_method_id !== null
            && !$is_first_class_callable
            && $class_storage->final
            && strtolower($stmt_name->name) === '__construct'
        ) {
            NewAnalyzer::checkLiteralDateArgument($statements_analyzer, $codebase, $args, $declaring_method_id);
        }

        // the arguments are evaluated before the body runs: `$this->init($this->p)` reads the property before `init()`
        // sets it
        if ($stmt->var instanceof PhpParser\Node\Expr\Variable
            && $context->collect_initializations
            && $stmt->var->name === 'this'
            && $source instanceof FunctionLikeAnalyzer
        ) {
            self::collectSpecialInformation($source, $stmt_name->name, $context);
        }

        if (!$args_checked) {
            return Type::getMixed();
        }

        // a return type provider of the class whose `@mixin` the method was found through types the call first, with
        // the template params of that class
        $premixin_method_id = $method_id;
        $premixin_type_params = $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null;
        /** @var TNamedObject|null $static_mixin_host set by AtomicStaticCallAnalyzer */
        $static_mixin_host = $stmt->getAttribute(self::STATIC_MIXIN_HOST_ATTRIBUTE);

        if ($mixin_user_class !== null) {
            $premixin_method_id = new MethodIdentifier($mixin_user_class, $method_name_lc);
            $premixin_type_params = $mixin_user_type_params;
        } elseif ($static_mixin_host !== null && $method_name_lc === strtolower($stmt_name->name)) {
            $premixin_method_id = new MethodIdentifier($static_mixin_host->value, $method_name_lc);
            $premixin_type_params = $static_mixin_host instanceof TGenericObject
                ? $static_mixin_host->type_params
                : null;
        }

        $return_type_candidate = MethodCallReturnTypeFetcher::fetch(
            $statements_analyzer,
            $codebase,
            $stmt,
            $context,
            $method_id,
            $declaring_method_id,
            $premixin_method_id,
            $cased_method_id,
            $lhs_type_part,
            $static_type,
            $args,
            $template_result,
            $overload,
            $premixin_type_params,
        );

        // set here rather than in fetch(), whose early returns (e.g. for a return type provider) would skip it
        if (!$is_first_class_callable) {
            if ($codebase->methods->getMethodReturnsByRef($method_id)) {
                $result->returns_by_ref = true;
            } else {
                $result->returns_by_value = true;
            }
        }

        if (($method_storage?->hasFlag(FunctionLikeStorage::HAS_YIELD) === true || $method_storage?->hasFlag(FunctionLikeStorage::RETURNS_FRESH) === true) && !$is_first_class_callable) {
            // a generator method always returns a new generator, and `@psalm-return-fresh` a new object: nothing
            // else holds it
            $return_type_candidate = $return_type_candidate->setProperties(['reference_free' => true]);
        }

        $in_call_map = Methods::isInCallMap($codebase->classlike_storage_provider, $declaring_method_id ?? $method_id);

        // a closure of the method (`$o->m(...)`) gives the same access to it as a call
        if ($in_call_map) {
            MethodCallProhibitionAnalyzer::checkBuiltinDeprecation(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
                $stmt_name->name,
            );
            MethodCallProhibitionAnalyzer::checkDeprecated(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );
            MethodCallProhibitionAnalyzer::checkForbidden(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );
        } else {
            MethodCallProhibitionAnalyzer::analyze(
                $statements_analyzer,
                $context,
                $method_id,
                $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName(),
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($is_first_class_callable) {
            ReturnsThisAnalyzer::markCallableReturningThis($codebase, $stmt, $method_id, $method_storage);

            return $return_type_candidate;
        }

        if ($method_storage) {
            GlobalAnalyzer::readGlobalsWrittenBy(
                $statements_analyzer,
                $context,
                $method_storage,
                $stmt->getArgs(),
            );
        }

        if (!$in_call_map) {
            $getter_return_type = self::getMagicGetterOrSetterProperty(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $context,
                $fq_class_name,
                $class_storage,
                $method_storage,
                $lhs_type_part,
            );

            // the docblock says what the getter returns, not where it comes from
            if ($getter_return_type) {
                $return_type_candidate = $getter_return_type->setParentNodes($return_type_candidate->parent_nodes);
            }
        }

        if ($method_storage) {
            if ($if_this_is_type) {
                self::checkIfThisIs(
                    $statements_analyzer,
                    $name_location,
                    $lhs_type_part,
                    $if_this_is_type,
                    $template_result,
                );
            }

            if ($method_storage->method_details?->self_out_type && ($lhs_var_id !== null || $method_storage->hasFlag(FunctionLikeStorage::RETURNS_THIS))) {
                $self_out_type = self::getSelfOutType(
                    $codebase,
                    $method_storage->method_details?->self_out_type,
                    $class_storage,
                    $fq_class_name,
                    $lhs_type_part,
                    $static_type,
                    $method_id,
                    count($args),
                    $template_result,
                );

                if ($lhs_var_id !== null) {
                    $context->vars_in_scope[$lhs_var_id] = $self_out_type->setParentNodes(
                        $context->vars_in_scope[$lhs_var_id]->parent_nodes ?? [],
                    );
                }

                // the object returned is the one the method changed
                if ($method_storage->hasFlag(FunctionLikeStorage::RETURNS_THIS)) {
                    $return_type_candidate = $self_out_type->setParentNodes($return_type_candidate->parent_nodes);
                }
            }

            // a method of a mixin runs through the __call() of the class using the mixin
            $magic_method_id = $mixin_user_class !== null
                ? $codebase->methods->getDeclaringMethodId(new MethodIdentifier($mixin_user_class, '__call'))
                : null;
            $purity_method_storage = $method_storage;
            $purity_class_storage = $class_storage;
            $purity_class_template_params = $class_template_params ?? [];
            $purity_receiver_type = $lhs_type_part instanceof TGenericObject ? $lhs_type_part : null;

            if ($magic_method_id !== null && $mixin_user_class !== null) {
                $purity_method_storage = clone $codebase->methods->getStorage($magic_method_id);
                $purity_method_storage->setParams($method_storage->params);
                $purity_method_storage->setDetail('purity_from_templates', $method_storage->details?->purity_from_templates ?? []);
                $purity_class_storage = $codebase->classlike_storage_provider->get($mixin_user_class);
                $purity_receiver_type = $mixin_user_type_params !== null
                    ? new TGenericObject($purity_class_storage->name, $mixin_user_type_params)
                    : null;
                $purity_class_template_params = ClassTemplateParamCollector::addMagicCallParams(
                    $codebase,
                    $purity_class_template_params,
                    $purity_class_storage,
                    $purity_receiver_type ?? new TNamedObject($purity_class_storage->name),
                    $lhs_var_id === '$this',
                );
            }

            if ($context->collect_initializations) {
                MethodCallPurityAnalyzer::analyzeMemoization(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $lhs_var_id,
                    $method_id,
                    $purity_method_storage,
                    $purity_class_storage,
                    $context,
                    $codebase->config,
                    $result,
                    $template_result,
                    $purity_class_template_params,
                );
            } else {
                MethodCallPurityAnalyzer::analyze(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $lhs_var_id,
                    $cased_method_id,
                    $method_id,
                    $purity_method_storage,
                    $purity_class_storage,
                    $context,
                    $codebase->config,
                    $result,
                    $template_result,
                    $purity_class_template_params,
                    $runs_on_mixin,
                    $purity_receiver_type,
                );
            }

            $has_packed_arg = false;
            foreach ($args as $arg) {
                $has_packed_arg = $has_packed_arg || $arg->unpack;
            }

            if (!$has_packed_arg) {
                $has_variadic_param = $method_storage->hasFlag(FunctionLikeStorage::VARIADIC);

                foreach ($method_storage->params as $param) {
                    $has_variadic_param = $has_variadic_param || $param->hasFlag(FunctionLikeParameter::IS_VARIADIC);
                }

                if ($has_variadic_param || count($method_storage->params) >= count($args) || $in_call_map) {
                    $result->too_many_arguments = false;
                } else {
                    $result->too_many_arguments_method_ids[] = $declaring_method_id ?? $method_id;
                }
            }

            self::applyAssertions(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $args,
                $context,
                $lhs_type_part,
                $static_type,
                $lhs_var_id,
                $method_id,
                $fq_class_name,
                $method_storage,
                $class_storage,
                $template_result,
            );
        }

        $return_type_candidate = self::dispatchAfterMethodCallAnalysis(
            $statements_analyzer,
            $stmt,
            $method_id,
            $context,
            $return_type_candidate,
        );

        return $return_type_candidate ?? Type::getMixed();
    }

    /**
     * Reports a call on an object that is not what `@psalm-if-this-is` asks for
     */
    private static function checkIfThisIs(
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $name_location,
        TNamedObject $lhs_type_part,
        Union $if_this_is_type,
        TemplateResult $template_result,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $class_type = new Union([$lhs_type_part]);
        $expected_type = TemplateInferredTypeReplacer::replace($if_this_is_type, $template_result, $codebase);

        if (!UnionTypeComparator::isContainedBy($codebase, $class_type, $expected_type)) {
            IssueBuffer::maybeAdd(
                new IfThisIsMismatch(
                    'Class type must be ' . $if_this_is_type->getId() . ' current type ' . $class_type->getId(),
                    $name_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * What the object is after the call of a method with `@psalm-self-out`
     *
     * @param TNamedObject|TTemplateParam|null $static_type
     */
    private static function getSelfOutType(
        Codebase $codebase,
        Union $self_out_type,
        ClassLikeStorage $class_storage,
        string $fq_class_name,
        TNamedObject $lhs_type_part,
        ?Atomic $static_type,
        MethodIdentifier $method_id,
        int $arg_count,
        TemplateResult $template_result,
    ): Union {
        $binds_static = MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $static_type);
        // `self`, and the class whose templates the arguments of `static<...>` are, is where the method appears
        $declaring_class = $codebase->methods->getAppearingMethodId($method_id)->fq_class_name ?? $fq_class_name;

        if ($static_type !== null && $static_type->extra_types !== []) {
            $static_type = self::getStaticOfIntersectionReceiver($codebase, $static_type, $lhs_type_part, $method_id);
        }

        if ($template_result->lower_bounds) {
            $self_out_type = TypeExpander::expandUnion(
                $codebase,
                $self_out_type,
                $declaring_class,
                null,
                $class_storage->parent_class,
                true,
                false,
                $binds_static,
                true,
            );
        }

        return TypeExpander::expandUnion(
            $codebase,
            MethodCallReturnTypeFetcher::replaceTemplateTypes(
                $self_out_type,
                $template_result,
                $method_id,
                $arg_count,
                $codebase,
            ),
            $declaring_class,
            $static_type,
            $class_storage->parent_class,
            true,
            false,
            $binds_static,
            true,
        );
    }

    /**
     * What `static` is in the `@psalm-self-out` of a method called on a member of an intersection: that member, with
     * the others, but for those whose own declaration of the method says what they become
     */
    private static function getStaticOfIntersectionReceiver(
        Codebase $codebase,
        TNamedObject|TTemplateParam $receiver,
        TNamedObject $called_member,
        MethodIdentifier $method_id,
    ): TNamedObject|TTemplateParam {
        $member = $receiver->setIntersectionTypes([]);
        $others = $receiver->extra_types;
        $called_class = strtolower($called_member->value);

        if (!$member instanceof TNamedObject || strtolower($member->value) !== $called_class) {
            foreach ($others as $key => $other) {
                if ($other instanceof TNamedObject && strtolower($other->value) === $called_class) {
                    unset($others[$key]);
                    $others[$member->getKey()] = $member;
                    $member = $other;
                    break;
                }
            }
        }

        foreach ($others as $key => $other) {
            if (!$other instanceof TNamedObject
                || !$codebase->classlike_storage_provider->has(strtolower($other->value))
            ) {
                continue;
            }

            $other_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($other->value, $method_id->method_name),
            );

            if ($other_method_id !== null
                && $codebase->methods->hasStorage($other_method_id)
                && $codebase->methods->getStorage($other_method_id)->method_details?->self_out_type
            ) {
                unset($others[$key]);
            }
        }

        return $member->setIntersectionTypes($others);
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @param TNamedObject|TTemplateParam|null $static_type
     * @param non-falsy-string|null $lhs_var_id
     */
    private static function applyAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        array $args,
        Context $context,
        TNamedObject $lhs_type_part,
        ?Atomic $static_type,
        ?string $lhs_var_id,
        MethodIdentifier $method_id,
        string $fq_class_name,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        TemplateResult $template_result,
    ): void {
        // `static` in the called method: the caller's on `$this` or on an object of type `static`, the class of the
        // object when it has no subclass
        $assertion_static_class = $lhs_var_id === '$this'
            || ($lhs_type_part->is_static && $lhs_type_part->value === $context->self)
            ? 'static'
            : ($class_storage->hasFlag(ClassLikeStorage::FINAL) ? $fq_class_name : null);

        // what `static` is in the types of the assertions: the type of the object, late static when the object may
        // be of a subclass
        if ($static_type instanceof TNamedObject
            && !MethodCallReturnTypeFetcher::isFinalReceiver($statements_analyzer->codebase, $static_type)
        ) {
            $static_type = $static_type->setIsStatic(true);
        }

        self::applyMethodAssertions(
            $statements_analyzer,
            $stmt,
            $stmt_name,
            $args,
            $method_id,
            $method_storage,
            $class_storage,
            $template_result,
            $context,
            $fq_class_name,
            $lhs_var_id,
            $assertion_static_class,
            $static_type,
            $static_type ?? $fq_class_name,
        );
    }

    /**
     * Applies the rename of the method that `psalm-refactor` was asked for to a call or a first-class callable
     */
    private static function renameCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Identifier $stmt_name,
        ?MethodIdentifier $declaring_method_id,
    ): void {
        $methods_to_rename = $statements_analyzer->codebase->methods_to_rename;

        // a name the call doesn't spell (`$object->$name()`) has no source to rename
        if (!$methods_to_rename || $stmt_name instanceof VirtualNode || $declaring_method_id === null) {
            return;
        }

        $new_method_name = $methods_to_rename[strtolower((string) $declaring_method_id)] ?? null;

        if ($new_method_name !== null) {
            FileManipulationBuffer::add($statements_analyzer->getFilePath(), [
                new FileManipulation(
                    (int) $stmt_name->getAttribute('startFilePos'),
                    (int) $stmt_name->getAttribute('endFilePos') + 1,
                    $new_method_name,
                ),
            ]);
        }
    }

    /**
     * Check properties accessed with magic getters and setters.
     * If `@psalm-seal-properties` is set, they must be defined.
     * If an `@property` annotation is specified, the setter must set something with the correct
     * type.
     */
    private static function getMagicGetterOrSetterProperty(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        ?MethodStorage $method_storage,
        TNamedObject $lhs_type_part,
    ): ?Union {
        $method_name = strtolower($stmt_name->name);
        if (!in_array($method_name, ['__get', '__set'], true)) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;

        // by the offset of their parameter: the arguments may be named
        $arg_values = [];

        foreach ($stmt->getArgs() as $arg_offset => $arg) {
            if ($arg->unpack) {
                break;
            }

            $param_offset = ArgumentsAnalyzer::getParamOffsetOfArg($method_storage->params ?? [], $arg, $arg_offset);

            if ($param_offset !== null) {
                $arg_values[$param_offset] = $arg->value;
            }
        }

        $name_arg = $arg_values[0] ?? null;

        if (!$name_arg instanceof PhpParser\Node\Scalar\String_) {
            return null;
        }

        $prop_name = $name_arg->value;
        $property_id = $fq_class_name . '::$' . $prop_name;
        $location = new CodeLocation($statements_analyzer, $stmt);
        $is_get = $method_name === '__get';

        $codebase->propertyExists($property_id, $is_get, $statements_analyzer, $context, $location);

        $pseudo_types = $is_get ? $class_storage->magic?->pseudo_property_get_types ?? [] : $class_storage->magic?->pseudo_property_set_types ?? [];
        $pseudo_type = $pseudo_types['$' . $prop_name] ?? null;

        if ($pseudo_type === null) {
            // If `@psalm-seal-properties` is set, the property must be defined with
            // a `@property` annotation
            if ($class_storage->hasSealedProperties($codebase->config)) {
                $message = 'Instance property ' . $property_id . ' is not defined';

                IssueBuffer::maybeAdd(
                    $is_get
                        ? new UndefinedThisPropertyFetch($message, $location, $property_id)
                        : new UndefinedThisPropertyAssignment($message, $location, $property_id),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            return null;
        }

        if ($is_get) {
            return AtomicPropertyFetchAnalyzer::getPseudoPropertyReadType(
                $codebase,
                $class_storage,
                $prop_name,
                $lhs_type_part,
                null,
            );
        }

        $value_type = isset($arg_values[1]) ? $statements_analyzer->node_data->getType($arg_values[1]) : null;

        if ($value_type !== null) {
            $pseudo_type = TypeExpander::expandUnion(
                $codebase,
                $pseudo_type,
                $fq_class_name,
                new TNamedObject($fq_class_name),
                $class_storage->parent_class,
            );

            // a template of the class is what the object's type arguments say
            if ($lhs_type_part instanceof TGenericObject) {
                $pseudo_type = AtomicPropertyFetchAnalyzer::localizePropertyType(
                    $codebase,
                    $pseudo_type,
                    $lhs_type_part,
                    $class_storage,
                    $class_storage,
                    true,
                );
            }

            self::checkMagicSetterValue(
                $statements_analyzer,
                $location,
                $prop_name,
                $property_id,
                $value_type,
                $pseudo_type,
            );
        }

        return null;
    }

    /**
     * The value passed to the magic setter must have the type of the `@property` annotation
     */
    private static function checkMagicSetterValue(
        StatementsAnalyzer $statements_analyzer,
        CodeLocation $location,
        string $prop_name,
        string $property_id,
        Union $value_type,
        Union $pseudo_type,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $comparison_result = new TypeComparisonResult();

        $type_match_found = UnionTypeComparator::isContainedBy(
            $codebase,
            $value_type,
            $pseudo_type,
            $value_type->ignore_nullable_issues,
            $value_type->ignore_falsable_issues,
            $comparison_result,
        );

        $reports_mismatch = !$type_match_found && !$comparison_result->type_coerced_from_mixed;

        if (!$comparison_result->type_coerced && !$reports_mismatch) {
            return;
        }

        $explanation = MismatchReasonPrinter::explain(
            $codebase,
            $value_type,
            $pseudo_type,
            $value_type->ignore_nullable_issues,
            $value_type->ignore_falsable_issues,
        );

        if ($comparison_result->type_coerced) {
            $before = $prop_name . ' expects \'' . $pseudo_type->getId() . '\',  parent type `';
            $message = $before . (string) $value_type . '` provided' . $explanation->lines;
            $issue = $comparison_result->type_coerced_from_mixed
                ? new MixedPropertyTypeCoercion($message, $location, $property_id)
                : new PropertyTypeCoercion($message, $location, $property_id);

            IssueBuffer::maybeAdd(
                TypeMismatchReporter::explained($issue, $explanation, $before, '` provided'),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($reports_mismatch) {
            $is_possible = UnionTypeComparator::canBeContainedBy(
                $codebase,
                $value_type,
                $pseudo_type,
                true,
                true,
                coerced_parts_match: true,
            );
            $before = $prop_name . ' with declared type \'' . (string) $pseudo_type . '\' cannot be assigned '
                . ($is_possible ? 'possibly different ' : '') . 'type \'';
            $message = $before . (string) $value_type . '\'' . $explanation->lines;
            $issue = $is_possible
                ? new PossiblyInvalidPropertyAssignmentValue($message, $location, $property_id)
                : new InvalidPropertyAssignmentValue($message, $location, $property_id);

            IssueBuffer::maybeAdd(
                TypeMismatchReporter::explained($issue, $explanation, $before, '\''),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * `$closure->call($newThis, ...$args)` calls the closure with `$newThis` bound: it is analysed
     * like `$closure(...$args)`, and what the closure writes to its `$this` is written to `$newThis`,
     * which costs what writing it as a receiver would.
     *
     * @param list<PhpParser\Node\Arg> $args those after $newThis
     */
    private static function analyzeClosureCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        PhpParser\Node\Expr $new_this,
        array $args,
        Context $context,
    ): Union {
        $was_inside_call = $context->inside_call;
        $context->inside_call = true;
        ExpressionAnalyzer::analyze($statements_analyzer, $new_this, $context);
        $context->inside_call = $was_inside_call;

        $return_type = self::analyzeAsFunctionCall($statements_analyzer, $stmt, $args, $context);

        $closure_type = $statements_analyzer->node_data->getType($stmt->var);

        if ($closure_type !== null) {
            $closure_capabilities = Capabilities::NONE;

            foreach ($closure_type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TClosure) {
                    $closure_capabilities |= CallPurityResolver::resolvePurity(
                        $atomic_type->purity,
                        $statements_analyzer,
                    );
                }
            }

            $receiver_capabilities = MethodCallPurityAnalyzer::getCapabilitiesForReceiver(
                $closure_capabilities & (Capabilities::WRITE_THIS_PROPS | Capabilities::WRITE_PROPS),
                ReturnsThisAnalyzer::isReceiverThis($new_this),
                MethodCallPurityAnalyzer::isFromGlobalState($statements_analyzer, $new_this),
            ) & ~$closure_capabilities;

            if ($receiver_capabilities !== Capabilities::NONE) {
                $statements_analyzer->signalMutation(
                    $receiver_capabilities,
                    $context,
                    'method Closure::call',
                    ImpureMethodCall::class,
                    $stmt->name,
                );
            }
        }

        return $return_type;
    }

    /**
     * Analyses `$closure->m(...$args)` as `$closure(...$args)`
     *
     * @param array<PhpParser\Node\Arg|PhpParser\Node\ArgPlaceholder|PhpParser\Node\VariadicPlaceholder> $args
     */
    private static function analyzeAsFunctionCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        array $args,
        Context $context,
    ): Union {
        $fake_function_call = new VirtualFuncCall($stmt->var, $args, $stmt->getAttributes());

        FunctionCallAnalyzer::analyze($statements_analyzer, $fake_function_call, $context);
        GlobalStateAnalyzer::forwardCall($fake_function_call, $stmt);

        return $statements_analyzer->node_data->getType($fake_function_call) ?? Type::getMixed();
    }
}

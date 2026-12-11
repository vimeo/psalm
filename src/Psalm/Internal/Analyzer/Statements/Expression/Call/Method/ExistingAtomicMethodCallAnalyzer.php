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
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\MismatchReasonPrinter;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\TypeMismatchReporter;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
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
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualNode;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_slice;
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
     * @param  ?MethodIdentifier $mixin_magic_method_id the magic method PHP runs for a call through `$mixin_user_class`
     * @param  TNamedObject|TTemplateParam|null $handed_back_type what `static` and `$this` returned by the method are,
     *                                                           when not the mixin it runs on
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
        ?TemplateResult $inferred_template_result = null,
        ?string $mixin_user_class = null,
        array $intersection_method_ids = [],
        ?array $mixin_user_type_params = null,
        ?MethodIdentifier $mixin_magic_method_id = null,
        ?Atomic $handed_back_type = null,
    ): Union {
        // a method of a mixin runs on an object no variable holds
        $receiver_var_id = $mixin_user_class !== null ? null : $lhs_var_id;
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
                new CodeLocation($statements_analyzer->getSource(), $stmt),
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

            $fake_function_call = new VirtualFuncCall(
                $stmt->var,
                $args,
                $stmt->getAttributes(),
            );

            FunctionCallAnalyzer::analyze(
                $statements_analyzer,
                $fake_function_call,
                $context,
            );

            return $statements_analyzer->node_data->getType($fake_function_call) ?? Type::getMixed();
        }

        if ($fq_class_name === 'Closure'
            && $method_name_lc === 'call'
            && !$stmt->isFirstClassCallable()
            && isset($args[0])
            && !$args[0]->unpack
            && $args[0]->name === null
        ) {
            MethodCallProhibitionAnalyzer::checkForbidden(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
            );

            return self::analyzeClosureCall($statements_analyzer, $stmt, $args, $context);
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

        $parent_source = $statements_analyzer->getSource();

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $codebase->methods->getClassLikeStorageForMethod($method_id),
            $class_storage,
            $method_name_lc,
            $lhs_type_part,
            $lhs_var_id === '$this',
        );

        if ($lhs_var_id === '$this' && $parent_source instanceof FunctionLikeAnalyzer) {
            $grandparent_source = $parent_source->getSource();

            if ($grandparent_source instanceof TraitAnalyzer) {
                $fq_trait_name = $grandparent_source->getFQCLN();

                $fq_trait_name_lc = strtolower($fq_trait_name);

                $trait_storage = $codebase->classlike_storage_provider->get($fq_trait_name_lc);

                if (isset($trait_storage->methods[$method_name_lc])) {
                    $trait_method_id = new MethodIdentifier($trait_storage->name, $method_name_lc);

                    $class_template_params = ClassTemplateParamCollector::collect(
                        $codebase,
                        $codebase->methods->getClassLikeStorageForMethod($trait_method_id),
                        $class_storage,
                        $method_name_lc,
                        $lhs_type_part,
                        true,
                    );
                }
            }
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        try {
            $method_storage = $codebase->methods->getStorage($declaring_method_id ?? $method_id);
        } catch (UnexpectedValueException) {
            $method_storage = null;
        }

        $method_template_params = [];

        if ($method_storage && $method_storage->if_this_is_type) {
            $method_template_result = new TemplateResult($method_storage->template_types ?: [], []);

            TemplateStandinTypeReplacer::fillTemplateResult(
                $method_storage->if_this_is_type,
                $method_template_result,
                $codebase,
                null,
                new Union([$lhs_type_part]),
            );

            $method_template_params = $method_template_result->lower_bounds;
        }

        $template_result = new TemplateResult([], $class_template_params ?: []);
        $template_result->lower_bounds += $method_template_params;

        if ($inferred_template_result) {
            $template_result->lower_bounds += $inferred_template_result->lower_bounds;
        }
        if ($method_storage && $method_storage->template_types) {
            $receiver_bindings = $class_template_params ?? [];
            $method_template_types = $method_storage->template_types;

            // the `as` types of the method's templates name the class templates, which take the receiver's bindings
            if ($receiver_bindings !== []) {
                $receiver_template_result = new TemplateResult([], $receiver_bindings);

                foreach ($method_template_types as $template_name => $type_map) {
                    foreach ($type_map as $defining_id => $as_type) {
                        $method_template_types[$template_name][$defining_id]
                            = TemplateInferredTypeReplacer::replace($as_type, $receiver_template_result, $codebase);
                        $template_result->receiver_bound_template_types[$template_name][$defining_id] = true;
                    }
                }
            }

            $template_result->template_types += $method_template_types;
        }

        // a template (or intersection) receiver keeps `static` as declared, which the return type expansion resolves;
        // so does one the method is not of (a `@mixin` user), as the arguments are checked with the method's class,
        // and the class using a trait the call is in, whose closures every class using it shares
        if ($static_type instanceof TNamedObject
            && !$static_type->extra_types
            && (strtolower($static_type->value) === strtolower($method_id->fq_class_name)
                || $codebase->classExtendsOrImplements($static_type->value, $method_id->fq_class_name))
            && !self::isStaticOfTraitUser(
                $statements_analyzer,
                $context,
                $static_type->value,
                $static_type->is_static,
            )
        ) {
            $template_result->static_class_type = $static_type;
            $template_result->static_class_is_final = $codebase->classlike_storage_provider->get($static_type->value)
                ->final;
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

        $overload = null;

        if ($method_storage && $method_storage->overloads !== [] && !$is_first_class_callable) {
            $overload = OverloadSelector::selectOrReal(
                $statements_analyzer,
                $codebase,
                $args,
                $context,
                $method_storage->overloads,
                $method_storage,
                $template_result->static_class_type ?? $method_id->fq_class_name,
                $template_result->static_class_type !== null
                    ? $template_result->static_class_is_final
                    : $class_storage->final,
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
        ) !== false;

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

        if ($mixin_user_class !== null) {
            $premixin_method_id = new MethodIdentifier($mixin_user_class, $method_name_lc);
            $premixin_type_params = $mixin_user_type_params;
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
            $result,
            $template_result,
            $overload,
            $premixin_type_params,
            $handed_back_type,
        );

        if (($method_storage?->has_yield
                || ($method_storage?->returns_fresh
                    // not when the call hands back another object for the returned `static`
                    && ($handed_back_type === null
                        || $method_storage->return_type === null
                        || MethodCallReturnTypeFetcher::expandHandedBack(
                            $codebase,
                            $method_storage->return_type,
                            $handed_back_type,
                            $fq_class_name,
                        ) === $method_storage->return_type)))
            && !$is_first_class_callable
        ) {
            // a generator method always returns a new generator, and `@psalm-return-fresh` a new object: nothing
            // else holds it
            $return_type_candidate = $return_type_candidate->setProperties(['reference_free' => true]);
        }

        // a closure of a method of a mixin calls the magic method of the class, as a call does
        $magic_method_id = $mixin_magic_method_id !== null
            ? $codebase->methods->getDeclaringMethodId($mixin_magic_method_id)
            : null;

        if ($is_first_class_callable && $magic_method_id !== null && $mixin_magic_method_id !== null) {
            // the closure writes the properties of the receiver, the caller's `$this` only for a static call in an
            // object context or a call on `$this`
            $magic_capabilities = MethodCallPurityAnalyzer::getCapabilitiesForReceiver(
                $codebase->methods->getStorage($magic_method_id)->capabilities,
                MethodCallPurityAnalyzer::isReceiverThis($stmt->var)
                    || ($mixin_magic_method_id->method_name === '__call'
                        && $stmt->getAttribute(self::STATIC_MIXIN_ATTRIBUTE) !== null),
                MethodCallPurityAnalyzer::isFromGlobalState($statements_analyzer, $stmt->var),
            );
            $closures = [];

            foreach ($return_type_candidate->getAtomicTypes() as $atomic_type) {
                $closures[] = $atomic_type instanceof TClosure
                    ? $atomic_type->setPurity($magic_capabilities)
                    : $atomic_type;
            }

            $return_type_candidate = $return_type_candidate->setTypes($closures);
        }

        $in_call_map = InternalCallMapHandler::inCallMap((string) ($declaring_method_id ?? $method_id));

        // a closure of the method (`$o->m(...)`) gives the same access to it as a call
        if ($in_call_map) {
            MethodCallProhibitionAnalyzer::checkBuiltinDeprecation(
                $statements_analyzer,
                $method_id,
                $name_location,
                $statements_analyzer->getSuppressedIssues(),
                $stmt_name->name,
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
            return $return_type_candidate;
        }

        if ($method_storage) {
            GlobalAnalyzer::readGlobalsWrittenBy($statements_analyzer, $context, $method_storage);
        }

        if (!$in_call_map) {
            $getter_return_type = self::getMagicGetterOrSetterProperty(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $context,
                $fq_class_name,
                $lhs_type_part,
            );

            if ($getter_return_type) {
                $return_type_candidate = $getter_return_type;
            }
        }

        if ($method_storage) {
            if ($method_storage->if_this_is_type) {
                $class_type = new Union([$lhs_type_part]);
                $if_this_is_type = TemplateInferredTypeReplacer::replace(
                    $method_storage->if_this_is_type,
                    $template_result,
                    $codebase,
                );

                if (!UnionTypeComparator::isContainedBy($codebase, $class_type, $if_this_is_type)) {
                    IssueBuffer::maybeAdd(
                        new IfThisIsMismatch(
                            'Class type must be ' . $method_storage->if_this_is_type->getId()
                            . ' current type ' . $class_type->getId(),
                            $name_location,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }

            // the object a method of a mixin changed is returned only when the call hands back the mixin
            $returns_self_out = $method_storage->returns_this && $handed_back_type === null;

            if ($method_storage->self_out_type && ($receiver_var_id !== null || $returns_self_out)) {
                $self_out_candidate = $method_storage->self_out_type;

                if ($template_result->lower_bounds) {
                    $self_out_candidate = TypeExpander::expandUnion(
                        $codebase,
                        $self_out_candidate,
                        $fq_class_name,
                        null,
                        $class_storage->parent_class,
                        true,
                        false,
                        MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $static_type),
                        true,
                    );
                }

                $self_out_candidate = MethodCallReturnTypeFetcher::replaceTemplateTypes(
                    $self_out_candidate,
                    $template_result,
                    $method_id,
                    count($args),
                    $codebase,
                );

                $self_out_candidate = TypeExpander::expandUnion(
                    $codebase,
                    $self_out_candidate,
                    $fq_class_name,
                    $static_type,
                    $class_storage->parent_class,
                    true,
                    false,
                    MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $static_type),
                    true,
                );

                if ($receiver_var_id !== null) {
                    $context->vars_in_scope[$receiver_var_id] = $self_out_candidate;
                }

                // the object returned is the one the method changed
                if ($returns_self_out) {
                    $return_type_candidate = $self_out_candidate->setParentNodes($return_type_candidate->parent_nodes);
                }
            }

            if (!$context->collect_initializations) {
                // a method of a mixin runs through the magic method of the class using the mixin
                $purity_method_storage = $method_storage;
                $purity_class_storage = $class_storage;
                $purity_stmt = $stmt;

                if ($magic_method_id !== null && $mixin_magic_method_id !== null) {
                    $purity_method_storage = clone $codebase->methods->getStorage($magic_method_id);
                    $purity_method_storage->setParams($method_storage->params);
                    $purity_method_storage->purity_from_templates = $method_storage->purity_from_templates;
                    $purity_class_storage = $codebase->classlike_storage_provider->get(
                        $mixin_magic_method_id->fq_class_name,
                    );

                    // a static call in an object context runs the __call() of `$this`
                    if ($mixin_magic_method_id->method_name === '__call'
                        && $stmt->getAttribute(self::STATIC_MIXIN_ATTRIBUTE) !== null
                    ) {
                        $purity_stmt = new VirtualMethodCall(
                            new VirtualVariable('this', $stmt->var->getAttributes()),
                            $stmt->name,
                            $stmt->args,
                            $stmt->getAttributes(),
                        );
                    }
                }

                MethodCallPurityAnalyzer::analyze(
                    $statements_analyzer,
                    $codebase,
                    $purity_stmt,
                    $purity_stmt === $stmt ? $lhs_var_id : '$this',
                    $cased_method_id,
                    $method_id,
                    $purity_method_storage,
                    $purity_class_storage,
                    $context,
                    $codebase->config,
                    $result,
                    $template_result,
                    $class_template_params ?? [],
                );
            }

            $has_packed_arg = false;
            foreach ($args as $arg) {
                $has_packed_arg = $has_packed_arg || $arg->unpack;
            }

            if (!$has_packed_arg) {
                $has_variadic_param = $method_storage->variadic;

                foreach ($method_storage->params as $param) {
                    $has_variadic_param = $has_variadic_param || $param->is_variadic;
                }

                for ($i = count($args), $j = count($method_storage->params); $i < $j; ++$i) {
                    $param = $method_storage->params[$i];

                    if (!$param->is_optional
                        && !$param->is_variadic
                        && !$in_call_map
                    ) {
                        $result->too_few_arguments = true;
                        $result->too_few_arguments_method_ids[] = $declaring_method_id ?? $method_id;
                    }
                }

                if ($has_variadic_param || count($method_storage->params) >= count($args) || $in_call_map) {
                    $result->too_many_arguments = false;
                } else {
                    $result->too_many_arguments_method_ids[] = $declaring_method_id ?? $method_id;
                }
            }

            // `static` in the called method: the caller's on `$this` or on an object of type `static`, the class of the
            // object when it has no subclass
            $assertion_static_class = $receiver_var_id === '$this'
                || ($lhs_type_part->is_static && $lhs_type_part->value === $context->self)
                ? 'static'
                : ($class_storage->final || $class_storage->is_enum ? $fq_class_name : null);

            // what `static` is in the types of the assertions: the type of the object, late static when the object may
            // be of a subclass
            $assertion_static_type = $static_type;

            if ($static_type instanceof TNamedObject
                && !MethodCallReturnTypeFetcher::isFinalReceiver($codebase, $static_type)
            ) {
                $static_type_storage = $codebase->classlike_storage_provider->get($static_type->value);

                if (!$static_type_storage->is_enum) {
                    $assertion_static_type = $static_type->setIsStatic(true);
                }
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
                $receiver_var_id,
                $mixin_user_class !== null
                    ? null
                    : ExpressionIdentifier::getExtendedVarId($stmt->var, null, $statements_analyzer),
                $assertion_static_class,
                $assertion_static_type,
                $assertion_static_type ?? $fq_class_name,
            );
        }

        // a name the call doesn't spell (`$object->$name()`) has no source to rename
        if ($codebase->methods_to_rename && !$stmt_name instanceof VirtualNode) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

            foreach ($codebase->methods_to_rename as $original_method_id => $new_method_name) {
                if ($declaring_method_id && (strtolower((string) $declaring_method_id)) === $original_method_id) {
                    $file_manipulations = [
                        new FileManipulation(
                            (int) $stmt_name->getAttribute('startFilePos'),
                            (int) $stmt_name->getAttribute('endFilePos') + 1,
                            $new_method_name,
                        ),
                    ];

                    FileManipulationBuffer::add(
                        $statements_analyzer->getFilePath(),
                        $file_manipulations,
                    );
                }
            }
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
        TNamedObject $lhs_type_part,
    ): ?Union {
        $method_name = strtolower($stmt_name->name);
        if (!in_array($method_name, ['__get', '__set'], true)) {
            return null;
        }

        $codebase = $statements_analyzer->getCodebase();

        $first_arg_value = $stmt->getArgs()[0]->value ?? null;

        if (!$first_arg_value instanceof PhpParser\Node\Scalar\String_) {
            return null;
        }

        $prop_name = $first_arg_value->value;
        $property_id = $fq_class_name . '::$' . $prop_name;

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        // a template of the class is what the object's type arguments say
        $localize = static fn(Union $type, bool $star_input): Union => $lhs_type_part instanceof TGenericObject
            ? AtomicPropertyFetchAnalyzer::localizePropertyType(
                $codebase,
                $type,
                $lhs_type_part,
                $class_storage,
                $class_storage,
                $star_input,
            )
            : $type;

        $codebase->propertyExists(
            $property_id,
            $method_name === '__get',
            $statements_analyzer,
            $context,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
        );

        switch ($method_name) {
            case '__set':
                // If `@psalm-seal-properties` is set, the property must be defined with
                // a `@property` annotation
                if (($class_storage->hasSealedProperties($codebase->config))
                    && !isset($class_storage->pseudo_property_set_types['$' . $prop_name])
                ) {
                    IssueBuffer::maybeAdd(
                        new UndefinedThisPropertyAssignment(
                            'Instance property ' . $property_id . ' is not defined',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                            $property_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                // If a `@property` annotation is set, the type of the value passed to the
                // magic setter must match the annotation.
                $second_arg_type = isset($stmt->getArgs()[1])
                    ? $statements_analyzer->node_data->getType($stmt->getArgs()[1]->value)
                    : null;

                if (isset($class_storage->pseudo_property_set_types['$' . $prop_name]) && $second_arg_type) {
                    $pseudo_set_type = $localize(
                        TypeExpander::expandUnion(
                            $codebase,
                            $class_storage->pseudo_property_set_types['$' . $prop_name],
                            $fq_class_name,
                            new TNamedObject($fq_class_name),
                            $class_storage->parent_class,
                        ),
                        true,
                    );

                    $union_comparison_results = new TypeComparisonResult();

                    $type_match_found = UnionTypeComparator::isContainedBy(
                        $codebase,
                        $second_arg_type,
                        $pseudo_set_type,
                        $second_arg_type->ignore_nullable_issues,
                        $second_arg_type->ignore_falsable_issues,
                        $union_comparison_results,
                    );

                    $reports_mismatch = !$type_match_found && !$union_comparison_results->type_coerced_from_mixed;

                    if (!$union_comparison_results->type_coerced && !$reports_mismatch) {
                        break;
                    }

                    $explanation = MismatchReasonPrinter::explain(
                        $codebase,
                        $second_arg_type,
                        $pseudo_set_type,
                        $second_arg_type->ignore_nullable_issues,
                        $second_arg_type->ignore_falsable_issues,
                    );
                    $location = new CodeLocation($statements_analyzer->getSource(), $stmt);

                    if ($union_comparison_results->type_coerced) {
                        $before = $prop_name . ' expects \'' . $pseudo_set_type->getId() . '\',  parent type `';
                        $message = $before . $second_arg_type . '` provided' . $explanation->lines;
                        $issue = $union_comparison_results->type_coerced_from_mixed
                            ? new MixedPropertyTypeCoercion($message, $location, $property_id)
                            : new PropertyTypeCoercion($message, $location, $property_id);

                        IssueBuffer::maybeAdd(
                            TypeMismatchReporter::explained($issue, $explanation, $before, '` provided'),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    if ($reports_mismatch) {
                        if (UnionTypeComparator::canBeContainedBy(
                            $codebase,
                            $second_arg_type,
                            $pseudo_set_type,
                            true,
                            true,
                            coerced_parts_match: true,
                        )) {
                            $before = $prop_name . ' with declared type \'' . $pseudo_set_type
                                . '\' cannot be assigned possibly different type \'';
                            $issue = new PossiblyInvalidPropertyAssignmentValue(
                                $before . $second_arg_type . '\'' . $explanation->lines,
                                $location,
                                $property_id,
                            );
                        } else {
                            $before = $prop_name . ' with declared type \'' . $pseudo_set_type
                                . '\' cannot be assigned type \'';
                            $issue = new InvalidPropertyAssignmentValue(
                                $before . $second_arg_type . '\'' . $explanation->lines,
                                $location,
                                $property_id,
                            );
                        }

                        IssueBuffer::maybeAdd(
                            TypeMismatchReporter::explained($issue, $explanation, $before, '\''),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
                break;

            case '__get':
                // If `@psalm-seal-properties` is set, the property must be defined with
                // a `@property` annotation
                if (($class_storage->hasSealedProperties($codebase->config))
                    && !isset($class_storage->pseudo_property_get_types['$' . $prop_name])
                ) {
                    IssueBuffer::maybeAdd(
                        new UndefinedThisPropertyFetch(
                            'Instance property ' . $property_id . ' is not defined',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                            $property_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                if (isset($class_storage->pseudo_property_get_types['$' . $prop_name])) {
                    return $localize($class_storage->pseudo_property_get_types['$' . $prop_name], false);
                }

                break;
        }

        return null;
    }

    /**
     * `$closure->call($newThis, ...$args)` calls the closure with `$newThis` bound: it is analysed
     * like `$closure(...$args)`, and what the closure writes to its `$this` is written to `$newThis`,
     * which costs what writing it as a receiver would.
     *
     * @param non-empty-list<PhpParser\Node\Arg> $args
     */
    private static function analyzeClosureCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        array $args,
        Context $context,
    ): Union {
        $new_this = $args[0]->value;

        ExpressionAnalyzer::analyze($statements_analyzer, $new_this, $context);

        $fake_function_call = new VirtualFuncCall(
            $stmt->var,
            array_slice($args, 1),
            $stmt->getAttributes(),
        );

        FunctionCallAnalyzer::analyze(
            $statements_analyzer,
            $fake_function_call,
            $context,
        );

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
                MethodCallPurityAnalyzer::isReceiverThis($new_this),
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

        return $statements_analyzer->node_data->getType($fake_function_call) ?? Type::getMixed();
    }
}

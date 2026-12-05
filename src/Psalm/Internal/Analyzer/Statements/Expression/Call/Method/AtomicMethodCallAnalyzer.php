<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\MixinLookup;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\MixedMethodCall;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TFalse;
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
use function array_merge;
use function array_shift;
use function array_values;
use function count;
use function reset;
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
     * @param  TNamedObject|TTemplateParam|null $static_type
     * @param  list<Atomic> $intersection_siblings the other members of the intersection the receiver is a member of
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
        $call_vars = null;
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
            $call_vars,
            $members_vars,
        );

        // the other members of an intersection receiver were analysed from the context the call starts in, and so
        // was this one: the arguments are evaluated once, and what each member says of a variable holds
        if ($call_vars !== null && $members_vars !== null) {
            $context->vars_in_scope = $context->vars_in_scope === $call_vars
                ? $members_vars
                : self::intersectMemberVars($context->vars_in_scope, $members_vars, $codebase);
        }
    }

    /**
     * What a call on an intersection leaves in the variables, given what two of its members leave in them
     *
     * @param array<string, Union> $vars
     * @param array<string, Union> $other_vars
     * @return array<string, Union>
     */
    private static function intersectMemberVars(array $vars, array $other_vars, Codebase $codebase): array
    {
        foreach ($other_vars as $var_id => $other_type) {
            if (!isset($vars[$var_id])) {
                $vars[$var_id] = $other_type;
            } elseif ($vars[$var_id] !== $other_type) {
                $vars[$var_id] = Type::intersectUnionTypes($vars[$var_id], $other_type, $codebase)
                    ?? $vars[$var_id];
            }
        }

        return $vars;
    }

    /**
     * @param  TNamedObject|TTemplateParam|null $static_type
     * @param  list<Atomic> $intersection_siblings the other members of the intersection the receiver is a member of
     * @param  array<string, Union>|null $call_vars the variables the call starts with, when the receiver is an
     *      intersection whose other members were analysed
     * @param  array<string, Union>|null $members_vars what those members leave in the variables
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
        ?array &$call_vars,
        ?array &$members_vars,
    ): void {
        if ($lhs_type_part instanceof TTemplateParam
            && !$lhs_type_part->as->isMixed()
        ) {
            // every type of a union bound has to have the method
            if (!$lhs_type_part->as->isSingleAtomic()) {
                foreach ($lhs_type_part->as->getAtomicTypes() as $bound_atomic_type) {
                    self::analyze(
                        $statements_analyzer,
                        $stmt,
                        $codebase,
                        $context,
                        $lhs_type,
                        $lhs_type_part->replaceAs(new Union([$bound_atomic_type])),
                        $static_type,
                        $is_intersection,
                        $lhs_var_id,
                        $result,
                        $inferred_template_result,
                    );
                }

                return;
            }

            $extra_types = $lhs_type_part->extra_types;

            $lhs_type_part = array_values(
                $lhs_type_part->as->getAtomicTypes(),
            )[0];

            // a template bounded by another template is bounded by that one's bound, and by what the outer one was
            // narrowed to
            if ($lhs_type_part instanceof TTemplateParam) {
                self::analyze(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $lhs_type,
                    $extra_types
                        ? $lhs_type_part->setIntersectionTypes([...$lhs_type_part->extra_types, ...$extra_types])
                        : $lhs_type_part,
                    $static_type,
                    $is_intersection,
                    $lhs_var_id,
                    $result,
                    $inferred_template_result,
                );

                return;
            }

            if ($lhs_type_part instanceof TNamedObject) {
                $lhs_type_part = $lhs_type_part
                    ->setIntersectionTypes([...$lhs_type_part->getIntersectionTypes(), ...$extra_types])
                    ->setFromDocblock(true);
            } elseif ($lhs_type_part instanceof TObject && $extra_types) {
                $lhs_type_part = array_shift($extra_types)->setFromDocblock(true);
                if ($extra_types) {
                    $lhs_type_part = $lhs_type_part->setIntersectionTypes($extra_types);
                }
            } else {
                $lhs_type_part = $lhs_type_part->setFromDocblock(true);
            }

            $result->has_mixed_method_call = true;
        }

        $source = $statements_analyzer->getSource();

        if ($lhs_type_part instanceof TCallableObject) {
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

        $result->has_mock = $result->has_mock || $is_mock;

        if ($fq_class_name === 'static') {
            $fq_class_name = (string) $context->self;
        }

        if ($is_mock ||
            $context->isPhantomClass($fq_class_name)
        ) {
            $result->return_type = Type::getMixed();

            ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            );

            return;
        }

        if ($lhs_var_id === '$this') {
            $does_class_exist = true;
        } else {
            $does_class_exist = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $statements_analyzer,
                $fq_class_name,
                new CodeLocation($source, $stmt->var),
                $context,
                $statements_analyzer->getSuppressedIssues(),
                new ClassLikeNameOptions(true, false, true, true, $lhs_type_part->from_docblock, context: $context),
                $context->check_classes,
            );
        }

        if (!$does_class_exist) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $result->check_visibility = $result->check_visibility && !$class_storage->override_method_visibility;

        $intersection_types = $lhs_type_part->getIntersectionTypes();

        if (!$stmt->name instanceof PhpParser\Node\Identifier) {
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

            ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                null,
                null,
                $context,
            );

            $unknown_method_capabilities = MethodCallPurityAnalyzer::getUnknownMethodCapabilities(
                $statements_analyzer,
                $stmt->var,
                $class_storage,
                $intersection_types,
            );

            $statements_analyzer->signalMutation(
                ByRefArgumentAnalyzer::adjustUnknownParamsCapabilities(
                    $statements_analyzer,
                    $context,
                    $unknown_method_capabilities,
                    $stmt->getArgs(),
                ),
                $context,
                'method ' . ($intersection_types ? '(' . $lhs_type_part . ')' : $class_storage->name) . '::{unknown}',
                ImpureMethodCall::class,
                $stmt,
            );

            // the name may be that of no method of the class
            $result->magic_call_classes[$fq_class_name . '::{unknown}'] = $fq_class_name;

            $result->return_type = Type::getMixed();
            return;
        }

        $method_name_lc = strtolower($stmt->name->name);

        $method_id = new MethodIdentifier($fq_class_name, $method_name_lc);

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        $naive_method_id = $method_id;

        // this tells us whether or not we can stay on the happy path
        $naive_method_exists = $codebase->methodExists(
            $method_id,
            $context->calling_method_id,
            $codebase->collect_locations
                ? new CodeLocation($source, $stmt->name)
                : null,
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
                $codebase->collect_locations ? new CodeLocation($source, $stmt->name) : null,
                $statements_analyzer->getFilePath(),
            );
        }

        $fake_method_exists = false;
        // the class whose @mixin the method is found through, as the call goes through its __call()
        $mixin_user_class = null;
        $mixin_method_id = null;
        // the mixin whose `@method` is called
        $pseudo_method_mixin = null;

        // the caller can't access the method, so PHP calls __call() of the class, which forwards to its mixins
        $hidden_by_magic_call = $naive_method_exists
            && isset($class_storage->declaring_method_ids['__call'])
            && !MethodAnalyzer::isMethodVisible($method_id, $context, $statements_analyzer->getSource());

        // what a return type provider of the class gives the call through __call(), asked once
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
                new CodeLocation($source, $stmt->name),
            )
            : null;

        if (!$naive_method_exists || $hidden_by_magic_call) {
            // if the method doesn't exist we check for any method existence providers
            if (!$naive_method_exists && $codebase->methods->existence_provider->has($fq_class_name)) {
                $method_exists = $codebase->methods->existence_provider->doesMethodExist(
                    $fq_class_name,
                    $method_id->method_name,
                    $source,
                    null,
                );

                if ($method_exists) {
                    $fake_method_exists = true;
                }
            }

            // a `@method` of the class, of its parent classes or of its interfaces, a method an existence provider
            // adds to the class, or a return type a provider of the class gives the call through __call(), wins over
            // its mixins
            if (!$fake_method_exists
                && MissingMethodCallHandler::findPseudoMethodAndClassStorages(
                    $codebase,
                    $class_storage,
                    $method_name_lc,
                ) === null
                && $provided_return_type === null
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
                        $mixin_user_class = $fq_class_name;
                        $return_type_provider_asked = false;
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

        // intersection types are also fun, they also complicate matters
        if ($intersection_types) {
            // what a constructor's callees initialize is collected from any member, as the callee is analysed once
            $separate_members = !$context->collect_initializations;
            $start_vars = $context->vars_in_scope;

            [$all_intersection_return_type, $all_intersection_existent_method_ids]
                = self::getIntersectionReturnType(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $lhs_type,
                    $lhs_type_part,
                    $lhs_var_id,
                    $result,
                    $intersection_types,
                    $intersection_siblings,
                    $separate_members,
                );

            if ($separate_members) {
                $call_vars = $start_vars;
                $members_vars = $context->vars_in_scope;
                $context->vars_in_scope = $start_vars;
            }
        }

        if (($fake_method_exists
                && $codebase->methodExists(new MethodIdentifier($fq_class_name, '__call')))
            || !$naive_method_exists
            || !MethodAnalyzer::isMethodVisible(
                $method_id,
                $context,
                $statements_analyzer->getSource(),
            )
        ) {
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
                    $codebase->collect_locations
                        ? new CodeLocation($source, $stmt->name)
                        : null,
                    !$context->collect_initializations
                        ? $statements_analyzer
                        : null,
                    $statements_analyzer->getFilePath(),
                    true,
                    $context->insideUse(),
                )
            ) {
                $new_call_context = MissingMethodCallHandler::handleMagicMethod(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $method_id,
                    $class_storage,
                    $context,
                    $codebase->config,
                    $all_intersection_return_type,
                    $result,
                    $lhs_type_part,
                    $lhs_var_id,
                    $pseudo_method_mixin,
                    $provided_return_type,
                    $return_type_provider_asked,
                );

                if ($new_call_context) {
                    if ($method_id === $new_call_context->method_id) {
                        return;
                    }

                    $method_id = $new_call_context->method_id;
                    $args = $new_call_context->args;
                } else {
                    return;
                }
            }
        }

        $intersection_method_id = $intersection_types
            ? '(' . $lhs_type_part->getId() . ')'  . '::' . $stmt->name->name
            : null;
        $cased_method_id = $fq_class_name . '::' . $stmt->name->name;

        // in the body of an inherited method analyzed for a class inheriting it, `$this` is an object of that class
        if ($lhs_var_id === '$this'
            && $context->self
            && $fq_class_name !== $context->self
            && DataFlowNode::$body_suffix === null
            && $codebase->methodExists(
                new MethodIdentifier($context->self, $method_name_lc),
            )
        ) {
            $method_id = new MethodIdentifier($context->self, $method_name_lc);
            $cased_method_id = $context->self . '::' . $stmt->name->name;
            $fq_class_name = $context->self;
        }

        $source_method_id = $source instanceof FunctionLikeAnalyzer
            ? $source->getId()
            : null;

        $corrected_method_exists = ($naive_method_exists && $method_id === $naive_method_id)
            || ($method_id !== $naive_method_id
                && $codebase->methodExists(
                    $method_id,
                    $context->calling_method_id,
                    $codebase->collect_locations && $method_id !== $source_method_id
                        ? new CodeLocation($source, $stmt->name)
                        : null,
                ));

        if (!$corrected_method_exists
            || ($codebase->config->use_phpdoc_method_without_magic_or_parent
                && isset($class_storage->pseudo_methods[$method_name_lc]))
        ) {
            MissingMethodCallHandler::handleMissingOrMagicMethod(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $codebase->interfaceExists($fq_class_name, null, $context),
                $context,
                $codebase->config,
                $all_intersection_return_type,
                $all_intersection_existent_method_ids,
                $intersection_method_id,
                $cased_method_id,
                $result,
                $lhs_type_part,
            );

            return;
        }

        $name_location = new CodeLocation($source, $stmt->name);

        MethodAnalyzer::checkMethodAvailability(
            $codebase,
            $method_id,
            $name_location,
            $statements_analyzer->getSuppressedIssues(),
            false,
            $context,
        );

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
        );

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        $in_call_map = InternalCallMapHandler::inCallMap((string) ($declaring_method_id ?? $method_id));

        if (!$in_call_map) {
            if ($result->check_visibility) {
                MethodVisibilityAnalyzer::analyze(
                    $method_id,
                    $context,
                    $statements_analyzer->getSource(),
                    $name_location,
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        self::updateResultReturnType(
            $result,
            $return_type_candidate,
            $all_intersection_return_type,
            $codebase,
        );
    }

    /**
     * @param  TNamedObject|TTemplateParam $lhs_type_part
     * @param   array<string, Atomic> $intersection_types
     * @param   list<Atomic> $intersection_siblings
     * @return  array{?Union, array<string, bool>}
     */
    private static function getIntersectionReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        Union $lhs_type,
        Atomic $lhs_type_part,
        ?string $lhs_var_id,
        AtomicMethodCallAnalysisResult $result,
        array $intersection_types,
        array $intersection_siblings,
        bool $separate_members,
    ): array {
        $all_intersection_return_type = null;
        $all_intersection_existent_method_ids = [];
        $start_vars = $context->vars_in_scope;
        $members_vars = null;

        foreach ($intersection_types as $key => $intersection_type) {
            $siblings = $intersection_types;
            unset($siblings[$key]);

            if ($separate_members) {
                $context->vars_in_scope = $start_vars;
            }

            $intersection_result = clone $result;

            /** @var ?Union $intersection_result->return_type */
            $intersection_result->return_type = null;
            $intersection_result->existent_method_ids = [];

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
                    $lhs_type_part->setIntersectionTypes([]),
                    ...array_values($siblings),
                    ...$intersection_siblings,
                ],
            );

            if ($separate_members && $context->vars_in_scope !== $start_vars) {
                $members_vars = $members_vars === null
                    ? $context->vars_in_scope
                    : self::intersectMemberVars($members_vars, $context->vars_in_scope, $codebase);
            }

            $result->returns_by_ref = $intersection_result->returns_by_ref;
            $result->has_mock = $intersection_result->has_mock;
            $result->has_valid_method_call_type = $intersection_result->has_valid_method_call_type;
            $result->has_mixed_method_call = $intersection_result->has_mixed_method_call;
            $result->invalid_method_call_types = $intersection_result->invalid_method_call_types;
            $result->check_visibility = $intersection_result->check_visibility;
            $result->too_many_arguments = $intersection_result->too_many_arguments;
            $result->magic_call_classes += $intersection_result->magic_call_classes;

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

        if ($members_vars !== null) {
            $context->vars_in_scope = $members_vars;
        }

        return [$all_intersection_return_type, $all_intersection_existent_method_ids];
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
                return;

            case TTemplateParam::class:
            case TEmptyMixed::class:
            case TNever::class:
            case TMixed::class:
            case TNonEmptyMixed::class:
            case TObject::class:
            case TObjectWithProperties::class:
                $statements_analyzer->countMixed($context, true);

                $result->has_mixed_method_call = true;

                if ($lhs_type_part instanceof TObjectWithProperties
                    && $stmt->name instanceof PhpParser\Node\Identifier
                    && isset($lhs_type_part->methods[strtolower($stmt->name->name)])
                ) {
                    $method_id = $lhs_type_part->methods[strtolower($stmt->name->name)];
                    $result->existent_method_ids[$method_id] = true;
                } elseif (!$is_intersection) {
                    if ($stmt->name instanceof PhpParser\Node\Identifier) {
                        $codebase->analyzer->addMixedMemberName(
                            strtolower($stmt->name->name),
                            $context->calling_method_id ?: $statements_analyzer->getFileName(),
                        );
                    }

                    if ($context->check_methods) {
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
                            $message = 'Cannot determine ' . $what . ' ' . $lhs_var_id . $known_type;

                            if ($stmt->name instanceof PhpParser\Node\Identifier) {
                                $message .= ' when calling method ' . $stmt->name->name;
                            }
                        }

                        $origin_locations = [];

                        if ($statements_analyzer->variable_use_graph) {
                            foreach ($lhs_type->parent_nodes as $parent_node) {
                                $origin_locations = [
                                    ...$origin_locations,
                                    ...$statements_analyzer->variable_use_graph->getOriginLocations($parent_node),
                                ];
                            }
                        }

                        $origin_location = count($origin_locations) === 1 ? reset($origin_locations) : null;

                        $name_code_location = new CodeLocation($statements_analyzer, $stmt->name);

                        if ($origin_location && $origin_location->getHash() === $name_code_location->getHash()) {
                            $origin_location = null;
                        }

                        IssueBuffer::maybeAdd(
                            new MixedMethodCall(
                                $message,
                                $name_code_location,
                                $origin_location,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }

                if ($stmt->isFirstClassCallable()) {
                    $result->return_type = Type::getClosure();
                } else {
                    if (ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->getArgs(),
                        null,
                        null,
                        $context,
                    ) === false) {
                        return;
                    }

                    // a method of a value that can't exist is never called (a loop's first pass narrowing null away),
                    // and one of a value a loop may not have set yet (isset() in its first pass) returns such a value
                    $result->return_type = $lhs_type_part instanceof TNever
                        ? Type::getNever()
                        : Type::getMixed($lhs_type_part instanceof TMixed && $lhs_type_part->from_loop_isset);
                }
                return;

            default:
                $result->invalid_method_call_types[] = (string)$lhs_type_part;
                return;
        }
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
        $mixin_method_exists = false;
        $is_interface = $class_storage->is_interface;
        $has_magic_call = isset($class_storage->declaring_method_ids['__call']);

        $mixin = MixinLookup::findMember(
            $codebase,
            $class_storage,
            $lhs_type_part,
            static function (ClassLikeStorage $mixin_storage) use (
                $statements_analyzer,
                $stmt,
                $codebase,
                $context,
                $method_name_lc,
                $is_interface,
                $has_magic_call,
                &$mixin_method_exists,
            ): bool {
                $mixin_method_exists = $codebase->methodExists(
                    new MethodIdentifier($mixin_storage->name, $method_name_lc),
                    $context->calling_method_id,
                    $codebase->collect_locations
                        ? new CodeLocation($statements_analyzer->getSource(), $stmt->name)
                        : null,
                    !$context->collect_initializations
                        ? $statements_analyzer
                        : null,
                    $statements_analyzer->getFilePath(),
                    false,
                    $context->insideUse(),
                );

                // an interface has no __call(): a `@method` of its mixin goes through the mixin's
                return $mixin_method_exists
                    || (isset($mixin_storage->pseudo_methods[$method_name_lc])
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
        ?TemplateResult $inferred_template_result = null,
    ): void {
        $method_id = 'object::__invoke';
        $result->existent_method_ids[$method_id] = true;
        $result->has_valid_method_call_type = true;

        if ($lhs_type_part_callable !== null && !$stmt->isFirstClassCallable()) {
            $result->return_type = $lhs_type_part_callable->return_type ?? Type::getMixed();
            $callableArgumentCount = count($lhs_type_part_callable->params ?? []);
            $providedArgumentsCount = count($stmt->getArgs());

            if ($callableArgumentCount > $providedArgumentsCount) {
                $result->too_few_arguments = true;
                $result->too_few_arguments_method_ids[] = new MethodIdentifier('callable-object', '__invoke');
            } elseif ($providedArgumentsCount > $callableArgumentCount) {
                $result->too_many_arguments = true;
                $result->too_many_arguments_method_ids[] = new MethodIdentifier('callable-object', '__invoke');
            }

            $template_result = $inferred_template_result ?? new TemplateResult([], []);

            ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $stmt->getArgs(),
                $lhs_type_part_callable->params,
                $method_id,
                $context,
                $template_result,
            );

            ArgumentsAnalyzer::checkArgumentsMatch(
                $statements_analyzer,
                $stmt->getArgs(),
                $method_id,
                $lhs_type_part_callable->params ?? [],
                null,
                null,
                $template_result,
                new CodeLocation($statements_analyzer->getSource(), $stmt),
                $context,
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\StaticMethod;

use PhpParser;
use PhpParser\Node\Expr\StaticCall;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallProhibitionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NoDiscardAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\OverloadSelector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ParamPropertyMutationResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\StaticCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ObjectHandOffAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\IndexedAccessOffsetExpander;
use Psalm\Issue\AbstractMethodCall;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\UnusedMethodCall;
use Psalm\IssueBuffer;
use Psalm\Node\VirtualNode;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_diff_key;
use function count;
use function explode;
use function in_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ExistingAtomicStaticCallAnalyzer
{
    /**
     * @param  list<PhpParser\Node\Arg> $args
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        array $args,
        Context $context,
        Atomic $lhs_type_part,
        MethodIdentifier $method_id,
        string $cased_method_id,
        ClassLikeStorage $class_storage,
        bool &$moved_call,
        ?TemplateResult $inferred_template_result = null,
    ): void {
        $fq_class_name = $method_id->fq_class_name;

        $codebase = $statements_analyzer->getCodebase();

        MethodCallProhibitionAnalyzer::analyze(
            $statements_analyzer,
            $context,
            $method_id,
            $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName(),
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $statements_analyzer->getSuppressedIssues(),
        );

        MethodCallProhibitionAnalyzer::checkDeprecatedStaticCall(
            $statements_analyzer,
            $method_id,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
        );

        $found_generic_params = self::collectClassTemplateParams(
            $codebase,
            $stmt,
            $context,
            $lhs_type_part,
            $method_id,
            $class_storage,
            $class_storage,
        );

        // a static call naming a generic class, inside it too, binds no template of the class: the arguments do, as
        // those of its constructor, and what the class gives is used only for the templates they leave unbound
        $class_template_fallbacks = [];
        $class_template_types = [];
        $class_lower_bounds = $found_generic_params ?: [];

        if ($class_lower_bounds
            && self::namesTheClass($stmt)
            && $lhs_type_part::class === TNamedObject::class
            && !$stmt->isFirstClassCallable()
        ) {
            foreach ($class_storage->template_types ?? [] as $template_name => $type_map) {
                if (isset($type_map[$class_storage->name], $class_lower_bounds[$template_name][$class_storage->name])) {
                    $class_template_fallbacks[$template_name]
                        = $class_lower_bounds[$template_name][$class_storage->name];
                    unset($class_lower_bounds[$template_name][$class_storage->name]);
                    $class_template_types[$template_name][$class_storage->name] = $type_map[$class_storage->name];
                }
            }
        }

        $template_result = new TemplateResult($class_template_types, $class_lower_bounds);
        $template_result->receiver_bindings = $found_generic_params ?? [];

        if ($class_template_types) {
            $template_result->constructed_class = $class_storage->name;
        }

        if ($inferred_template_result) {
            $template_result->lower_bounds += array_diff_key(
                $inferred_template_result->lower_bounds,
                $class_template_fallbacks,
            );
        }

        // the closures among the arguments take the templates of the method the earlier arguments bind, as for an
        // instance call (see ExistingAtomicMethodCallAnalyzer)
        $method_template_types = self::getMethodStorage(
            $codebase,
            $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
        )?->template_types;

        if ($method_template_types !== null && $method_template_types !== []) {
            $method_template_types = $template_result->bindReceiverTemplatesInBounds($method_template_types, $codebase);

            // a template of the method may have the name of one of the class
            foreach ($method_template_types as $template_name => $type_map) {
                $template_result->template_types[$template_name]
                    = ($template_result->template_types[$template_name] ?? []) + $type_map;
            }
        }

        // a static call naming a class does not forward the late static binding: `static` is that class
        $static_is_called_class = $stmt->class instanceof PhpParser\Node\Name
            && !in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
            && self::getMethodStorage($codebase, $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id)
                ?->is_static;

        // the arguments, the hints of closure params and the conditionals of the return type are read with `static` of
        // the call only when it is that class: forwarding calls and template classes keep `static` as declared
        if ($static_is_called_class) {
            $template_result->static_class_type = $method_id->fq_class_name;
            $template_result->static_class_is_final = true;
        }

        $method_storage = $codebase->methods->getUserMethodStorage($method_id);

        $overload = null;

        if ($method_storage && $method_storage->overloads !== [] && !$stmt->isFirstClassCallable()) {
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
                    : $codebase->classlike_storage_provider->get($method_id->fq_class_name)->final,
            );
        }

        $args_checked = CallAnalyzer::checkMethodArgs(
            $method_id,
            $args,
            $template_result,
            $context,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $statements_analyzer,
            $static_is_called_class,
            $overload,
        ) !== false;

        // the arguments are evaluated before the body runs: `parent::__construct($this->name)` reads the property
        // before the constructor of the parent sets it
        if ($context->collect_initializations
            && $context->self !== null
            && $stmt_name->name === '__construct'
            && $codebase->classExtends($context->self, $fq_class_name)
            && isset($class_storage->declaring_method_ids['__construct'])
        ) {
            StaticCallAnalyzer::markInitializedByAncestorConstructor(
                $codebase,
                $context,
                $codebase->classlike_storage_provider->get(
                    $class_storage->declaring_method_ids['__construct']->fq_class_name,
                ),
            );
        }

        if ($class_storage->user_defined
            && $context->self
            && $context->collect_initializations
        ) {
            $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

            // a method no class defines (declared by an interface or an abstract class) has no body to collect from
            $appearing_method_class_name = $appearing_method_id?->fq_class_name;

            if ($appearing_method_id !== null
                && $codebase->classExtends($context->self, $appearing_method_class_name)
            ) {
                $old_context_include_location = $context->include_location;
                $old_self = $context->self;
                $context->include_location = new CodeLocation($statements_analyzer->getSource(), $stmt);
                $context->self = $appearing_method_class_name;

                $local_this_type = $context->vars_in_scope['$this'] ?? null;
                $local_vars_in_scope = [];
                $local_vars_possibly_in_scope = [];

                foreach ($context->vars_in_scope as $var => $_) {
                    if (!str_starts_with($var, '$this->') && $var !== '$this') {
                        $local_vars_in_scope[$var] = $context->vars_in_scope[$var];
                    }
                }

                foreach ($context->vars_possibly_in_scope as $var => $_) {
                    if (!str_starts_with($var, '$this->') && $var !== '$this') {
                        $local_vars_possibly_in_scope[$var] = $context->vars_possibly_in_scope[$var];
                    }
                }

                if (!isset($context->initialized_methods[(string) $appearing_method_id])) {
                    $context->initialized_methods[(string) $appearing_method_id] = true;

                    $file_analyzer = $statements_analyzer->getFileAnalyzer();
                    $file_analyzer->getMethodMutations($appearing_method_id, $context);

                    foreach ($local_vars_in_scope as $var => $type) {
                        $context->vars_in_scope[$var] = $type;
                    }

                    // what the constructor of the ancestor learns about `$this` holds only inside it
                    if ($local_this_type !== null) {
                        $context->vars_in_scope['$this'] = $local_this_type;
                    }

                    foreach ($local_vars_possibly_in_scope as $var => $type) {
                        $context->vars_possibly_in_scope[$var] = $type;
                    }
                }

                $context->include_location = $old_context_include_location;
                $context->self = $old_self;
            }
        }

        foreach ($class_template_fallbacks as $template_name => $fallback) {
            $template_result->lower_bounds[$template_name][$class_storage->name] ??= [new TemplateBound($fallback)];
        }

        if (!$args_checked) {
            return;
        }

        // what is read from a `*` receiver is as unknown as the receiver (`$any::make()` of a `Box<*>`)
        ClassTemplateParamCollector::markStarBindings(
            $template_result,
            $codebase,
            $class_storage,
            $lhs_type_part,
            $found_generic_params,
        );

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
        $declaring_method_storage = self::getMethodStorage($codebase, $declaring_method_id);
        $static_property_mutations = $declaring_method_storage === null
            ? []
            : ParamPropertyMutationResolver::getStaticPropertyMutations(
                $statements_analyzer,
                $declaring_method_storage,
            );

        if ($declaring_method_storage !== null) {
            CallAnalyzer::forgetArgumentPropertiesWrittenByCallee(
                $statements_analyzer,
                $context,
                $declaring_method_storage,
                $args,
            );

            // `parent::method()` and `Ancestor::method()` run an instance method on `$this`, which may unset one
            // of its properties, unless its body is known to write none
            if (!$declaring_method_storage->is_static
                && isset($context->vars_in_scope['$this'])
                && Capabilities::mayWriteProperties($declaring_method_storage->capabilities)
                && !($declaring_method_storage->writes_only_this_properties
                    && ($declaring_method_storage->this_property_mutations ?? []) === [])
            ) {
                $context->forgetFoundProperty('$this->{}');
            }
        }

        if ($static_property_mutations !== []
            && !$context->collect_initializations
        ) {
            $appearing_class = $codebase->methods->getAppearingMethodId($method_id)->fq_class_name
                ?? $declaring_method_id->fq_class_name;

            // parent::, self:: and static:: forward the late static binding of the caller
            $forwards_static = $stmt->class instanceof PhpParser\Node\Name
                && in_array(strtolower($stmt->class->toString()), ['parent', 'self', 'static'], true);

            $context->resetMutatedStaticProperties(
                $static_property_mutations,
                $forwards_static && $context->self !== null ? $context->self : $method_id->fq_class_name,
                $appearing_class,
                $codebase,
            );
        }

        $fq_class_name = $stmt->class instanceof PhpParser\Node\Name && $stmt->class->getParts() === ['parent']
            ? (string) $statements_analyzer->getFQCLN()
            : $fq_class_name;

        $return_type_candidate = null;

        if ($codebase->methods->return_type_provider->has($fq_class_name)) {
            $return_type_candidate = $codebase->methods->return_type_provider->getReturnType(
                $statements_analyzer,
                $fq_class_name,
                $stmt_name->name,
                $stmt,
                $context,
                new CodeLocation($statements_analyzer->getSource(), $stmt_name),
            );
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if (!$return_type_candidate
            && $declaring_method_id
            && (string) $declaring_method_id !== (string) $method_id
        ) {
            $declaring_fq_class_name = $declaring_method_id->fq_class_name;
            $declaring_method_name = $declaring_method_id->method_name;

            if ($codebase->methods->return_type_provider->has($declaring_fq_class_name)) {
                $return_type_candidate = $codebase->methods->return_type_provider->getReturnType(
                    $statements_analyzer,
                    $declaring_fq_class_name,
                    $declaring_method_name,
                    $stmt,
                    $context,
                    new CodeLocation($statements_analyzer->getSource(), $stmt_name),
                    null,
                    $fq_class_name,
                    $stmt_name->name,
                );
            }
        }

        if (!$return_type_candidate) {
            $self_fq_class_name = $fq_class_name;

            $return_type_candidate = self::getMethodReturnType(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $args,
                $template_result,
                $self_fq_class_name,
                $lhs_type_part,
                $context,
                $fq_class_name,
                $class_storage,
                $overload,
            );
        }

        if ($method_storage) {
            if ($method_storage->abstract
                && $stmt->class instanceof PhpParser\Node\Name
                && (!$context->self
                    || !UnionTypeComparator::isContainedBy(
                        $codebase,
                        $context->vars_in_scope['$this']
                            ?? new Union([
                                new TNamedObject($context->self),
                            ]),
                        new Union([
                            new TNamedObject($method_id->fq_class_name),
                        ]),
                    ))
            ) {
                IssueBuffer::maybeAdd(
                    new AbstractMethodCall(
                        'Cannot call an abstract static method ' . $method_id . ' directly',
                        new CodeLocation($statements_analyzer->getSource(), $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $call_args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

            MethodCallPurityAnalyzer::markStaticCallReturningThis(
                $statements_analyzer,
                $stmt,
                $method_id,
                $method_storage,
                $template_result,
            );

            // what the purity templates of the method are bound to here
            $template_capabilities = CallPurityResolver::getCallCapabilities(
                $statements_analyzer,
                $codebase,
                $method_storage,
                Capabilities::NONE,
                $template_result,
                $found_generic_params ?? [],
                args: $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
            );
            $own_capabilities = CallPurityResolver::getOwnCapabilities($codebase, $method_storage, $template_result);
            $resolved_capabilities = $template_capabilities | $own_capabilities;

            $call_capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
                $statements_analyzer,
                $context,
                $resolved_capabilities,
                $method_storage->params,
                $call_args,
            );

            $stmt->setAttribute(
                NewAnalyzer::CALLEE_CAPABILITIES_ATTRIBUTE,
                (NewAnalyzer::getCalleeCapabilities($stmt) ?? Capabilities::NONE)
                    | $call_capabilities,
            );

            $overridable = $codebase->config->restricted_capabilities !== Capabilities::NONE
                && $stmt->class instanceof PhpParser\Node\Name
                && $stmt->class->toLowerString() === 'static'
                && $context->self !== null
                && !$method_storage->final
                && $method_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE;

            $statements_analyzer->signalMutation(
                $call_capabilities,
                $context,
                'method ' . $cased_method_id,
                ImpureMethodCall::class,
                $stmt,
                $own_capabilities,
                false,
                $method_storage,
                // `static::` runs the method of the class of the object, which may override it
                overridable_callee: $overridable ? $method_storage : null,
                receiver_class: $overridable ? strtolower($context->self) : null,
            );

            ObjectHandOffAnalyzer::analyzeCall(
                $statements_analyzer,
                $context,
                $method_storage,
                $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
            );

            $is_fiber_suspend = ObjectHandOffAnalyzer::isFiberSuspend($method_storage);

            if ($is_fiber_suspend && !$stmt->isFirstClassCallable()) {
                ObjectHandOffAnalyzer::forgetWhatMayChangeWhileSuspended($statements_analyzer, $context);
            }

            // the callee's level does not include what its purity templates are bound to here
            if ($template_capabilities !== Capabilities::NONE) {
                $statements_analyzer->signalMutationOnlyInferred($template_capabilities);
            }

            // what this call reads, not what it writes through its by-reference arguments
            if (($resolved_capabilities & Capabilities::READ_GLOBALS) !== 0) {
                $stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
            }

            GlobalStateAnalyzer::checkArguments(
                $statements_analyzer,
                $context,
                $call_args,
                $call_capabilities,
                ImpureMethodCall::class,
                'method ' . $cased_method_id,
                $method_storage,
            );

            $declared_return_type = $method_storage->return_type;
            $signature_return_type = $method_storage->signature_return_type;

            if ($codebase->find_unused_variables
                && !$stmt->isFirstClassCallable()
                && !$context->inside_conditional
                && !$context->inside_general_use
                && !$context->inside_throw
                && !$context->inside_assignment
                && !$context->inside_call
                && !$context->inside_return
                && !$context->inside_unset
                && $method_storage->is_static
                && $method_storage->isMutationFree()
                && ($declared_return_type === null
                    || !($declared_return_type->isVoid() || $declared_return_type->isNever()))
                && ($signature_return_type === null
                    || !($signature_return_type->isVoid() || $signature_return_type->isNever()))
                && Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $call_capabilities)
                && !$method_storage->throws
                && !(new AssertionsFromInheritanceResolver($codebase))->hasAny($method_storage, $class_storage)
                && !MethodCallPurityAnalyzer::isCalledForItsTemplatesEffects($method_storage)
                && !$is_fiber_suspend
            ) {
                IssueBuffer::maybeAdd(
                    new UnusedMethodCall(
                        'The call to ' . $cased_method_id . ' is not used',
                        new CodeLocation($statements_analyzer, $stmt_name),
                        (string) $method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if (NoDiscardAnalyzer::isDiscardReported(
                $context,
                $method_storage,
                $stmt->isFirstClassCallable(),
                $class_storage,
            )) {
                IssueBuffer::maybeAdd(
                    new UnusedMethodCall(
                        'The call to ' . $cased_method_id . ' is not used',
                        new CodeLocation($statements_analyzer, $stmt_name),
                        (string) $method_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // `static` in the called method: the class named by the call, or the caller's when the call forwards it
            $assertion_static_class = $static_is_called_class
                ? $fq_class_name
                : ($stmt->class instanceof PhpParser\Node\Name
                    && in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
                    ? 'static'
                    : null);

            // what `static` is in the types of the assertions: late static when it may be a subclass of the class
            if ($lhs_type_part instanceof TTemplateParam) {
                $assertion_static_type = $lhs_type_part;
            } elseif ($lhs_type_part instanceof TTemplateParamClass) {
                $assertion_static_type = self::getTemplateParamOfClass($lhs_type_part);
            } elseif ($assertion_static_class === 'static' && $context->self !== null) {
                $self_storage = $codebase->classlike_storage_provider->get($context->self);
                $assertion_static_type = ClassAnalyzer::getThisObjectType($self_storage, $context->self)
                    ->setIsStatic(!$self_storage->final);
            } else {
                $assertion_static_type = new TNamedObject(
                    $fq_class_name,
                    !$static_is_called_class && !$class_storage->final,
                );
            }

            // an instance method of the caller's class or of an ancestor, called statically from an instance method,
            // is called on `$this`
            $assertion_this_var_id = !$method_storage->is_static
                && isset($context->vars_in_scope['$this'])
                && $context->self !== null
                && (strtolower($context->self) === strtolower($fq_class_name)
                    || $codebase->classExtendsOrImplements($context->self, $fq_class_name))
                ? '$this'
                : null;

            CallAnalyzer::applyMethodAssertions(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $stmt->getArgs(),
                $method_id,
                $method_storage,
                $class_storage,
                $template_result,
                $context,
                $fq_class_name,
                $assertion_this_var_id,
                $assertion_this_var_id,
                $assertion_static_class,
                $assertion_static_type,
                $assertion_static_type,
            );
        } elseif (!$stmt->isFirstClassCallable()) {
            // a builtin method known from reflection only: it may do what its reflected storage says,
            // which is anything but for the few known to be pure, as for instance calls
            $native_method_id = $codebase->methods->getDeclaringMethodId($method_id);

            $native_capabilities = $native_method_id !== null
                && $codebase->methods->hasStorage($native_method_id)
                ? $codebase->methods->getStorage($native_method_id)->capabilities
                : Capabilities::ALL;

            $stmt->setAttribute(
                NewAnalyzer::CALLEE_CAPABILITIES_ATTRIBUTE,
                (NewAnalyzer::getCalleeCapabilities($stmt) ?? Capabilities::NONE)
                    | $native_capabilities,
            );

            $statements_analyzer->signalMutation(
                $native_capabilities,
                $context,
                'method ' . $cased_method_id,
                ImpureMethodCall::class,
                $stmt,
            );

            if (($native_capabilities & Capabilities::READ_GLOBALS) !== 0) {
                $stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
            }
        }

        // a name the call doesn't spell (`A::$name()`) has no source to rewrite
        if ($codebase->alter_code && !$stmt_name instanceof VirtualNode) {
            foreach ($codebase->call_transforms as $original_pattern => $transformation) {
                if ($declaring_method_id
                    && strtolower((string) $declaring_method_id) . '\((.*\))' === $original_pattern
                ) {
                    if (strpos($transformation, '($1)') === strlen($transformation) - 4
                        && $stmt->class instanceof PhpParser\Node\Name
                    ) {
                        $new_method_id = substr($transformation, 0, -4);
                        $old_declaring_fq_class_name = $declaring_method_id->fq_class_name;
                        [$new_fq_class_name, $new_method_name] = explode('::', $new_method_id);

                        if ($codebase->classlikes->handleClassLikeReferenceInMigration(
                            $codebase,
                            $statements_analyzer,
                            $stmt->class,
                            $new_fq_class_name,
                            $context,
                            strtolower($old_declaring_fq_class_name) !== strtolower($new_fq_class_name),
                            $stmt->class->toString() === 'self',
                        )) {
                            $moved_call = true;
                        }

                        $file_manipulations = [];

                        $file_manipulations[] = new FileManipulation(
                            (int) $stmt_name->getAttribute('startFilePos'),
                            (int) $stmt_name->getAttribute('endFilePos') + 1,
                            $new_method_name,
                        );

                        FileManipulationBuffer::add(
                            $statements_analyzer->getFilePath(),
                            $file_manipulations,
                        );
                    }
                }
            }
        }

        if ($return_type_candidate) {
            $return_type_candidate = TypeVariableTracker::resolveTypeVariables($return_type_candidate, $codebase);
        }

        $return_type_candidate = CallAnalyzer::dispatchAfterMethodCallAnalysis(
            $statements_analyzer,
            $stmt,
            $method_id,
            $context,
            $return_type_candidate,
        );

        $return_type_candidate ??= Type::getMixed();

        $method_storage ??= self::getMethodStorage($codebase, $declaring_method_id);

        // the storage of a builtin method holds the flows of its declaration (see InternalCallMapHandler)
        StaticCallAnalyzer::taintReturnType(
            $statements_analyzer,
            $stmt,
            $method_id,
            $cased_method_id,
            $return_type_candidate,
            $method_storage,
            $template_result,
            $context,
        );

        if ($method_storage && !$stmt->isFirstClassCallable()) {
            GlobalAnalyzer::readGlobalsWrittenBy($statements_analyzer, $context, $method_storage);
        }

        if (($method_storage?->has_yield || $method_storage?->returns_fresh) && !$stmt->isFirstClassCallable()) {
            // a generator method always returns a new generator, and `@psalm-return-fresh` a new object: nothing
            // else holds it
            $return_type_candidate = $return_type_candidate->setProperties(['reference_free' => true]);
        }

        $stmt_type = Type::combineUnionTypes(
            $statements_analyzer->node_data->getType($stmt),
            $return_type_candidate,
        );
        if ($method_storage?->returns_by_ref) {
            $stmt_type = $stmt_type->setByRef(true);
        }
        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $method_id . '()',
            );

            if ($stmt_type = $statements_analyzer->node_data->getType($stmt)) {
                $codebase->analyzer->addNodeType(
                    $statements_analyzer->getFilePath(),
                    $stmt->name,
                    $stmt_type->getId(),
                    $stmt,
                );
            }
        }
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function getMethodReturnType(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        StaticCall $stmt,
        MethodIdentifier $method_id,
        array $args,
        TemplateResult $template_result,
        ?string &$self_fq_class_name,
        Atomic $lhs_type_part,
        Context $context,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        ?FunctionLikeStorage $overload = null,
    ): ?Union {
        $return_type_candidate = $codebase->methods->getMethodReturnType(
            $codebase,
            $method_id,
            $self_fq_class_name,
            $statements_analyzer,
            $args,
        );

        $return_type_candidate = $overload->return_type ?? $return_type_candidate;

        if ($return_type_candidate) {
            [$static_type, $final] = self::getStaticClassType(
                $codebase,
                $stmt,
                $lhs_type_part,
                $context,
                $fq_class_name,
                $class_storage,
                $return_type_candidate,
            );

            // the constants in the offsets of `T[...]` are read in the class the call is for, and `parent::` in the
            // parent of the class the signature is in
            if ($template_result->lower_bounds) {
                (new IndexedAccessOffsetExpander(
                    $codebase,
                    $self_fq_class_name,
                    $static_type,
                    $self_fq_class_name !== null
                        ? $codebase->classlike_storage_provider->get($self_fq_class_name)->parent_class
                        : $class_storage->parent_class,
                    $final,
                ))->traverse($return_type_candidate);
            }

            $return_type_candidate = MethodCallReturnTypeFetcher::getCallReturnType(
                $statements_analyzer,
                $stmt,
                $return_type_candidate,
                $template_result,
                $method_id,
                $overload,
                $class_storage,
            );

            $return_type_candidate = TypeExpander::expandUnion(
                $codebase,
                $return_type_candidate,
                $self_fq_class_name,
                $static_type,
                $class_storage->parent_class,
                true,
                false,
                $final,
            );

            MethodCallReturnTypeFetcher::checkExternallyDefinedReturnType(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $return_type_candidate,
            );
        }

        return $return_type_candidate;
    }

    /**
     * The template a `class-string<T>` names
     *
     * @psalm-pure
     */
    private static function getTemplateParamOfClass(TTemplateParamClass $class_string): TTemplateParam
    {
        return new TTemplateParam(
            $class_string->param_name,
            $class_string->as_type ? new Union([$class_string->as_type]) : Type::getObject(),
            $class_string->defining_class,
        );
    }

    /**
     * What `static` stands for in the signature of the method $stmt calls on $fq_class_name, and whether it is that
     * class exactly
     *
     * @return array{string|TNamedObject|TTemplateParam|null, bool}
     */
    public static function getStaticClassType(
        Codebase $codebase,
        StaticCall $stmt,
        Atomic $lhs_type_part,
        Context $context,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        Type\TypeNode $signature_type,
    ): array {
        $context_final = false;

        if ($lhs_type_part instanceof TTemplateParam) {
            $static_type = $lhs_type_part;
        } elseif ($lhs_type_part instanceof TTemplateParamClass) {
            $static_type = self::getTemplateParamOfClass($lhs_type_part);
        } elseif ($stmt->class instanceof PhpParser\Node\Name
            && count($stmt->class->getParts()) === 1
            && in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
            && $lhs_type_part instanceof TNamedObject
            && $context->self
        ) {
            $self_storage = $codebase->classlike_storage_provider->get($context->self);
            $static_type = ClassAnalyzer::getThisObjectType($self_storage, $context->self);
            $context_final = $self_storage->final;
        } elseif ($stmt->class instanceof PhpParser\Node\Expr
            && ($receiver = self::getReceiverObject($codebase, $lhs_type_part, $fq_class_name)) !== null
        ) {
            // `$plugin::name()` and `$class::name()` are for that class or a subclass of it, as `$plugin->name()` is:
            // `static` is the class when the object isn't late static, `static::NAME` when it is that class exactly
            $static_type = $receiver;
            $context_final = MethodCallReturnTypeFetcher::bindsStaticToReceiverClass($codebase, $receiver);
        } elseif ($context->calling_method_id !== null) {
            // differentiate between these cases:
            //   1. "static" comes from the CALLED static method - use $fq_class_name.
            //   2. "static" in return type comes from return type of the
            //   method CALLING the currently analyzed static method - use $context->self.
            $static_type = self::hasStaticInType($signature_type)
                ? $fq_class_name
                : $context->self;
        } else {
            $static_type = $fq_class_name;
        }

        return [
            $static_type,
            $static_type instanceof TNamedObject
                ? $class_storage->final || $context_final
                : is_string($static_type)
                    && ($static_type !== $context->self
                        || $class_storage->final
                        || $context_final),
        ];
    }

    /**
     * The object a static call through an object or a non-literal class-string is for: the class or a subclass of it,
     * led by the member of an intersection that is $fq_class_name, the class the method was found on
     *
     * @psalm-capabilities read-props
     */
    private static function getReceiverObject(
        Codebase $codebase,
        Atomic $lhs_type_part,
        string $fq_class_name,
    ): ?TNamedObject {
        $receiver = match (true) {
            // a method called through an enum case is its enum's, as `get_class()` of the case is the enum
            $lhs_type_part instanceof TEnumCase => new TNamedObject($lhs_type_part->value),
            $lhs_type_part instanceof TNamedObject => $lhs_type_part,
            $lhs_type_part instanceof TClassString => $lhs_type_part->as_type,
            $lhs_type_part instanceof TDependentGetClass && $lhs_type_part->as_type->isSingleAtomic()
                => $lhs_type_part->as_type->getSingleAtomic(),
            default => null,
        };

        if (!$receiver instanceof TNamedObject) {
            return null;
        }

        if (!$receiver->extra_types || self::isOrExtends($codebase, $receiver, $fq_class_name)) {
            return $receiver;
        }

        // `$x::name()` with `Marker&Named $x` is for a `Named&Marker` when `name()` is found on `Named`
        foreach ($receiver->extra_types as $key => $member) {
            if ($member instanceof TNamedObject && self::isOrExtends($codebase, $member, $fq_class_name)) {
                $first = $receiver->setIntersectionTypes([]);
                $extra_types = [$first->getKey() => $first, ...$receiver->extra_types];
                unset($extra_types[$key]);

                return $member->setIntersectionTypes($extra_types);
            }
        }

        return $receiver;
    }

    /**
     * Whether the class of $type is known and is $fq_class_name or extends or implements it
     *
     * @psalm-capabilities read-props
     */
    private static function isOrExtends(Codebase $codebase, TNamedObject $type, string $fq_class_name): bool
    {
        return $codebase->classlike_storage_provider->has($type->value)
            && TypeExpander::isOrExtends($codebase, $type->value, $fq_class_name);
    }

    /**
     * Whether a static call names its class, which forwards no late static binding: `Box::of()`, not `self::of()`,
     * `static::of()` or `parent::of()`
     *
     * @psalm-capabilities read-props
     */
    private static function namesTheClass(StaticCall $stmt): bool
    {
        return $stmt->class instanceof PhpParser\Node\Name
            && !in_array(strtolower($stmt->class->name), ['self', 'static', 'parent'], true);
    }

    /**
     * The class templates of the method $stmt calls, bound to what the class it is called on and, for `parent::`,
     * the class it is called from extend them with
     *
     * @return array<string, non-empty-array<string, Union>>|null
     */
    public static function collectClassTemplateParams(
        Codebase $codebase,
        StaticCall $stmt,
        Context $context,
        Atomic $lhs_type_part,
        MethodIdentifier $method_id,
        ClassLikeStorage $declaring_class_storage,
        ClassLikeStorage $class_storage,
    ): ?array {
        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $class_storage,
            $method_id->method_name,
            $lhs_type_part,
            $method_id->fq_class_name === $context->self && !self::namesTheClass($stmt),
        );

        // inside the class, a call through `self::` or `static::` binds its templates to themselves
        if ($method_id->fq_class_name === $context->self && !self::namesTheClass($stmt)) {
            foreach ($class_storage->template_types ?? [] as $template_name => $type_map) {
                $found_generic_params ??= [];

                foreach ($type_map as $defining_class => $as_type) {
                    $found_generic_params[$template_name][$defining_class] ??= new Union([
                        new TTemplateParam($template_name, $as_type, $defining_class),
                    ]);
                }
            }
        }

        if ($found_generic_params
            && $stmt->class instanceof PhpParser\Node\Name
            && $stmt->class->getParts() === ['parent']
            && $context->self
            && ($self_class_storage = $codebase->classlike_storage_provider->get($context->self))
            && $self_class_storage->template_extended_params
        ) {
            foreach ($self_class_storage->template_extended_params as $template_fq_class_name => $extended_types) {
                foreach ($extended_types as $type_key => $extended_type) {
                    if (isset($found_generic_params[$type_key][$template_fq_class_name])) {
                        $found_generic_params[$type_key][$template_fq_class_name] = $extended_type;
                        continue;
                    }

                    foreach ($extended_type->getAtomicTypes() as $t) {
                        if ($t instanceof TTemplateParam
                            && isset($found_generic_params[$t->param_name][$t->defining_class])
                        ) {
                            $found_generic_params[$type_key][$template_fq_class_name]
                                = $found_generic_params[$t->param_name][$t->defining_class];
                        } else {
                            $found_generic_params[$type_key][$template_fq_class_name]
                                = $extended_type;
                            break;
                        }
                    }
                }
            }

            // the body of an ancestor collected for a subclass (a constructor it calls) has `$this` of the subclass:
            // its params have the templates of the class as the subclass binds them, so the parent call has them too
            $this_type = $context->vars_in_scope['$this'] ?? null;
            $this_object = $this_type !== null && $this_type->isSingleAtomic() ? $this_type->getSingleAtomic() : null;

            if ($context->collect_initializations
                && $this_object instanceof TNamedObject
                && strtolower($this_object->value) !== strtolower($context->self)
                && $codebase->classlike_storage_provider->has($this_object->value)
            ) {
                $this_generic_params = ClassTemplateParamCollector::collect(
                    $codebase,
                    $self_class_storage,
                    $codebase->classlike_storage_provider->get($this_object->value),
                    null,
                    $this_object,
                    true,
                );

                if ($this_generic_params !== null && $this_generic_params !== []) {
                    $this_template_result = new TemplateResult([], $this_generic_params);

                    foreach ($found_generic_params as $template_name => $types_by_class) {
                        foreach ($types_by_class as $defining_class => $type) {
                            $found_generic_params[$template_name][$defining_class]
                                = TemplateInferredTypeReplacer::replace($type, $this_template_result, $codebase);
                        }
                    }
                }
            }
        }

        return $found_generic_params;
    }

    /**
     * Dumb way to determine whether a type contains "static" somewhere inside.
     *
     * @psalm-pure
     */
    private static function hasStaticInType(Type\TypeNode $type): bool
    {
        // `@return static::NAME` is the constant of the called class, as `@return static` is the called class
        $visitor = new ContainsStaticVisitor(with_class_constants: true);
        $visitor->traverse($type);
        return $visitor->matches();
    }

    /**
     * Null for a native method only the callmap of the analysed version has, newer than the runtime
     *
     * @psalm-capabilities read-props
     */
    private static function getMethodStorage(Codebase $codebase, ?MethodIdentifier $method_id): ?MethodStorage
    {
        if ($method_id === null) {
            return null;
        }

        try {
            return $codebase->methods->getStorage($method_id, true);
        } catch (UnexpectedValueException) {
            return null;
        }
    }
}

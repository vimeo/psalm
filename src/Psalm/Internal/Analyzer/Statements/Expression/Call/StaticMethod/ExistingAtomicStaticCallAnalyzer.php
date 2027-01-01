<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\StaticMethod;

use PhpParser;
use PhpParser\Node\Expr\StaticCall;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\AttributesAnalyzer;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallProhibitionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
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
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\IndexedAccessOffsetExpander;
use Psalm\Issue\AbstractInstantiation;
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
use function explode;
use function in_array;
use function is_string;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * @psalm-import-type CapabilitySet from Capabilities
 * @internal
 */
final class ExistingAtomicStaticCallAnalyzer
{
    /**
     * A call, not a first-class callable (`A::m(...)`): AtomicStaticCallAnalyzer types those itself
     *
     * @param  list<PhpParser\Node\Arg> $args
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        CodeLocation $code_location,
        array $args,
        Context $context,
        Atomic $lhs_type_part,
        MethodIdentifier $method_id,
        string $cased_method_id,
        ClassLikeStorage $class_storage,
        bool &$moved_call,
        ?TemplateResult $inferred_template_result = null,
    ): void {
        $codebase = $statements_analyzer->codebase;

        MethodCallProhibitionAnalyzer::analyze(
            $statements_analyzer,
            $context,
            $method_id,
            $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName(),
            $code_location,
            $statements_analyzer->getSuppressedIssues(),
        );

        MethodCallProhibitionAnalyzer::checkDeprecatedStaticCall(
            $statements_analyzer,
            $method_id,
            $code_location,
        );

        $found_generic_params = self::collectClassTemplateParams(
            $codebase,
            $stmt,
            $context,
            $lhs_type_part,
            $method_id,
            $codebase->classlike_storage_provider->get($method_id->fq_class_name),
            $class_storage,
        );

        // a static call naming a generic class, inside it too, binds no template of the class, unless it runs the
        // method on `$this`: the arguments do, as those of its constructor, and what the class gives is used only for
        // the templates they leave unbound
        $class_template_fallbacks = [];
        $class_template_types = [];
        $class_lower_bounds = $found_generic_params ?: [];

        if ($class_lower_bounds
            && self::namesTheClass($stmt)
            && !self::runsOnThis($codebase, $context, $method_id)
            && $lhs_type_part::class === TNamedObject::class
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

        if ($class_template_types !== []) {
            $template_result->constructed_class = $class_storage->name;
        }

        if ($inferred_template_result) {
            $template_result->addMissingLowerBounds(array_diff_key(
                $inferred_template_result->lower_bounds,
                $class_template_fallbacks,
            ));
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $declaring_method_storage = self::getMethodStorage($codebase, $declaring_method_id ?? $method_id);

        // the closures among the arguments take the templates of the method the earlier arguments bind, as for an
        // instance call (see ExistingAtomicMethodCallAnalyzer)
        $method_template_types = $declaring_method_storage?->template_types;

        if ($method_template_types !== null && $method_template_types !== []) {
            $method_template_types = $template_result->bindReceiverTemplatesInBounds($method_template_types, $codebase);

            // a template of the method may have the name of one of the class
            foreach ($method_template_types as $template_name => $type_map) {
                $template_result->template_types[$template_name]
                    = ($template_result->template_types[$template_name] ?? []) + $type_map;
            }
        }

        // a static call naming a class does not forward the late static binding: `static` is that class
        $static_is_called_class = self::namesTheClass($stmt) && $declaring_method_storage?->is_static;

        // the arguments, the hints of closure params and the conditionals of the return type are read with `static` of
        // the call only when it is that class: forwarding calls and template classes keep `static` as declared
        if ($static_is_called_class) {
            $template_result->static_class_type = $class_storage->name;
            $template_result->static_class_is_final = true;
        }

        $method_storage = $codebase->methods->getUserMethodStorage($method_id);

        $overload = null;

        if ($method_storage && $method_storage->overloads !== []) {
            $overload = OverloadSelector::selectOrReal(
                $statements_analyzer,
                $codebase,
                $args,
                $context,
                $method_storage->overloads,
                $method_storage,
                $class_storage->name,
                $static_is_called_class || $class_storage->final,
            );
        }

        $args_checked = CallAnalyzer::checkMethodArgs(
            $method_id,
            $args,
            $template_result,
            $context,
            $code_location,
            $statements_analyzer,
            $static_is_called_class,
            $overload,
            called_class_storage: $class_storage,
        ) !== false;

        AttributesAnalyzer::analyzeStaticGetAttributesCall($statements_analyzer, $method_id, $stmt);

        // `parent::__construct()`, `self::__construct()` and `A::__construct()` run the constructor they name
        if ($declaring_method_id !== null
            && strtolower($stmt_name->name) === '__construct'
            && $stmt->class instanceof PhpParser\Node\Name
            && strtolower($stmt->class->name) !== 'static'
        ) {
            NewAnalyzer::checkLiteralDateArgument($statements_analyzer, $codebase, $args, $declaring_method_id);
        }

        // the arguments are evaluated before the body runs: `parent::__construct($this->name)` reads the property
        // before the constructor of the parent sets it
        if ($context->collect_initializations && $context->self !== null) {
            if ($stmt_name->name === '__construct'
                && $codebase->classExtends($context->self, $method_id->fq_class_name)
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

            self::collectInitializations(
                $statements_analyzer,
                $context,
                $context->self,
                $method_id,
                $class_storage,
                $declaring_method_storage,
                $code_location,
            );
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

        if ($declaring_method_storage !== null) {
            self::forgetWrittenProperties(
                $statements_analyzer,
                $stmt,
                $args,
                $context,
                $method_id,
                $declaring_method_id ?? $method_id,
                $declaring_method_storage,
                $class_storage,
            );
        }

        // in a trait, the class using it
        $called_class = $stmt->class instanceof PhpParser\Node\Name && $stmt->class->getParts() === ['parent']
            ? $context->self ?? (string) $statements_analyzer->getFQCLN()
            : $class_storage->name;

        $return_type_candidate = self::getReturnTypeOfProvider(
            $statements_analyzer,
            $stmt,
            $stmt_name,
            $context,
            $method_id,
            $declaring_method_id,
            $called_class,
        );

        if (!$return_type_candidate) {
            $return_type_candidate = self::getMethodReturnType(
                $statements_analyzer,
                $codebase,
                $stmt,
                $method_id,
                $args,
                $template_result,
                $lhs_type_part,
                $context,
                $called_class,
                $class_storage,
                $overload,
            );
        }

        // `$object::cases()`
        if ($return_type_candidate
            && $stmt->class instanceof PhpParser\Node\Expr
            && ($lhs_type_part instanceof TNamedObject || $lhs_type_part instanceof TTemplateParam)
        ) {
            $return_type_candidate = MethodCallReturnTypeFetcher::getCasesOfAnInstance(
                $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
                $return_type_candidate,
            );
        }

        if ($method_storage) {
            self::checkAbstractCall($statements_analyzer, $stmt, $method_id, $code_location);
            self::checkStaticInstantiation(
                $statements_analyzer,
                $stmt,
                $method_id,
                $method_storage,
                $class_storage,
                $code_location,
            );

            ReturnsThisAnalyzer::markCallReturningThis(
                $codebase,
                $stmt,
                $method_id,
                $method_storage,
                $template_result,
            );

            $call_capabilities = self::analyzeEffects(
                $statements_analyzer,
                $stmt,
                $args,
                $context,
                $method_storage,
                $cased_method_id,
                $template_result,
                $found_generic_params ?? [],
            );

            self::checkUnusedCall(
                $statements_analyzer,
                $stmt_name,
                $context,
                $method_id,
                $cased_method_id,
                $method_storage,
                $class_storage,
                $call_capabilities,
            );

            self::applyAssertions(
                $statements_analyzer,
                $stmt,
                $stmt_name,
                $args,
                $context,
                $lhs_type_part,
                $method_id,
                $called_class,
                $method_storage,
                $class_storage,
                $template_result,
                $static_is_called_class,
            );
        } else {
            // a builtin method known from reflection only: it may do what its reflected storage says,
            // which is anything but for the few known to be pure, as for instance calls
            $native_capabilities = $declaring_method_id !== null
                && $codebase->methods->hasStorage($declaring_method_id)
                ? $codebase->methods->getStorage($declaring_method_id)->capabilities
                : Capabilities::ALL;

            NewAnalyzer::addCalleeCapabilities($stmt, $native_capabilities);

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

        if (self::migrateCall($statements_analyzer, $stmt, $stmt_name, $context, $declaring_method_id)) {
            $moved_call = true;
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

        $method_storage ??= $declaring_method_id !== null ? $declaring_method_storage : null;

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

        if ($method_storage) {
            GlobalAnalyzer::readGlobalsWrittenBy(
                $statements_analyzer,
                $context,
                $method_storage,
                $stmt->getArgs(),
                self::getRunningClass($codebase, $stmt, $context, $method_id, $class_storage),
            );
        }

        if ($method_storage?->has_yield || $method_storage?->returns_fresh) {
            // a generator method always returns a new generator, and `@psalm-return-fresh` a new object: nothing
            // else holds it
            $return_type_candidate = $return_type_candidate->setProperties(['reference_free' => true]);
        }

        $previous_stmt_type = $statements_analyzer->node_data->getType($stmt);
        $stmt_type = Type::combineUnionTypes($previous_stmt_type, $return_type_candidate);
        // a call on several classes returns a reference only if the method of each does
        $stmt_type = $stmt_type->setByRef(
            $method_storage !== null
                && $method_storage->returns_by_ref
                && ($previous_stmt_type === null || $previous_stmt_type->by_ref),
        );
        $statements_analyzer->node_data->setType($stmt, $stmt_type);

        if ($codebase->store_node_types
            && !$context->collect_initializations
        ) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                (string) $method_id . '()',
            );

            $codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt->name,
                $stmt_type->getId(),
                $stmt,
            );
        }
    }

    /**
     * Collects the properties the method of an ancestor initialises on `$this`
     */
    private static function collectInitializations(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $self,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
        ?MethodStorage $method_storage,
        CodeLocation $code_location,
    ): void {
        // a static method has no `$this` to initialise
        if (!$class_storage->user_defined || $method_storage?->is_static) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        // a method no class defines (declared by an interface or an abstract class) has no body to collect from
        if ($appearing_method_id === null
            || !$codebase->classExtends($self, $appearing_method_id->fq_class_name)
            || isset($context->initialized_methods[(string) $appearing_method_id])
        ) {
            return;
        }

        $context->initialized_methods[(string) $appearing_method_id] = true;

        $old_include_location = $context->include_location;
        $vars_in_scope = $context->vars_in_scope;

        $context->include_location = $code_location;
        $context->self = $appearing_method_id->fq_class_name;

        $statements_analyzer->getFileAnalyzer()->getMethodMutations($appearing_method_id, $context);

        // the locals, and what the constructor of the ancestor learns about `$this`, hold only inside it
        foreach ($vars_in_scope as $var_id => $type) {
            if (!str_starts_with($var_id, '$this->')) {
                $context->vars_in_scope[$var_id] = $type;
            }
        }

        $context->include_location = $old_include_location;
        $context->self = $self;
    }

    /**
     * Forgets what the context knows of the properties the call may write
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function forgetWrittenProperties(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        array $args,
        Context $context,
        MethodIdentifier $method_id,
        MethodIdentifier $declaring_method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $static_property_mutations = ParamPropertyMutationResolver::getStaticPropertyMutations(
            $statements_analyzer,
            $method_storage,
        );

        $running_class = self::getRunningClass($codebase, $stmt, $context, $method_id, $class_storage);

        CallAnalyzer::forgetArgumentPropertiesWrittenByCallee(
            $statements_analyzer,
            $context,
            $method_storage,
            $args,
            called_class: $running_class,
        );

        // `parent::method()` and `Ancestor::method()` run an instance method on `$this`
        if (!$method_storage->is_static && isset($context->vars_in_scope['$this'])) {
            // it may unset one of its properties, unless its body is known to write none
            if (Capabilities::mayWriteProperties($method_storage->capabilities)
                && !($method_storage->writes_only_this_properties
                    && ($method_storage->this_property_mutations ?? []) === [])
            ) {
                $context->forgetFoundProperty('$this->{}');
            }

            if ($context->self !== null) {
                MethodCallPurityAnalyzer::forgetWhatAncestorMethodWrites(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $method_id,
                    $method_storage,
                    $codebase->classlike_storage_provider->get($context->self),
                );
            }
        }

        if ($context->collect_initializations) {
            return;
        }

        CallAnalyzer::forgetStaticPropertiesWrittenByOverrides(
            $statements_analyzer,
            $context,
            $method_storage,
            $running_class,
        );

        if ($static_property_mutations !== []) {
            $context->resetMutatedStaticProperties(
                $static_property_mutations,
                $running_class,
                $codebase->methods->getAppearingMethodId($method_id)->fq_class_name
                    ?? $declaring_method_id->fq_class_name,
                $codebase,
            );
        }
    }

    /**
     * The return type a return type provider of the called class, or of the class declaring the method, gives
     */
    private static function getReturnTypeOfProvider(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        MethodIdentifier $method_id,
        ?MethodIdentifier $declaring_method_id,
        string $called_class,
    ): ?Union {
        $return_type_provider = $statements_analyzer->codebase->methods->return_type_provider;

        $return_type = $return_type_provider->has($called_class)
            ? $return_type_provider->getReturnType(
                $statements_analyzer,
                $called_class,
                $stmt_name->name,
                $stmt,
                $context,
                new CodeLocation($statements_analyzer, $stmt_name),
            )
            : null;

        // a builtin method may be known from the callmap only
        $declaring_method_id ??= $method_id;

        if ($return_type
            || (string) $declaring_method_id === $called_class . '::' . $method_id->method_name
            || !$return_type_provider->has($declaring_method_id->fq_class_name)
        ) {
            return $return_type;
        }

        return $return_type_provider->getReturnType(
            $statements_analyzer,
            $declaring_method_id->fq_class_name,
            $declaring_method_id->method_name,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $stmt_name),
            null,
            $called_class,
            $stmt_name->name,
        );
    }

    /**
     * Charges the caller with what the call does
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param array<string, non-empty-array<string, Union>> $found_generic_params
     * @return CapabilitySet
     */
    private static function analyzeEffects(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        array $args,
        Context $context,
        MethodStorage $method_storage,
        string $cased_method_id,
        TemplateResult $template_result,
        array $found_generic_params,
    ): int {
        $codebase = $statements_analyzer->codebase;

        // what the purity templates of the method are bound to here
        $template_capabilities = CallPurityResolver::getCallCapabilities(
            $statements_analyzer,
            $codebase,
            $method_storage,
            Capabilities::NONE,
            $template_result,
            $found_generic_params,
            args: $args,
        );
        $own_capabilities = CallPurityResolver::getOwnCapabilities($codebase, $method_storage, $template_result);
        $resolved_capabilities = $template_capabilities | $own_capabilities;

        $call_capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            $resolved_capabilities,
            $method_storage->params,
            $args,
        );

        NewAnalyzer::addCalleeCapabilities($stmt, $call_capabilities);

        $statements_analyzer->signalMutation(
            $call_capabilities,
            $context,
            'method ' . $cased_method_id,
            ImpureMethodCall::class,
            $stmt,
            $own_capabilities,
            false,
            $method_storage,
        );

        ObjectHandOffAnalyzer::analyzeCall(
            $statements_analyzer,
            $context,
            $method_storage,
            $args,
        );

        if (ObjectHandOffAnalyzer::isFiberSuspend($method_storage)) {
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
            $args,
            $method_storage->params,
            $call_capabilities,
            ImpureMethodCall::class,
            'method ' . $cased_method_id,
        );

        return $call_capabilities;
    }

    /**
     * @param CapabilitySet $call_capabilities
     */
    private static function checkUnusedCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        MethodIdentifier $method_id,
        string $cased_method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        int $call_capabilities,
    ): void {
        if (!NoDiscardAnalyzer::isDiscardReported($context, $method_storage, false)
            && !self::isUnusedPureCall(
                $statements_analyzer->codebase,
                $context,
                $method_storage,
                $class_storage,
                $call_capabilities,
            )
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UnusedMethodCall(
                'The call to ' . $cased_method_id . ' is not used',
                new CodeLocation($statements_analyzer, $stmt_name),
                (string) $method_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether nothing uses the result of a call that does nothing else
     *
     * @param CapabilitySet $call_capabilities
     * @psalm-capabilities read-props
     */
    private static function isUnusedPureCall(
        Codebase $codebase,
        Context $context,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        int $call_capabilities,
    ): bool {
        $declared_return_type = $method_storage->return_type;
        $signature_return_type = $method_storage->signature_return_type;

        return $codebase->reportsUselessCode()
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
            && !AssertionsFromInheritanceResolver::hasAny($codebase, $method_storage, $class_storage)
            && !MethodCallPurityAnalyzer::isCalledForItsTemplatesEffects($method_storage)
            && !ObjectHandOffAnalyzer::isFiberSuspend($method_storage);
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function applyAssertions(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        array $args,
        Context $context,
        Atomic $lhs_type_part,
        MethodIdentifier $method_id,
        string $fq_class_name,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        TemplateResult $template_result,
        bool $static_is_called_class,
    ): void {
        $codebase = $statements_analyzer->codebase;

        // `static` in the called method: the class named by the call, or the caller's when the call forwards it
        $assertion_static_class = $static_is_called_class
            ? $fq_class_name
            : (self::forwardsStatic($stmt) ? 'static' : null);

        // what `static` is in the types of the assertions: late static when it may be a subclass of the class
        if ($lhs_type_part instanceof TTemplateParam) {
            $assertion_static_type = $lhs_type_part;
        } elseif ($lhs_type_part instanceof TTemplateParamClass) {
            $assertion_static_type = $lhs_type_part->getTemplateParam();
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
        $assertion_this_var_id = self::runsOnThis($codebase, $context, $method_id) ? '$this' : null;

        CallAnalyzer::applyMethodAssertions(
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
            $assertion_this_var_id,
            $assertion_static_class,
            $assertion_static_type,
            $assertion_static_type,
        );
    }

    /**
     * Applies the rename or the move of the method that `psalm-refactor` was asked for to a call or a first-class
     * callable of it
     *
     * @return bool whether the class the call names was rewritten
     */
    public static function migrateCall(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        PhpParser\Node\Identifier $stmt_name,
        Context $context,
        ?MethodIdentifier $declaring_method_id,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        // a name the call doesn't spell (`A::$name()`) has no source to rewrite
        if (!$codebase->alter_code || $stmt_name instanceof VirtualNode || !$declaring_method_id) {
            return false;
        }

        $transformation = $codebase->call_transforms[strtolower((string) $declaring_method_id) . '\((.*\))'] ?? null;

        if ($transformation === null || !str_ends_with($transformation, '($1)')) {
            return false;
        }

        [$new_fq_class_name, $new_method_name] = explode('::', substr($transformation, 0, -4)) + [1 => ''];
        $is_moved = strtolower($declaring_method_id->fq_class_name) !== strtolower($new_fq_class_name);

        // `$object::m()` names no class to change
        if ($is_moved && !$stmt->class instanceof PhpParser\Node\Name) {
            return false;
        }

        FileManipulationBuffer::add($statements_analyzer->getFilePath(), [
            new FileManipulation(
                (int) $stmt_name->getAttribute('startFilePos'),
                (int) $stmt_name->getAttribute('endFilePos') + 1,
                $new_method_name,
            ),
        ]);

        return $stmt->class instanceof PhpParser\Node\Name
            && $codebase->classlikes->handleClassLikeReferenceInMigration(
                $codebase,
                $statements_analyzer,
                $stmt->class,
                $new_fq_class_name,
                $context,
                $is_moved,
                $stmt->class->toString() === 'self',
            );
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
        Atomic $lhs_type_part,
        Context $context,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        ?FunctionLikeStorage $overload,
    ): ?Union {
        $self_fq_class_name = $fq_class_name;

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
                $method_id,
            );

            $parent_class = $codebase->methods->getParentClassInSignature($method_id);

            // a template may stand for the `static` of the caller, which stays late static when the called class is
            // the caller's: the `static` of the signature is bound first
            if ($final && $static_type === $context->self && !$class_storage->final) {
                $return_type_candidate = TypeExpander::expandUnion(
                    $codebase,
                    $return_type_candidate,
                    $self_fq_class_name,
                    $static_type,
                    $parent_class,
                    true,
                    false,
                    true,
                );
                $final = false;
            }

            // the constants in the offsets of `T[...]` are read in the class the call is for
            if ($template_result->lower_bounds) {
                (new IndexedAccessOffsetExpander(
                    $codebase,
                    $self_fq_class_name,
                    $static_type,
                    $parent_class,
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
                $static_type instanceof TNamedObject ? $static_type->value : null,
            );

            $return_type_candidate = TypeExpander::expandUnion(
                $codebase,
                $return_type_candidate,
                $self_fq_class_name,
                $static_type,
                $parent_class,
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
     * Reports a call, or a first-class callable, of an abstract method: only `static::` runs the method of a subclass
     */
    public static function checkAbstractCall(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        MethodIdentifier $method_id,
        CodeLocation $code_location,
    ): void {
        if (!$stmt->class instanceof PhpParser\Node\Name || $stmt->class->toLowerString() === 'static') {
            return;
        }

        $method_storage = $statements_analyzer->codebase->methods->getUserMethodStorage($method_id);

        if ($method_storage?->abstract) {
            IssueBuffer::maybeAdd(
                new AbstractMethodCall(
                    'Cannot call an abstract ' . ($method_storage->is_static ? 'static ' : '')
                        . 'method ' . (string) $method_id . ' directly',
                    $code_location,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Reports a call naming an abstract class of a static method using `new static`: `static` is that class there
     *
     * @param ClassLikeStorage $class_storage the class the call names, which $method_id may not when the method is
     *                                        private to the calling class
     */
    private static function checkStaticInstantiation(
        StatementsAnalyzer $statements_analyzer,
        StaticCall $stmt,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        CodeLocation $code_location,
    ): void {
        if (!self::namesTheClass($stmt) || !$method_storage->instantiates_static || !$class_storage->abstract) {
            return;
        }

        IssueBuffer::maybeAdd(
            new AbstractInstantiation(
                'Unable to instantiate an abstract class ' . $class_storage->name . ': '
                    . $statements_analyzer->codebase->methods->getCasedMethodId($method_id) . '() uses new static',
                $code_location,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * What `static` stands for in the signature of the method $stmt calls on $fq_class_name, and whether it is that
     * class exactly
     *
     * @return array{string|TNamedObject|TTemplateParam|null, bool}
     * @psalm-capabilities read-props
     */
    public static function getStaticClassType(
        Codebase $codebase,
        StaticCall $stmt,
        Atomic $lhs_type_part,
        Context $context,
        string $fq_class_name,
        ClassLikeStorage $class_storage,
        Type\TypeNode $signature_type,
        MethodIdentifier $method_id,
    ): array {
        $context_final = false;

        if ($lhs_type_part instanceof TTemplateParam) {
            $static_type = $lhs_type_part;
        } elseif ($lhs_type_part instanceof TTemplateParamClass) {
            $static_type = $lhs_type_part->getTemplateParam();
        } elseif (self::forwardsStatic($stmt)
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
            if (self::hasStaticInType($signature_type)) {
                $static_type = $fq_class_name;
                // `A::make()` is an `A` inside `A` too
                $context_final = !self::runsOnThis($codebase, $context, $method_id);
            } else {
                $static_type = $context->self;
            }
        } else {
            $static_type = $fq_class_name;
        }

        if ($static_type instanceof TNamedObject
            && self::getMethodStorage(
                $codebase,
                $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
            )?->is_static
        ) {
            $static_type = MethodCallReturnTypeFetcher::getStaticMethodReceiver($static_type);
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
     * Whether a static call forwards the late static binding of the caller: `self::of()`, `static::of()`,
     * `parent::of()`
     *
     * @psalm-capabilities read-props
     */
    private static function forwardsStatic(StaticCall $stmt): bool
    {
        return $stmt->class instanceof PhpParser\Node\Name && !self::namesTheClass($stmt);
    }

    /**
     * The class `static` stands for in the method called
     *
     * @psalm-capabilities read-props
     */
    private static function getRunningClass(
        Codebase $codebase,
        StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ClassLikeStorage $class_storage,
    ): string {
        return $context->self !== null
            && (self::forwardsStatic($stmt) || self::runsOnThis($codebase, $context, $method_id))
                ? $context->self
                : $class_storage->name;
    }

    /**
     * Whether a call of the method runs it on the `$this` of the caller: an instance method of its class or of an
     * ancestor
     *
     * @psalm-capabilities read-props
     */
    private static function runsOnThis(Codebase $codebase, Context $context, MethodIdentifier $method_id): bool
    {
        return isset($context->vars_in_scope['$this'])
            && $context->self !== null
            && TypeExpander::isOrExtends($codebase, $context->self, $method_id->fq_class_name)
            && self::getMethodStorage(
                $codebase,
                $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
            )?->is_static === false;
    }

    /**
     * The class templates of the method $stmt calls, bound to what the class it is called on and, for `parent::` and
     * an ancestor whose method runs on `$this`, the class it is called from extend them with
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
        $runs_on_this = self::namesTheClass($stmt) && self::runsOnThis($codebase, $context, $method_id);
        $forwarded_inside_the_class = $class_storage->name === $context->self
            && ($runs_on_this || !self::namesTheClass($stmt));

        $found_generic_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_class_storage,
            $class_storage,
            $method_id->method_name,
            $lhs_type_part,
            $forwarded_inside_the_class,
        );

        // inside the class, a call through `self::` or `static::` binds its templates to themselves
        if ($forwarded_inside_the_class) {
            foreach ($class_storage->template_types ?? [] as $template_name => $type_map) {
                $found_generic_params ??= [];

                foreach ($type_map as $defining_class => $as_type) {
                    $found_generic_params[$template_name][$defining_class] ??= new Union([
                        new TTemplateParam($template_name, $as_type, $defining_class),
                    ]);
                }
            }
        }

        if ($found_generic_params !== null
            && $found_generic_params !== []
            && !$forwarded_inside_the_class
            && ($runs_on_this
                || ($stmt->class instanceof PhpParser\Node\Name && $stmt->class->getParts() === ['parent']))
            && $context->self
            && ($self_class_storage = $codebase->classlike_storage_provider->get($context->self))
            && $self_class_storage->template_extended_params !== null
            && $self_class_storage->template_extended_params !== []
        ) {
            foreach ($self_class_storage->template_extended_params as $template_fq_class_name => $extended_types) {
                foreach ($extended_types as $type_key => $extended_type) {
                    // through the classes and traits in between, whose templates are not those of the calling class
                    $found_generic_params[$type_key][$template_fq_class_name]
                        = ClassTemplateParamCollector::getExtendedType(
                            $self_class_storage,
                            $template_fq_class_name,
                            $type_key,
                        ) ?? $extended_type;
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
        return (new ContainsStaticVisitor(with_class_constants: true))->isIn($type);
    }

    /**
     * Null for a native method only the callmap of the analysed version has, newer than the runtime
     *
     * @psalm-capabilities read-props
     */
    private static function getMethodStorage(Codebase $codebase, MethodIdentifier $method_id): ?MethodStorage
    {
        try {
            return $codebase->methods->getStorage($method_id, true);
        } catch (UnexpectedValueException) {
            return null;
        }
    }
}

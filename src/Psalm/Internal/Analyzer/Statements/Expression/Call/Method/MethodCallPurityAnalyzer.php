<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use PhpParser;
use PhpParser\Node\Expr;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\PurityWildcardInference;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer as AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ByRefArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NoDiscardAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ParamPropertyMutationResolver;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ObjectHandOffAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\PropertyAccessAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnusedAssignmentRemover;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\ClosedInheritanceToUnion;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\UnusedMethodCall;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\VirtualIdentifier;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_key_exists;
use function array_pop;
use function array_values;
use function count;
use function explode;
use function preg_match;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class MethodCallPurityAnalyzer
{
    private const ENGINE_STATE_MOVERS = [
        'fiber::start' => true,
        'fiber::resume' => true,
        'fiber::throw' => true,
        'generator::send' => true,
        'generator::throw' => true,
    ];

    /**
     * Whether mutations of the receiver's own state are fine for the caller: the receiver is
     * pure-compatible or external-mutation-free, so nobody else can see it change. `$this` never
     * is, even where its type is reference-free: mutating it mutates the caller's own instance.
     *
     * @psalm-capabilities read-props
     */
    public static function receiverAllowsInternalMutations(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
    ): bool {
        if (ReturnsThisAnalyzer::isReceiverThis($var)) {
            return false;
        }

        return $statements_analyzer->node_data->isPureCompatible($var);
    }

    /**
     * Whether the method may hand over the receiver, which is not `$this`
     */
    private static function handsOverReceiver(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        MethodStorage $method_storage,
    ): bool {
        return !ReturnsThisAnalyzer::isReceiverThis($var)
            && ObjectHandOffAnalyzer::handsOverThis($statements_analyzer, $method_storage);
    }

    /**
     * The capabilities a call of a method requires from its caller, given the receiver: reading
     * the receiver's own state is like passing it as an argument. Mutating it is free when the
     * receiver is pure-compatible or external-mutation-free (fresh), needs write-this-props when it is
     * `$this` or state of the closure being analysed and write-props otherwise, as writing its
     * properties directly would. Callers that know the receiver to be fresh by other means say so
     * with $receiver_is_fresh.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    public static function getMethodCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        MethodStorage $method_storage,
        bool $receiver_is_fresh = false,
    ): int {
        return self::getReceiverCallCapabilities(
            $statements_analyzer,
            $var,
            $method_storage->capabilities,
            $receiver_is_fresh,
        );
    }

    /**
     * What converting $receiver, of the class $type, to a string with `__toString()` costs: what the explicit
     * call `$receiver->__toString()` costs.
     */
    public static function signalImplicitToStringCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Expr $receiver,
        TNamedObject $type,
        PhpParser\Node $location,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!$codebase->classlike_storage_provider->has($type->value)) {
            return;
        }

        $method_id = new MethodIdentifier($type->value, '__tostring');

        if (!$codebase->methodExists(
            $method_id,
            $context->calling_method_id,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $location) : null,
            !$context->collect_initializations ? $statements_analyzer : null,
            $statements_analyzer->getFilePath(),
        )) {
            return;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            return;
        }

        $method_storage = $codebase->methods->getStorage($declaring_method_id);
        $class_storage = $codebase->classlike_storage_provider->get($type->value);
        $var_id = ExpressionIdentifier::getExtendedVarId(
            $receiver,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $class_template_params = [];
        $template_result = null;

        // the receiver's class template params, as the explicit call has them: only its purity templates and
        // conditional capabilities read them
        if ($method_storage->purity_from_templates !== [] || $method_storage->conditional_capabilities !== []) {
            $class_template_params = ClassTemplateParamCollector::collect(
                $codebase,
                $codebase->methods->getClassLikeStorageForMethod($method_id),
                $class_storage,
                '__tostring',
                $type,
                $var_id === '$this',
            ) ?? [];

            $template_result = new TemplateResult([], $class_template_params);
            $template_result->receiver_bindings = $class_template_params;
        }

        self::chargeCall(
            $statements_analyzer,
            $codebase,
            $context,
            // the call the conversion makes, located where the conversion is
            new VirtualMethodCall($receiver, new VirtualIdentifier('__toString', $location->getAttributes())),
            $var_id,
            'possibly-mutating method ' . $type->value . '::__toString',
            $method_id,
            $method_storage,
            $class_storage,
            $template_result,
            $class_template_params,
            true,
        );
    }

    /**
     * Signals what the call $stmt of a method costs the caller: what the method does (as a plugin gives it for this
     * call, or its own capabilities), with its writes to the receiver as the caller sees them, what its purity
     * templates are bound to here, and what its by-reference arguments and a hand-off of the receiver add. The
     * receiver is no longer fresh after a hand-off.
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @param non-empty-string $description
     * @param bool $is_implicit whether PHP makes the call (`__toString()` of a conversion), which runs the method of
     *     the class of the object even where it is private
     * @return array{CapabilitySet, CapabilitySet, CapabilitySet} the capabilities of the callee, and those of the
     *     call before and after what its by-reference arguments add
     */
    private static function chargeCall(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\MethodCall $stmt,
        ?string $lhs_var_id,
        string $description,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        ?TemplateResult $template_result,
        array $class_template_params,
        bool $is_implicit,
    ): array {
        // a plugin may know what this call of the method requires, e.g. from its arguments
        $provided_capabilities = self::getProvidedCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_id,
            $context,
        );
        $callee_capabilities = self::getCalleeCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $template_result,
            $provided_capabilities,
        );

        $receiver_capabilities = self::getReceiverCallCapabilities(
            $statements_analyzer,
            $stmt->var,
            $callee_capabilities,
        );

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        // @psalm-purity-from-template: the call also needs the capabilities of the closures the
        // templates are bound to here; this can only make the call less pure, never more
        $template_capabilities = self::getTemplateCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $template_result,
            $class_template_params,
        );
        $call_capabilities = $receiver_capabilities | $template_capabilities;

        $inferred_template_capabilities = self::getInferredTemplateCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $class_storage,
            $template_result,
            $class_template_params,
            $template_capabilities,
        );

        $impure_callee = $callee_capabilities === Capabilities::ALL;

        $method_capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            $call_capabilities,
            $method_storage->params,
            $args,
            $impure_callee,
        );

        // the same for the inferred purity, which some template capabilities may be left out of
        $inferred_capabilities = Capabilities::equals($inferred_template_capabilities, $template_capabilities)
            ? $method_capabilities
            : ByRefArgumentAnalyzer::adjustCapabilities(
                $statements_analyzer,
                $context,
                $receiver_capabilities | $inferred_template_capabilities,
                $method_storage->params,
                $args,
                $impure_callee,
            );

        $statements_analyzer->signalMutation(
            $method_capabilities,
            $context,
            $description,
            ImpureMethodCall::class,
            // implicit calls (__get, __invoke, offsetGet, ...) are virtual nodes without a
            // location of their own, but their name points at the expression that triggers them
            $stmt->getAttribute('startFilePos') !== null ? $stmt : $stmt->name,
            // what the call costs the caller, as checked above: the callee's writes to a receiver
            // other than `$this` are write-props, and reading the receiver needs nothing (without
            // what a purity wildcard of a parameter leaves out, see getInferredTemplateCapabilities())
            $inferred_capabilities,
            false,
            // the level of an unannotated method is inferred from its body, which only
            // describes the method actually called if it can't be overridden elsewhere
            // (and not this call, if a plugin gave its level)
            $provided_capabilities === null
                && ($lhs_var_id === '$this'
                    || $method_storage->final
                    || $class_storage->final
                    || (!$is_implicit && $method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE))
                ? $method_storage
                : null,
            self::receiverAllowsInternalMutations($statements_analyzer, $stmt->var),
        );

        ObjectHandOffAnalyzer::analyzeCall($statements_analyzer, $context, $method_storage, $args, $stmt->var);

        // the callee's level does not include what its purity templates are bound to here
        if ($inferred_template_capabilities !== Capabilities::NONE) {
            $statements_analyzer->signalMutationOnlyInferred($inferred_template_capabilities);
        }

        return [$callee_capabilities, $call_capabilities, $method_capabilities];
    }

    /**
     * The capabilities a call of a method of the class of $class_storage whose name isn't known
     * (`$obj->{$name}()`) requires from its caller, given the receiver: any of its methods may run,
     * `__call()` too, which only its class contract caps. On an intersection, the method may be one
     * of any of the other parts, $intersection_types, each capped by its own contract. Without one,
     * or with the contract of a marker interface, which caps no implementer, the call may do anything.
     *
     * @param array<string, Atomic> $intersection_types
     * @return CapabilitySet
     */
    public static function getUnknownMethodCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        ClassLikeStorage $class_storage,
        array $intersection_types = [],
    ): int {
        if (!$class_storage->has_mutations_annotation || $class_storage->is_marker_interface) {
            return Capabilities::ALL;
        }

        $codebase = $statements_analyzer->codebase;
        $capabilities = $class_storage->capabilities;

        foreach ($intersection_types as $intersection_type) {
            $capabilities |= self::getClassContractCapabilities($codebase, $intersection_type);
        }

        return self::getReceiverCallCapabilities($statements_analyzer, $var, $capabilities);
    }

    /**
     * What any method of an object of the type $type may do, as the class contract of each part of
     * it caps them: the parts of an intersection, and the bound of a template. A method may be one
     * of any part, so it may do what any of them allows; a part that isn't a class, one without a
     * contract, or a marker interface, whose contract caps no implementer, allows anything.
     *
     * @return CapabilitySet
     */
    public static function getClassContractCapabilities(Codebase $codebase, Atomic $type): int
    {
        $capabilities = Capabilities::NONE;
        $types = [$type];

        while (($type = array_pop($types)) !== null) {
            if ($type instanceof TTemplateParam) {
                $types = [
                    ...$types,
                    ...array_values($type->as->getAtomicTypes()),
                    ...array_values($type->getIntersectionTypes()),
                ];
                continue;
            }

            if (!$type instanceof TNamedObject
                || !$codebase->classlikes->classOrInterfaceExists($type->value)
            ) {
                return Capabilities::ALL;
            }

            $class_storage = $codebase->classlike_storage_provider->get($type->value);

            if (!$class_storage->has_mutations_annotation || $class_storage->is_marker_interface) {
                return Capabilities::ALL;
            }

            $capabilities |= $class_storage->capabilities;
            $types = [...$types, ...array_values($type->getIntersectionTypes())];
        }

        return $capabilities;
    }

    /**
     * The capabilities a call of a method that may use $method_capabilities requires from its
     * caller, given the receiver (see getMethodCapabilities())
     *
     * @param CapabilitySet $method_capabilities
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    public static function getReceiverCallCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Expr $var,
        int $method_capabilities,
        bool $receiver_is_fresh = false,
    ): int {
        $capabilities = $method_capabilities & ~Capabilities::READ_PROPS;

        if ($receiver_is_fresh || self::receiverAllowsInternalMutations($statements_analyzer, $var)) {
            // Nobody else sees the receiver's own state change, even when it holds global state (a clone of a
            // global object, an object whose constructor read global state): what else it writes may be that.
            $capabilities &= ~Capabilities::RECEIVER_LOCAL;
        }

        return self::getCapabilitiesForReceiver(
            $capabilities,
            ReturnsThisAnalyzer::isReceiverThis($var)
                || $statements_analyzer->node_data->getType($var)?->closure_state === true,
            self::isFromGlobalState($statements_analyzer, $var),
        );
    }

    /**
     * The capabilities a plugin (MethodCapabilitiesProviderInterface) registered for the class
     * declaring the method gives this call of it
     *
     * @return CapabilitySet|null
     */
    private static function getProvidedCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        Context $context,
    ): ?int {
        $provider = $codebase->methods->capabilities_provider;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null || !$provider->has($declaring_method_id->fq_class_name)) {
            return null;
        }

        // implicit calls (__get, ...) have no location of their own, see analyze()
        $location_node = $stmt->getAttribute('startFilePos') !== null ? $stmt : $stmt->name;

        return $provider->getMethodCapabilities(
            $statements_analyzer,
            $declaring_method_id->fq_class_name,
            $declaring_method_id->method_name,
            $method_id->fq_class_name,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $location_node),
        );
    }

    /**
     * What a callee's writes to its own `$this` cost a caller that holds it as the receiver:
     * write-this-props when the receiver is the caller's `$this`, write-props otherwise, plus
     * write-globals when the receiver was reached from global state.
     *
     * @param CapabilitySet $capabilities
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function getCapabilitiesForReceiver(
        int $capabilities,
        bool $receiver_is_this,
        bool $receiver_from_global_state,
    ): int {
        // an impure callee may do anything, to the caller's `$this` as well
        if ($capabilities === Capabilities::ALL) {
            return $capabilities;
        }

        if (($capabilities & Capabilities::WRITE_THIS_PROPS) !== 0 && !$receiver_is_this) {
            // the callee's `$this` is not the caller's
            $capabilities = ($capabilities & ~Capabilities::WRITE_THIS_PROPS) | Capabilities::WRITE_PROPS;
        }

        if (($capabilities & Capabilities::WRITE_PROPS) !== 0 && $receiver_from_global_state) {
            // mutating an object reached from global state mutates global state
            $capabilities |= Capabilities::WRITE_GLOBALS;
        }

        return $capabilities;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function isFromGlobalState(StatementsAnalyzer $statements_analyzer, Expr $var): bool
    {
        $receiver_type = $statements_analyzer->node_data->getType($var);

        return $receiver_type !== null && $receiver_type->from_global_state;
    }

    /**
     * @param array<string, array<string, Union>> $class_template_params
     * @param bool $runs_on_mixin the method of a mixin runs on the object as the mixin, not through the __call() of
     *     the class using it (an interface has none): what it writes is forgotten, not typed as the mixin declares it
     * @param ?TGenericObject $receiver_type the receiver, whose template arguments the properties it writes take
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        ?string $lhs_var_id,
        string $cased_method_id,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $template_result = null,
        array $class_template_params = [],
        bool $runs_on_mixin = false,
        ?TGenericObject $receiver_type = null,
    ): void {
        if ($receiver_type !== null && strtolower($receiver_type->value) !== strtolower($class_storage->name)) {
            $receiver_type = null;
        }

        $result->analysed_receiver_classes[] = [$class_storage, $class_template_params, $receiver_type];

        [$callee_capabilities, $call_capabilities, $method_capabilities] = self::chargeCall(
            $statements_analyzer,
            $codebase,
            $context,
            $stmt,
            $lhs_var_id,
            'method ' . $cased_method_id,
            $method_id,
            $method_storage,
            $class_storage,
            $template_result,
            $class_template_params,
            false,
        );

        ReturnsThisAnalyzer::markCallReturningThis($codebase, $stmt, $method_id, $method_storage, $template_result);

        // whether the result may come from global state depends on what this call reads,
        // not on what it writes through its by-reference arguments
        $reads_globals = ($call_capabilities & Capabilities::READ_GLOBALS) !== 0;

        // a mutation-free method called with closures that are not is not mutation-free here
        $call_is_mutation_free = Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $call_capabilities);

        $args = $stmt->isFirstClassCallable() ? [] : $stmt->getArgs();

        if ($reads_globals) {
            $stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
        }

        GlobalStateAnalyzer::checkArguments(
            $statements_analyzer,
            $context,
            $args,
            $method_storage->params,
            $method_capabilities,
            ImpureMethodCall::class,
            'method ' . $cased_method_id,
        );

        self::memoize(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_id,
            $method_storage,
            $class_storage,
            $context,
            $config,
            $result,
            $call_is_mutation_free,
            $template_result,
            $receiver_type,
        );

        if (!$context->inside_unset
            && $method_storage->isMutationFree()
            && $call_is_mutation_free
        ) {
            if ($codebase->reportsUselessCode()
                && !$context->inside_conditional
                && !$context->inside_general_use
                && !$context->inside_throw
            ) {
                if (!$context->inside_assignment
                    && !$context->inside_call
                    && !$context->inside_return
                    && !$method_storage->throws
                    && !$method_storage->return_type?->isNever()
                    && !$method_storage->signature_return_type?->isNever()
                    && !self::isCalledForItsTemplatesEffects($method_storage)
                    && !AssertionsFromInheritanceResolver::hasAny($codebase, $method_storage, $class_storage)
                ) {
                    IssueBuffer::maybeAdd(
                        new UnusedMethodCall(
                            'The call to ' . $cased_method_id . (
                                // the #[NoDiscard] check reports the same text, so that both reports are one
                                $method_storage->no_discard
                                    ? ' is not used'
                                    : ' seems to have no effect, its result is not used'
                            ),
                            new CodeLocation($statements_analyzer, $stmt->name),
                            (string) $method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        if (NoDiscardAnalyzer::isDiscardReported(
            $context,
            $method_storage,
            $stmt->isFirstClassCallable(),
        )) {
            IssueBuffer::maybeAdd(
                new UnusedMethodCall(
                    'The call to ' . $cased_method_id . ' is not used',
                    new CodeLocation($statements_analyzer, $stmt->name),
                    (string) $method_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $static_property_mutations = ParamPropertyMutationResolver::getStaticPropertyMutations(
            $statements_analyzer,
            $method_storage,
        );

        if ($static_property_mutations !== []) {
            $context->resetMutatedStaticProperties(
                $static_property_mutations,
                $method_id->fq_class_name,
                $codebase->methods->getAppearingMethodId($method_id)->fq_class_name ?? $method_id->fq_class_name,
                $codebase,
            );
        }

        $this_property_mutations = ParamPropertyMutationResolver::getThisPropertyMutations(
            $statements_analyzer,
            $method_storage,
        ) ?? self::getBuiltinPropertyMutations($method_storage, $class_storage, $callee_capabilities);

        if (!$config->remember_property_assignments_after_call) {
            // a method that cannot write properties may still write static ones
            $context->removeMutableObjectVars(false, $method_capabilities);
        }

        if ($config->remember_property_assignments_after_call
            || !Capabilities::mayWriteProperties($method_capabilities)
        ) {
            self::forgetMemoizedCalls(
                $codebase,
                $context,
                $lhs_var_id,
                $method_storage,
                $class_storage,
                $this_property_mutations,
                $callee_capabilities,
            );

            // a builtin given `$this` changes what the methods return, not the properties user code declares
            unset($this_property_mutations[ParamPropertyMutationResolver::UNKNOWN_PROPERTY]);

            // nothing is known of the properties of a receiver without a var id
            if ($lhs_var_id !== null && $this_property_mutations !== null && $this_property_mutations !== []) {
                self::resetWrittenProperties(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    $context,
                    $result,
                    $lhs_var_id,
                    $method_storage,
                    $this_property_mutations,
                    ParamPropertyMutationResolver::getThisPropertyMutationsOfCalls(
                        $statements_analyzer,
                        $method_storage,
                    ),
                    $class_storage,
                    $class_template_params,
                    $receiver_type,
                    $runs_on_mixin,
                );
            }
        }

        if ($context->inside_conditional && $lhs_var_id !== null) {
            foreach ($this_property_mutations ?? [] as $name => $_) {
                $context->assigned_var_ids[$lhs_var_id . '->' . $name] ??= 0;
            }
        }

        CallAnalyzer::forgetArgumentPropertiesWrittenByCallee($statements_analyzer, $context, $method_storage, $args);
    }

    /**
     * Forgets what analyze() does of `$this`, for an instance method of an ancestor called on it as `parent::method()`
     * or `Ancestor::method()`
     *
     * @param ClassLikeStorage $class_storage the class of the caller
     */
    public static function forgetWhatAncestorMethodWrites(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\StaticCall $stmt,
        Codebase $codebase,
        Context $context,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
    ): void {
        $ancestor_storage = $codebase->classlike_storage_provider->get(
            $codebase->methods->getAppearingMethodId($method_id)->fq_class_name ?? $method_id->fq_class_name,
        );

        $this_property_mutations = ParamPropertyMutationResolver::getThisPropertyMutations(
            $statements_analyzer,
            $method_storage,
        ) ?? self::getBuiltinPropertyMutations($method_storage, $ancestor_storage, $method_storage->capabilities);

        self::forgetMemoizedCalls(
            $codebase,
            $context,
            '$this',
            $method_storage,
            $class_storage,
            $this_property_mutations,
            $method_storage->capabilities,
            false,
        );

        // the initialization pass follows the writes to the properties of `$this` itself
        if ($context->collect_initializations) {
            return;
        }

        // a builtin given `$this` changes what the methods return, not the properties user code declares
        unset($this_property_mutations[ParamPropertyMutationResolver::UNKNOWN_PROPERTY]);

        foreach ($this_property_mutations ?? [] as $path => $writes_last) {
            $name = explode('->', $path, 2)[0];

            // nothing is known of a property the caller does not declare, and a read of it is still undefined
            if ((!isset($class_storage->declaring_property_ids[$name])
                    && !isset($context->vars_in_scope['$this->' . $name]))
                || self::isPrivateToAncestor($codebase, $ancestor_storage, $class_storage, $name)
            ) {
                unset($this_property_mutations[$path]);

                continue;
            }

            if ($context->inside_conditional) {
                $context->assigned_var_ids['$this->' . $path] ??= 0;
            }

            // a read gives the type with the templates of the caller, which getDeclaredPropertyType() does not keep
            if (($class_storage->template_types ?? []) !== []
                && (self::getPropertyStorage($codebase, $class_storage, $name)?->type?->getTemplateTypes() ?? []) !== []
            ) {
                if ($writes_last && $path === $name) {
                    $context->forgetAssignedProperty('$this->' . $name);
                } else {
                    $context->forgetPropertyOfHeldObject('$this->' . $name);
                }

                unset($this_property_mutations[$path]);
            }
        }

        if ($this_property_mutations === null || $this_property_mutations === []) {
            return;
        }

        self::resetWrittenProperties(
            $statements_analyzer,
            $stmt,
            $codebase,
            $context,
            new AtomicMethodCallAnalysisResult(),
            '$this',
            $method_storage,
            $this_property_mutations,
            ParamPropertyMutationResolver::getThisPropertyMutationsOfCalls($statements_analyzer, $method_storage),
            $class_storage,
            [],
            null,
            false,
        );
    }

    /**
     * Whether the property a method of the ancestor writes is a private one of the ancestor or of a class it extends,
     * which the class does not see, and of which it may have another one of the same name
     *
     * @psalm-capabilities read-props
     */
    private static function isPrivateToAncestor(
        Codebase $codebase,
        ClassLikeStorage $ancestor_storage,
        ClassLikeStorage $class_storage,
        string $name,
    ): bool {
        foreach ([$ancestor_storage->name, ...$ancestor_storage->parent_classes] as $writing_class) {
            $writing_storage = $codebase->classlike_storage_provider->get($writing_class);

            if (isset($writing_storage->appearing_property_ids[$name])) {
                return $writing_storage->appearing_property_ids[$name]
                        !== ($class_storage->appearing_property_ids[$name] ?? null)
                    && self::getPropertyStorage($codebase, $writing_storage, $name)?->visibility
                        === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
            }
        }

        return false;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getPropertyStorage(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $name,
    ): ?PropertyStorage {
        $declaring_class = $class_storage->declaring_property_ids[$name] ?? null;

        return $declaring_class === null
            ? null
            : $codebase->classlike_storage_provider->get($declaring_class)->properties[$name] ?? null;
    }

    /**
     * What analyze() tells about the memoized calls, for the initialization pass, which reports no impurity and
     * follows the writes to the properties of `$this` itself
     *
     * @param array<string, array<string, Union>> $class_template_params
     */
    public static function analyzeMemoization(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        ?string $lhs_var_id,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        ?TemplateResult $template_result = null,
        array $class_template_params = [],
    ): void {
        $callee_capabilities = self::getCalleeCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $template_result,
            self::getProvidedCapabilities($statements_analyzer, $codebase, $stmt, $method_id, $context),
        );

        $method_capabilities = self::getReceiverCallCapabilities(
            $statements_analyzer,
            $stmt->var,
            $callee_capabilities,
        ) | self::getTemplateCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $template_result,
            $class_template_params,
        );

        self::memoize(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_id,
            $method_storage,
            $class_storage,
            $context,
            $config,
            $result,
            Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $method_capabilities),
            $template_result,
            null,
        );

        self::forgetMemoizedCalls(
            $codebase,
            $context,
            $lhs_var_id,
            $method_storage,
            $class_storage,
            ParamPropertyMutationResolver::getThisPropertyMutations($statements_analyzer, $method_storage)
                ?? self::getBuiltinPropertyMutations($method_storage, $class_storage, $callee_capabilities),
            $callee_capabilities,
        );
    }

    /**
     * @param CapabilitySet|null $provided_capabilities those a plugin gave for this call
     * @return CapabilitySet
     */
    private static function getCalleeCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodStorage $method_storage,
        ?TemplateResult $template_result,
        ?int $provided_capabilities,
    ): int {
        $callee_capabilities = $provided_capabilities
            ?? CallPurityResolver::getOwnCapabilities($codebase, $method_storage, $template_result);

        // what the method writes to the receiver after handing it over, which is not exclusively the caller's then
        return $callee_capabilities | ObjectHandOffAnalyzer::getWritesAfterHandOff(
            self::handsOverReceiver($statements_analyzer, $stmt->var, $method_storage),
            $callee_capabilities,
        );
    }

    /**
     * Records whether the call returns what the same call returned before
     */
    private static function memoize(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        Context $context,
        Config $config,
        AtomicMethodCallAnalysisResult $result,
        bool $call_is_mutation_free,
        ?TemplateResult $template_result,
        ?TGenericObject $receiver_type,
    ): void {
        if ($context->inside_unset) {
            return;
        }

        if (!$call_is_mutation_free || !$method_storage->isMutationFree()) {
            self::markUnmemoizable($stmt, $result);

            return;
        }

        if ($codebase->alter_code
            // a subclass may override the getter, or redeclare its property with a hook
            && !$method_storage->mutation_free_assumed
            && !UnusedAssignmentRemover::isCalledForAnEffect(
                $codebase,
                $method_storage,
                $class_storage,
                $stmt->getArgs(),
            )
        ) {
            $result->target_may_have_effect = false;
        }

        $containing_class_capabilities = $method_storage->containing_class_capabilities;

        // the storage of a trait's method is shared by the classes using it, and holds the trait's capabilities only,
        // so add those of the class using the trait, and of the receiver's class, which may extend it
        if ($method_storage->defining_fqcln !== null
            && $codebase->classlike_storage_provider->has($method_storage->defining_fqcln)
            && $codebase->classlike_storage_provider->get($method_storage->defining_fqcln)->is_trait
        ) {
            $containing_class_capabilities |= $class_storage->capabilities;

            $appearing_method_id = $codebase->methods->getAppearingMethodId(
                new MethodIdentifier($class_storage->name, $method_id->method_name),
            );

            if ($appearing_method_id !== null) {
                $containing_class_capabilities |= $codebase->classlike_storage_provider
                    ->get($appearing_method_id->fq_class_name)
                    ->capabilities;
            }
        }

        $class_is_mutation_free = Capabilities::allowsAnyOf(
            Capabilities::MUTATION_FREE,
            $containing_class_capabilities,
        );

        if ((!$method_storage->mutation_free_assumed
                || $method_storage->final
                || $method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE)
            && ($class_is_mutation_free || $config->remember_property_assignments_after_call)
        ) {
            if ($context->inside_conditional
                && !$method_storage->assertions
                && !$method_storage->if_true_assertions
                && !$result->has_unmemoizable_call
                && ExpressionIdentifier::getRememberedMethodCallArgumentsId($stmt, $context, $codebase) !== null
            ) {
                $stmt->setAttribute('memoizable', true);
            }

            $result->can_memoize = true;

            if (!$class_is_mutation_free
                || (self::getGetterPropertyName($codebase, $class_storage->name, $method_id->method_name) === null
                    && self::receiverMayHoldMutableObjects(
                        $statements_analyzer,
                        $class_storage,
                        $receiver_type,
                        $template_result,
                    ))
            ) {
                $result->memoized_result_has_mutations = true;
            }
        } else {
            self::markUnmemoizable($stmt, $result);
        }
    }

    /**
     * Whether the result of the method, of an object of an immutable class, may depend on what a mutable object it
     * holds has: a write to that object may then change it. A direct getter returns the same value all the same.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function resultMayReadMutableObjects(
        StatementsAnalyzer $statements_analyzer,
        Union $object_type,
        string $method_name,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();

        foreach ($object_type->getAtomicTypes() as $atomic) {
            // a template is what its bound is
            if ($atomic instanceof TTemplateParam) {
                if (self::resultMayReadMutableObjects($statements_analyzer, $atomic->as, $method_name)) {
                    return true;
                }

                continue;
            }

            if (!$atomic instanceof TNamedObject || !$codebase->classlike_storage_provider->has($atomic->value)) {
                continue;
            }

            $class_storage = $codebase->classlike_storage_provider->get($atomic->value);

            if ($class_storage->isMutationFree()
                && self::getGetterPropertyName($codebase, $class_storage->name, strtolower($method_name)) === null
                && self::objectMayHoldMutableObjects($statements_analyzer, $class_storage, $atomic)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * mayHoldMutableObjects() for the receiver of a call: a generic class without a receiver type has its templates as
     * the call infers them
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function receiverMayHoldMutableObjects(
        StatementsAnalyzer $statements_analyzer,
        ClassLikeStorage $class_storage,
        ?TGenericObject $receiver_type,
        ?TemplateResult $template_result,
    ): bool {
        if ($receiver_type === null && $class_storage->template_types !== null && $template_result !== null) {
            $visited = [];

            return self::mayHoldMutableObjects(
                $statements_analyzer->getCodebase(),
                $class_storage,
                $template_result,
                $visited,
            );
        }

        return self::objectMayHoldMutableObjects(
            $statements_analyzer,
            $class_storage,
            $receiver_type ?? new TNamedObject($class_storage->name),
        );
    }

    /**
     * mayHoldMutableObjects() for an object type, remembered while the statements are analysed
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function objectMayHoldMutableObjects(
        StatementsAnalyzer $statements_analyzer,
        ClassLikeStorage $class_storage,
        TNamedObject $object_type,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $visited = [];

        return $statements_analyzer->objects_holding_mutable_ones[strtolower($object_type->getId())]
            ??= self::mayHoldMutableObjects(
                $codebase,
                $class_storage,
                self::getTemplateResult($codebase, $class_storage, $object_type),
                $visited,
            );
    }

    /**
     * Whether a property of the object may hold a mutable object, whose state a method of an immutable class may read
     * and return: a write to that object changes what the method returns. A template of the class is what the
     * object type binds it to, else its bound
     *
     * @param array<string, true> $visited the instantiated types already walked: one holding a mutable object ends
     *      the walk, so those met again hold none, or are still being walked
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function mayHoldMutableObjects(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        TemplateResult $template_result,
        array &$visited,
    ): bool {
        if (self::propertiesMayHoldMutableObjects($codebase, $class_storage, $template_result, $visited)) {
            return true;
        }

        if ($class_storage->final) {
            return false;
        }

        // an object of an interface or of a class that is not final may be one of a class extending it
        foreach ($codebase->classlikes->getDescendants($class_storage->name) as $descendant) {
            if (self::isMutable($descendant)
                || self::propertiesMayHoldMutableObjects(
                    $codebase,
                    $descendant,
                    self::getTemplateResult($codebase, $descendant, new TNamedObject($descendant->name)),
                    $visited,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an object of the class itself may be changed: a DateTimeImmutable is not, though its stub only marks its
     * methods (those of a class extending it are checked as that class)
     *
     * @psalm-mutation-free
     */
    private static function isMutable(ClassLikeStorage $class_storage): bool
    {
        return !$class_storage->isMutationFree() && strtolower($class_storage->name) !== 'datetimeimmutable';
    }

    /**
     * Whether a property the class declares or inherits may hold a mutable object
     *
     * @param array<string, true> $visited
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function propertiesMayHoldMutableObjects(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        TemplateResult $template_result,
        array &$visited,
    ): bool {
        $property_ids = $class_storage->appearing_property_ids;

        // the private properties of a parent don't appear in the class
        foreach ($class_storage->parent_classes as $parent_class) {
            if ($codebase->classlike_storage_provider->has($parent_class)) {
                foreach ($codebase->classlike_storage_provider->get($parent_class)->properties as $name => $property) {
                    if ($property->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
                        $property_ids[] = $parent_class . '::$' . $name;
                    }
                }
            }
        }

        foreach ($property_ids as $property_id) {
            $property_storage = $codebase->properties->getStorage($property_id);

            if (!$property_storage->is_static
                && ($property_storage->type === null
                    || self::typeMayHoldMutableObjects(
                        $codebase,
                        TemplateInferredTypeReplacer::replace($property_storage->type, $template_result, $codebase),
                        $visited,
                    ))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The templates of the class bound to the type arguments of the object type, and those of its ancestors to what it
     * extends them with
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function getTemplateResult(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        TNamedObject $object_type,
    ): TemplateResult {
        $template_result = ClosedInheritanceToUnion::getTemplateResult($object_type, $codebase);

        foreach ($class_storage->template_extended_params ?? [] as $ancestor => $extended_params) {
            foreach ($extended_params as $template_name => $extended_type) {
                $extended_type = TemplateInferredTypeReplacer::replace($extended_type, $template_result, $codebase);
                $template_result->lower_bounds[$template_name][$ancestor] = [new TemplateBound($extended_type)];
            }
        }

        return $template_result;
    }

    /**
     * @param array<string, true> $visited
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function typeMayHoldMutableObjects(Codebase $codebase, Union $type, array &$visited): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNamedObject) {
                $type_id = strtolower($atomic->getId());

                if (isset($visited[$type_id])) {
                    continue;
                }

                $visited[$type_id] = true;

                if (!$codebase->classlike_storage_provider->has($atomic->value)) {
                    return true;
                }

                $storage = $codebase->classlike_storage_provider->get($atomic->value);

                if (!$storage->is_enum
                    && (self::isMutable($storage)
                        || self::mayHoldMutableObjects(
                            $codebase,
                            $storage,
                            self::getTemplateResult($codebase, $storage, $atomic),
                            $visited,
                        ))
                ) {
                    return true;
                }
            } elseif ($atomic instanceof TTemplateParam) {
                if (self::typeMayHoldMutableObjects($codebase, $atomic->as, $visited)) {
                    return true;
                }
            } elseif ($atomic instanceof TArray) {
                if (self::typeMayHoldMutableObjects($codebase, $atomic->type_params[1], $visited)) {
                    return true;
                }
            } elseif ($atomic instanceof TKeyedArray) {
                foreach ([...$atomic->properties, ...$atomic->fallback_params ?? []] as $item_type) {
                    if (self::typeMayHoldMutableObjects($codebase, $item_type, $visited)) {
                        return true;
                    }
                }
            } elseif ($atomic instanceof TObject
                || $atomic instanceof TIterable
                || $atomic instanceof TMixed
                || $atomic instanceof TCallable
            ) {
                // an iterable may be a Traversable object, and a callable may read the objects it holds
                return true;
            }
        }

        return false;
    }

    /**
     * One method that may return something else each time is enough for the call to do so, whatever the methods of the
     * other types of the receiver do
     */
    public static function markUnmemoizable(
        PhpParser\Node\Expr\MethodCall $stmt,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        $result->has_unmemoizable_call = true;

        if ($stmt->hasAttribute('memoizable')) {
            $stmt->setAttribute('memoizable', false);
        }
    }

    /**
     * Forgets what the methods of an object returned before a call that may have changed it
     *
     * @param array<string, bool>|null $this_property_mutations
     * @param CapabilitySet $callee_capabilities
     * @param bool $runs_override whether an override of the method may run, unlike for `parent::method()`
     */
    private static function forgetMemoizedCalls(
        Codebase $codebase,
        Context $context,
        ?string $lhs_var_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        ?array $this_property_mutations,
        int $callee_capabilities,
        bool $runs_override = true,
    ): void {
        // an override may do anything
        $writes_only_this_properties = $method_storage->writes_only_this_properties
            && !($runs_override && $method_storage->overridden_downstream);

        if ($this_property_mutations !== null && $this_property_mutations !== []) {
            // Even a fresh receiver can change: the capabilities charged to the caller
            // may be NONE while the callee still writes its own properties.
            $context->removeMutableObjectVars(
                true,
                preserved_methods: $writes_only_this_properties
                    ? self::getUnaffectedPropertyGetters(
                        $context,
                        $codebase,
                        $lhs_var_id,
                        $class_storage,
                        $this_property_mutations,
                    )
                    : [],
            );

            return;
        }

        if ((Capabilities::mayWriteProperties($callee_capabilities)
                // a body writing nothing but its local variables
                && !$writes_only_this_properties)
            || self::isCalledForItsTemplatesEffects($method_storage)
        ) {
            // the method may write properties, but not which ones (a stub, a body writing `$this`
            // by reference, or a method that may do anything), or moves engine state (the position
            // of an iterator): what its receiver's methods returned before may have changed, even
            // when the receiver is fresh and the caller is not charged
            $context->removeMutableObjectVars(true);
        }
    }

    /**
     * A builtin has no body telling which properties of its receiver it writes: one that may write them may write
     * any, as the engine does those of an XMLReader when it reads
     *
     * @param CapabilitySet $callee_capabilities
     * @return ?array<string, true>
     * @psalm-mutation-free
     */
    private static function getBuiltinPropertyMutations(
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        int $callee_capabilities,
    ): ?array {
        if (!$method_storage->builtin
            || $method_storage->is_static
            || ($callee_capabilities & Capabilities::WRITE_THIS_PROPS) === 0
        ) {
            return null;
        }

        $mutations = [];

        foreach ($class_storage->declaring_property_ids as $name => $_) {
            $mutations[$name] = true;
        }

        return $mutations;
    }

    /**
     * Resets what is known of the properties of the receiver the method writes, and of what they hold
     *
     * @param array<string, bool> $this_property_mutations
     * @param array<string, bool> $mutations_of_calls those of them that calls the method makes write: what these write
     *                                                of an object passed whole is not recorded
     * @param array<string, array<string, Union>> $class_template_params
     */
    private static function resetWrittenProperties(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Codebase $codebase,
        Context $context,
        AtomicMethodCallAnalysisResult $result,
        string $lhs_var_id,
        MethodStorage $method_storage,
        array $this_property_mutations,
        array $mutations_of_calls,
        ClassLikeStorage $class_storage,
        array $class_template_params,
        ?TGenericObject $receiver_type,
        bool $runs_on_mixin,
    ): void {
        $item_mutations_of_calls = [];

        foreach ($this_property_mutations as $path => $writes_last) {
            [$name, $sub_path] = explode('->', $path, 2) + [1 => null];

            if ($sub_path !== null) {
                unset($this_property_mutations[$path]);
                $this_property_mutations[$name] ??= false;
                $item_mutations_of_calls[$name][$sub_path] = $writes_last;
            }
        }

        foreach ($this_property_mutations as $name => $writes_property) {
            $mutation_var_id = $lhs_var_id . '->' . $name;

            if ($runs_on_mixin) {
                $context->forgetAssignedProperty($mutation_var_id);
                $result->properties_to_read_again[$mutation_var_id] = true;

                continue;
            }

            $is_hidden = self::isPropertyHidden(
                $statements_analyzer,
                $stmt,
                $context,
                $lhs_var_id,
                $class_storage,
                $name,
            );

            if ($is_hidden && !isset($class_storage->pseudo_property_get_types['$' . $name])) {
                // a read here doesn't reach what the method writes: it is analysed as a read from here, which calls
                // `__get()` or reports the property it can't access
                $context->forgetAssignedProperty($mutation_var_id);
                $result->properties_to_read_again[$mutation_var_id] = true;

                continue;
            }

            $item_mutations = $method_storage->this_property_item_mutations[$name] ?? [];

            foreach ($item_mutations_of_calls[$name] ?? [] as $sub_path => $writes_last) {
                $item_mutations[$sub_path] = $writes_last || ($item_mutations[$sub_path] ?? false);
            }

            if (!$writes_property
                && $item_mutations
                && !isset($item_mutations[''])
                && !isset($mutations_of_calls[$name])
            ) {
                // for another type of the receiver, the call left the property holding another object
                if (isset($result->property_types_after_call[$mutation_var_id])) {
                    $context->forgetPropertyDescendents($mutation_var_id);

                    continue;
                }

                // only properties of the object the property holds are written: it still holds that object
                $declared_type = self::getDeclaredPropertyType(
                    $codebase,
                    $class_storage,
                    $name,
                    $class_template_params,
                    $receiver_type,
                    $is_hidden,
                );

                foreach ($item_mutations as $sub_path => $writes_last) {
                    self::resetPropertyOfHeldObject(
                        $codebase,
                        $context,
                        $mutation_var_id,
                        $declared_type,
                        explode('->', $sub_path),
                        $writes_last,
                    );
                }

                continue;
            }

            // the call is analysed once for each type of a receiver of several
            if (!array_key_exists($mutation_var_id, $result->property_types_before_call)) {
                $result->property_types_before_call[$mutation_var_id]
                    = $context->vars_in_scope[$mutation_var_id] ?? null;
            }

            $existing_type = $result->property_types_before_call[$mutation_var_id];

            $context->forgetPropertyDescendents($mutation_var_id);

            $this_property_didnt_exist = $lhs_var_id === '$this'
                && isset($context->vars_in_scope[$mutation_var_id])
                && !isset($class_storage->declaring_property_ids[$name]);

            if ($this_property_didnt_exist) {
                unset($context->vars_in_scope[$mutation_var_id]);
            } elseif (!$writes_property && $existing_type !== null && $existing_type->isObjectType()) {
                // writing items or properties of an object leaves the property holding the same object
                self::setPropertyTypeAfterCall($context, $result, $mutation_var_id, $existing_type);
            } else {
                $new_type = self::getDeclaredPropertyType(
                    $codebase,
                    $class_storage,
                    $name,
                    $class_template_params,
                    $receiver_type,
                    $is_hidden,
                ) ?? Type::getMixed();

                if (!$writes_property && $existing_type !== null) {
                    $new_type = self::getTypeAfterItemWrites($codebase, $existing_type, $new_type);
                }

                self::setPropertyTypeAfterCall($context, $result, $mutation_var_id, $new_type);
                $context->possibly_assigned_var_ids[$mutation_var_id] = true;
            }
        }
    }

    /**
     * Of a receiver of several types, the property may hold what the call leaves it for any of them
     */
    private static function setPropertyTypeAfterCall(
        Context $context,
        AtomicMethodCallAnalysisResult $result,
        string $property_id,
        Union $type,
    ): void {
        if (isset($result->property_types_after_call[$property_id])) {
            $type = Type::combineUnionTypes($result->property_types_after_call[$property_id], $type);
        }

        // what it held may still be there, as the data flow of taint analysis sees it
        if (isset($context->vars_in_scope[$property_id])) {
            $type = $type->addParentNodes($context->vars_in_scope[$property_id]->parent_nodes);
        }

        $result->property_types_after_call[$property_id] = $type;
        $result->property_writer_counts[$property_id] = ($result->property_writer_counts[$property_id] ?? 0) + 1;
        $context->vars_in_scope[$property_id] = $type;
    }

    /**
     * Of a receiver of several types, a property the method of some of them does not write keeps what it held
     */
    public static function keepPropertiesNotWrittenForEveryReceiverType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Codebase $codebase,
        Context $context,
        AtomicMethodCallAnalysisResult $result,
    ): void {
        foreach ($result->property_types_after_call as $property_id => $type) {
            // the call writes it for another type of the receiver too, which only forgets it: what it held before the
            // call may be gone
            if (isset($result->properties_to_read_again[$property_id])) {
                continue;
            }

            if ($result->property_writer_counts[$property_id] >= count($result->analysed_receiver_classes)) {
                continue;
            }

            $type_before_call = $result->property_types_before_call[$property_id] ?? null;

            if ($type_before_call !== null) {
                $context->vars_in_scope[$property_id] = Type::combineUnionTypes($type, $type_before_call);

                continue;
            }

            // what it held is what any of the receiver types declares it to hold
            $lhs_var_id = substr($property_id, 0, (int) strrpos($property_id, '->'));
            $name = substr($property_id, strlen($lhs_var_id) + 2);

            foreach ($result->analysed_receiver_classes as [$class_storage, $template_params, $receiver_type]) {
                $declared_type = self::getDeclaredPropertyType(
                    $codebase,
                    $class_storage,
                    $name,
                    $template_params,
                    $receiver_type,
                    self::isPropertyHidden($statements_analyzer, $stmt, $context, $lhs_var_id, $class_storage, $name),
                );

                if ($declared_type === null) {
                    unset($context->vars_in_scope[$property_id]);

                    continue 2;
                }

                $type = Type::combineUnionTypes($type, $declared_type);
            }

            $context->vars_in_scope[$property_id] = $type;
        }
    }

    /**
     * Whether the receiver has a property of that name that the code of the current class doesn't see, so a read there
     * calls `__get()`, or reports the property it can't access. A private property of a parent class is seen only by
     * the code of that class
     */
    private static function isPropertyHidden(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        string $lhs_var_id,
        ClassLikeStorage $class_storage,
        string $name,
    ): bool {
        if (!isset($class_storage->declaring_property_ids[$name])) {
            $parent_storage = self::getParentDeclaringProperty(
                $statements_analyzer->getCodebase(),
                $class_storage,
                $name,
            );

            return $parent_storage !== null
                && ($context->self === null || strtolower($context->self) !== strtolower($parent_storage->name));
        }

        return PropertyAccessAnalyzer::isInaccessibleFromOutside(
            $statements_analyzer,
            $stmt,
            $context,
            $class_storage->name . '::$' . $name,
            $class_storage->name,
            $lhs_var_id,
            false,
        );
    }

    /**
     * The parent class that declares a private property of that name, there or in a trait it uses, which the receiver
     * doesn't have
     *
     * @psalm-capabilities read-props
     */
    private static function getParentDeclaringProperty(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $name,
    ): ?ClassLikeStorage {
        foreach ($class_storage->parent_classes as $parent_class) {
            if (!$codebase->classlike_storage_provider->has($parent_class)) {
                continue;
            }

            $parent_storage = $codebase->classlike_storage_provider->get($parent_class);

            if (isset($parent_storage->declaring_property_ids[$name])) {
                return $parent_storage;
            }
        }

        return null;
    }

    /**
     * The type a property of the receiver is declared to hold, with the template types of the receiver (`T` of a
     * `Box<int>` is `int`), as a read in the code of the current class gives it
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @param bool $is_hidden whether the code of the current class doesn't see the property (`isPropertyHidden()`)
     */
    private static function getDeclaredPropertyType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $name,
        array $class_template_params,
        ?TGenericObject $receiver_type,
        bool $is_hidden,
    ): ?Union {
        if (!$is_hidden && $receiver_type !== null) {
            $property_id = $class_storage->name . '::$' . $name;
            $declaring_class = $codebase->properties->getDeclaringClassForProperty($property_id, true);
            $declaring_class_storage = $declaring_class !== null
                ? $codebase->classlike_storage_provider->get($declaring_class)
                : null;
            $property_type = $declaring_class_storage->properties[$name]->type ?? null;

            // as a read of the property gives it, with the template arguments of the receiver
            if ($declaring_class_storage !== null && $property_type !== null) {
                return AtomicPropertyFetchAnalyzer::localizePropertyType(
                    $codebase,
                    AtomicPropertyFetchAnalyzer::expandSelfAndStatic(
                        $codebase,
                        $property_type,
                        $declaring_class_storage,
                        $property_id,
                        $receiver_type,
                        $class_storage->final,
                    ),
                    $receiver_type,
                    $class_storage,
                    $declaring_class_storage,
                    false,
                );
            }
        }

        $declared_type = null;

        if (!$is_hidden) {
            $declared_type = AssignmentAnalyzer::getExpandedPropertyType(
                $codebase,
                $class_storage->name,
                $name,
                $class_storage,
            );

            $parent_storage = $declared_type === null && !isset($class_storage->declaring_property_ids[$name])
                ? self::getParentDeclaringProperty($codebase, $class_storage, $name)
                : null;

            if ($parent_storage !== null) {
                // a private property of a parent class, which a method of the parent class writes, read by the code of
                // that class
                $declared_type = AssignmentAnalyzer::getExpandedPropertyType(
                    $codebase,
                    $parent_storage->name,
                    $name,
                    $parent_storage,
                );

                // the template types of the parent class are not those of the receiver
                return $declared_type?->hasTemplate() ? null : $declared_type;
            }
        }

        if ($declared_type === null
            && ($is_hidden || !isset($class_storage->declaring_property_ids[$name]))
            && isset($class_storage->pseudo_property_get_types['$' . $name])
        ) {
            // a property of `@property` or `@property-read`, written through `__set`, or one the code here reads
            // through `__get()` as it doesn't see the property: a read gives the type the docblock declares
            $declared_type = TypeExpander::expandUnion(
                $codebase,
                $class_storage->pseudo_property_get_types['$' . $name],
                $class_storage->name,
                $class_storage->name,
                $class_storage->parent_class,
            );
        }

        if ($declared_type === null || !$class_template_params) {
            return $declared_type;
        }

        return TemplateInferredTypeReplacer::replace(
            $declared_type,
            new TemplateResult([], $class_template_params),
            $codebase,
        );
    }

    /**
     * What a property may hold after a call writing only items or properties of what it holds: what it is declared
     * to hold, of the kinds it was known to hold, as writing items of null or false makes it an array
     */
    public static function getTypeAfterItemWrites(
        Codebase $codebase,
        Union $type_before,
        Union $declared_type,
    ): Union {
        if ($type_before->hasMixed() || $type_before->hasTemplate()) {
            return $declared_type;
        }

        $may_become_array = $type_before->isNullable() || $type_before->isFalsable() || $type_before->hasBool();
        $kept_types = [];

        foreach ($declared_type->getAtomicTypes() as $declared_atomic) {
            if (($may_become_array
                    && ($declared_atomic instanceof TArray
                        || $declared_atomic instanceof TKeyedArray
                        || $declared_atomic instanceof TIterable))
                || UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    $type_before,
                    new Union([$declared_atomic]),
                )
            ) {
                $kept_types[] = $declared_atomic;
            }
        }

        return $kept_types !== [] ? new Union($kept_types) : $declared_type;
    }

    /**
     * The memoized results a call of the method through the callable array `[$object, 'method']` cannot change, as
     * a call `$object->method()` keeps them (see getUnaffectedPropertyGetters()): none when the object isn't
     * written in the array or isn't of a single class
     *
     * @return array<string, true>
     */
    public static function getMemoizedResultsKeptByCallableCall(
        Context $context,
        Codebase $codebase,
        Atomic $callable,
        Expr $function_name,
        MethodStorage $method_storage,
    ): array {
        $object_type = $callable instanceof TKeyedArray
            && isset($callable->properties[0])
            && $callable->properties[0]->isSingleAtomic()
                ? $callable->properties[0]->getSingleAtomic()
                : null;

        $receiver_id = $function_name instanceof Expr\Array_
            && isset($function_name->items[0])
            && !$function_name->items[0]->unpack
                ? ExpressionIdentifier::getExtendedVarId($function_name->items[0]->value, null)
                : null;

        if ($method_storage->this_property_mutations === null
            || $method_storage->this_property_mutations === []
            || !$method_storage->writes_only_this_properties
            || $method_storage->overridden_downstream
            || !$object_type instanceof TNamedObject
            || $receiver_id === null
            || !$codebase->classlike_storage_provider->has($object_type->value)
        ) {
            return [];
        }

        return self::getUnaffectedPropertyGetters(
            $context,
            $codebase,
            $receiver_id,
            $codebase->classlike_storage_provider->get($object_type->value),
            $method_storage->this_property_mutations,
        );
    }

    /**
     * What calling a closure created in this scope forgets of the memoized results, as the calls and writes of its
     * body would where it is called: calling a named function forgets nothing, writing a property of `$this` or
     * calling a method of `$this` that writes only those forgets what such a method call does (see analyze()). Null
     * when its body may do anything else.
     *
     * @return array{CapabilitySet, array<string, true>}|null the capabilities to forget for, and the results kept
     */
    public static function getMemoizedResultsKeptByClosureCall(
        Context $context,
        Codebase $codebase,
        FunctionStorage $closure_storage,
    ): ?array {
        if (!$closure_storage->writes_only_this_properties) {
            return null;
        }

        $written_properties = $closure_storage->this_property_mutations ?? [];

        if ($closure_storage->this_method_calls !== []) {
            if ($context->self === null || !isset($context->vars_in_scope['$this'])) {
                return null;
            }

            foreach ($closure_storage->this_method_calls as $method_name => $_) {
                $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                    new MethodIdentifier($context->self, $method_name),
                );

                if ($declaring_method_id === null) {
                    return null;
                }

                $method_storage = $codebase->methods->getStorage($declaring_method_id);

                if (!$method_storage->writes_only_this_properties || $method_storage->overridden_downstream) {
                    return null;
                }

                $written_properties += $method_storage->this_property_mutations ?? [];
            }
        }

        if ($written_properties === []) {
            return [Capabilities::NONE, []];
        }

        if ($context->self === null || !$codebase->classlike_storage_provider->has($context->self)) {
            return null;
        }

        return [
            Capabilities::WRITE_PROPS,
            self::getUnaffectedPropertyGetters(
                $context,
                $codebase,
                '$this',
                $codebase->classlike_storage_provider->get($context->self),
                $written_properties,
            ),
        ];
    }

    /**
     * The memoized results of direct getters (`return $this->prop;`, see PropertyStorage::$getter_method) that a
     * call writing only the properties of its receiver cannot change. Such a result is the property it returns, and
     * is kept like what is known of a property of another object, unless
     * - the getter is called on the receiver of the call or on what it holds (the call may write anything there,
     *   through the other methods of the receiver it calls),
     * - the getter returns a property of the name of one the call writes (the two objects may be the same),
     * - the result may be the value of a property the call writes (the two properties may be bound by reference:
     *   a value they share is of the native types of both),
     * - writing or reading the properties may run code (a hook, `__set` or `__get` when the property was unset),
     * - the getter may be overridden.
     *
     * @param array<string, bool> $written_properties
     * @return array<string, true>
     */
    private static function getUnaffectedPropertyGetters(
        Context $context,
        Codebase $codebase,
        ?string $receiver_id,
        ClassLikeStorage $receiver_class,
        array $written_properties,
    ): array {
        if ($receiver_id === null || isset($receiver_class->declaring_method_ids['__set'])) {
            return [];
        }

        $written_types = [];

        foreach ($written_properties as $name => $_) {
            $property = self::getPlainProperty($codebase, $receiver_class, $name);

            if ($property === null) {
                return [];
            }

            $written_types[] = $property->signature_type ?? Type::getMixed();
        }

        $preserved = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            // the result of a call without arguments on a receiver that is not itself the result of a call
            if (!$type->has_mutations || preg_match('/^([^(]+)->(\w+)\(\)$/D', $var_id, $parts) !== 1) {
                continue;
            }

            [, $getter_receiver_id, $getter_name] = $parts;

            if ($getter_receiver_id === $receiver_id
                || str_starts_with($getter_receiver_id, $receiver_id . '->')
                || str_starts_with($getter_receiver_id, $receiver_id . '[')
                || !isset($context->vars_in_scope[$getter_receiver_id])
            ) {
                continue;
            }

            $getter_name = strtolower($getter_name);

            foreach ($context->vars_in_scope[$getter_receiver_id]->getAtomicTypes() as $atomic) {
                $property_name = $atomic instanceof TNamedObject && $atomic->getIntersectionTypes() === []
                    ? self::getGetterPropertyName($codebase, $atomic->value, $getter_name)
                    : null;

                if ($property_name === null || isset($written_properties[$property_name])) {
                    continue 2;
                }
            }

            foreach ($written_types as $written_type) {
                if (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $type, $written_type)) {
                    continue 2;
                }
            }

            $preserved[$var_id] = true;
        }

        return $preserved;
    }

    /**
     * Resets what is known of a property of an object a property holds (`$a->p->q`, $path being `['q']`) after a
     * call assigned it ($assigned) or wrote items or properties of what it holds. Where writing a property on the way
     * may run code, which may write any property of its object, all that is known of that object is forgotten
     *
     * @param ?Union $declared_type what the property is declared to hold
     * @param non-empty-list<string> $path
     */
    private static function resetPropertyOfHeldObject(
        Codebase $codebase,
        Context $context,
        string $property_id,
        ?Union $declared_type,
        array $path,
        bool $assigned,
    ): void {
        foreach ($path as $name) {
            $declared_type = self::getDeclaredPlainPropertyType(
                $codebase,
                $context->vars_in_scope[$property_id] ?? $declared_type,
                $name,
            );

            if ($declared_type === null) {
                $context->forgetPropertyOfHeldObject($property_id);

                if (isset($context->vars_in_scope[$property_id])) {
                    $context->vars_in_scope[$property_id] = CallAnalyzer::replacePropertyInCreationShape(
                        $codebase,
                        $context->vars_in_scope[$property_id],
                        $name,
                    );
                }

                return;
            }

            $property_id .= '->' . $name;
        }

        $context->forgetPropertyDescendents($property_id);

        $type_before = $context->vars_in_scope[$property_id] ?? null;

        if (!$assigned && $type_before !== null) {
            if ($type_before->isObjectType()) {
                // writing items or properties of an object leaves the property holding the same object
                return;
            }

            $declared_type = self::getTypeAfterItemWrites($codebase, $type_before, $declared_type);
        }

        // assigned rather than forgotten, so that it holds this type after the branches of a condition too; what it
        // held may still be there, as the data flow of taint analysis sees it
        $context->vars_in_scope[$property_id] = $type_before !== null
            ? $declared_type->addParentNodes($type_before->parent_nodes)
            : $declared_type;
        $context->possibly_assigned_var_ids[$property_id] = true;
    }

    /**
     * What a property of the objects a property is known to hold is declared to hold, if writing it cannot run code
     */
    private static function getDeclaredPlainPropertyType(
        Codebase $codebase,
        ?Union $object_type,
        string $name,
    ): ?Union {
        if ($object_type === null) {
            return null;
        }

        $declared_type = null;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            // a property of null cannot be written
            if ($atomic instanceof TNull) {
                continue;
            }

            if (!$atomic instanceof TNamedObject
                || $atomic instanceof TGenericObject
                || $atomic->getIntersectionTypes() !== []
                || !$codebase->classlike_storage_provider->has($atomic->value)
            ) {
                return null;
            }

            $class_storage = $codebase->classlike_storage_provider->get($atomic->value);

            // as for a write of the caller, a hook a subclass may add is not considered
            if (isset($class_storage->declaring_method_ids['__set'])
                || self::getPlainProperty($codebase, $class_storage, $name, false) === null
            ) {
                return null;
            }

            $property_type = AssignmentAnalyzer::getExpandedPropertyType(
                $codebase,
                $class_storage->name,
                $name,
                $class_storage,
            );

            if ($property_type === null) {
                return null;
            }

            $declared_type = $declared_type === null
                ? $property_type
                : Type::combineUnionTypes($declared_type, $property_type);
        }

        return $declared_type;
    }

    /**
     * A declared property of the objects of this class whose reads and writes cannot run code
     *
     * @param bool $in_subclasses also in those of its subclasses, which may redeclare it with a hook
     * @psalm-capabilities read-props
     */
    private static function getPlainProperty(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $name,
        bool $in_subclasses = true,
    ): ?PropertyStorage {
        $declaring_class = $class_storage->declaring_property_ids[$name] ?? null;
        $property = $declaring_class !== null && $codebase->classlike_storage_provider->has($declaring_class)
            ? $codebase->classlike_storage_provider->get($declaring_class)->properties[$name] ?? null
            : null;

        if ($property === null
            || $property->hook_get !== null
            || $property->hook_set !== null
            || ($in_subclasses
                && !$class_storage->final
                && $property->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                && $codebase->analysis_php_version_id >= 8_04_00
                && self::isRedeclaredWithAHook($codebase, $class_storage->name, $name))
        ) {
            return null;
        }

        return $property;
    }

    /**
     * Whether a subclass redeclares the property with a hook
     *
     * @psalm-capabilities read-props
     */
    private static function isRedeclaredWithAHook(Codebase $codebase, string $fq_class_name, string $name): bool
    {
        foreach ($codebase->classlikes->getDescendants($fq_class_name) as $descendant) {
            $property = $descendant->properties[$name] ?? null;

            if ($property !== null && ($property->hook_get !== null || $property->hook_set !== null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The property a method returns, if it is a direct getter (see MethodStorage::$getter_of_property)
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function getGetterPropertyName(
        Codebase $codebase,
        string $fq_class_name,
        string $method_name,
    ): ?string {
        if (!$codebase->classlike_storage_provider->has($fq_class_name)) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $declaring_method_id = $codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($fq_class_name, $method_name),
        );

        if (isset($class_storage->declaring_method_ids['__get'])
            || $declaring_method_id === null
            || !$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)
            || $codebase->methods->getStorage($declaring_method_id)->overridden_downstream
        ) {
            return null;
        }

        $name = $codebase->methods->getStorage($declaring_method_id)->getter_of_property;

        // the property read is that of the class of the object, which may redeclare it
        return $name !== null && self::getPlainProperty($codebase, $class_storage, $name) !== null ? $name : null;
    }

    /**
     * The capabilities the purity templates of the call are bound to
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @return CapabilitySet
     */
    private static function getTemplateCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodStorage $method_storage,
        ?TemplateResult $template_result,
        array $class_template_params,
    ): int {
        return CallPurityResolver::getCallCapabilities(
            $statements_analyzer,
            $codebase,
            $method_storage,
            Capabilities::NONE,
            $template_result,
            $class_template_params,
            ReturnsThisAnalyzer::isReceiverThis($stmt->var),
            self::isFromGlobalState($statements_analyzer, $stmt->var),
            $stmt->isFirstClassCallable() ? [] : $stmt->getArgs(),
        );
    }

    /**
     * The capabilities the purity templates of the call are bound to, without what depends on a
     * purity argument of a receiver found in a parameter: the parameter's `_` would charge it to
     * the callers, so it is left out of the inferred purity.
     *
     * @param array<string, array<string, Union>> $class_template_params
     * @param CapabilitySet $template_capabilities
     * @return CapabilitySet
     */
    private static function getInferredTemplateCapabilities(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        ?TemplateResult $template_result,
        array $class_template_params,
        int $template_capabilities,
    ): int {
        if ($method_storage->purity_from_templates === []) {
            return $template_capabilities;
        }

        $marked_class_template_params = PurityWildcardInference::markReceiverTemplates(
            $statements_analyzer,
            $codebase,
            $stmt->var,
            $class_storage->name,
            $class_template_params,
        );

        if ($marked_class_template_params === null) {
            return $template_capabilities;
        }

        return self::getTemplateCapabilities(
            $statements_analyzer,
            $codebase,
            $stmt,
            $method_storage,
            $template_result,
            $marked_class_template_params,
        );
    }

    /**
     * A void method whose purity comes from purity templates (`Iterator::next()`) is called for the
     * effects of what they are bound to, or of its own engine state (the cursor of an iterator):
     * its call is not unused even when they turn out to be none. So are the builtin methods that run
     * a fiber or a generator on and return what it hands back (`Fiber::resume()`, `Generator::send()`).
     *
     * @psalm-mutation-free
     */
    public static function isCalledForItsTemplatesEffects(MethodStorage $method_storage): bool
    {
        return $method_storage->purity_from_templates !== []
            && ($method_storage->return_type?->isVoid() === true
                || $method_storage->signature_return_type?->isVoid() === true
                || isset(self::ENGINE_STATE_MOVERS[
                    strtolower($method_storage->defining_fqcln . '::' . (string) $method_storage->cased_name)
                ]));
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use Closure;
use PhpParser;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\NodeCleanerVisitor;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\NoValue;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\RedundantCast;
use Psalm\Issue\RedundantCastGivenDocblockType;
use Psalm\Issue\RedundantCondition;
use Psalm\Issue\RedundantConditionGivenDocblockType;
use Psalm\Issue\RedundantFlag;
use Psalm\Issue\RedundantFunctionCall;
use Psalm\Issue\RedundantFunctionCallGivenDocblockType;
use Psalm\Issue\RedundantIdentityWithTrue;
use Psalm\Issue\RedundantNullsafeOperator;
use Psalm\Issue\RedundantPropertyInitializationCheck;
use Psalm\Issue\TypeDoesNotContainNull;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\Issue\UnevaluatedCode;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_pop;
use function strtolower;

/**
 * The assertions of a call on one of several receiver types (`$a_or_b->check()`, `$a_or_b_class::check()`): each
 * receiver type asserts what it asserts on the variables as they were before the call, not after the assertions of
 * the others, and after the call the variables hold what they hold after the assertions of any of them.
 *
 * A closure given to the call, or held by an array literal given to it, is analysed for each receiver type too, with
 * the parameter types that one gives it: a condition, a cast or a call in it is only redundant if it is for each
 * receiver type.
 *
 * The callables a call may run (`$closure_or_invokable(...)`) are its receiver types. One whose params are unknown
 * gives the closure the parameter types it declares.
 *
 * @internal
 */
final class UnionReceiverAssertions
{
    private ?Context $receiver_context = null;

    /** @var array<string, true> */
    private array $receiver_asserted_var_ids = [];

    /**
     * What the assertions of each receiver type made of the variables they changed, null for those they removed
     *
     * @var list<array<string, ?Union>>
     */
    private array $asserted_types = [];

    /** @var list<CodeIssue> */
    private array $redundant_condition_issues = [];

    /**
     * For each receiver type the closures were analysed for, the issues that only hold if they do for all of them
     *
     * @var list<array<string, list<CodeIssue>>>
     */
    private array $closure_issues = [];

    /** @var list<PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction> */
    private array $closures = [];

    private bool $is_new_receiver = true;

    /** The variables of the callables a call may run (`$closure_or_invokable(...)`) */
    private ?CallTargetsVars $callees_vars = null;

    private bool $has_last_callee = false;

    private bool $is_trial = false;

    /**
     * The issues in the closures given to a callee whose call is tried, that a single callee is enough to raise
     *
     * @var list<CodeIssue>
     */
    private array $trial_closure_issues = [];

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly MethodCall|StaticCall|FuncCall $call,
        private readonly ?self $previous,
    ) {
        foreach ($call->isFirstClassCallable() ? [] : $call->getArgs() as $arg) {
            $this->closures = [...$this->closures, ...self::getClosures($arg->value)];
        }
    }

    /**
     * The closure an expression is, or those an array literal holds at any depth
     *
     * @return list<PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction>
     * @psalm-mutation-free
     */
    private static function getClosures(PhpParser\Node\Expr $expr): array
    {
        if ($expr instanceof PhpParser\Node\Expr\Closure || $expr instanceof PhpParser\Node\Expr\ArrowFunction) {
            return [$expr];
        }

        $closures = [];

        if ($expr instanceof PhpParser\Node\Expr\Array_) {
            foreach ($expr->items as $item) {
                $closures = [...$closures, ...self::getClosures($item->value)];
            }
        }

        return $closures;
    }

    public static function startCall(
        MethodCall|StaticCall|FuncCall $call,
        Context $context,
        int $receiver_count,
        bool $has_several_bounds = false,
    ): ?self {
        if ($receiver_count < 2 && !$has_several_bounds) {
            return null;
        }

        $receiver_assertions = new self($call, $context->union_receiver_assertions);

        if ($call instanceof FuncCall) {
            $receiver_assertions->callees_vars = CallTargetsVars::startCall($context, 2);
        }

        $context->union_receiver_assertions = $receiver_assertions;

        return $receiver_assertions;
    }

    /**
     * Whether the method is looked up in several types: those of the union that bounds a template
     *
     * @psalm-pure
     */
    public static function hasSeveralBounds(Atomic $receiver_type): bool
    {
        while ($receiver_type instanceof TTemplateParam) {
            if (!$receiver_type->as->isSingleAtomic()) {
                return true;
            }

            $receiver_type = $receiver_type->as->getSingleAtomic();
        }

        return false;
    }

    /**
     * The assertions of the call to the current receiver type, when the call has several
     *
     * @psalm-mutation-free
     */
    public static function forCall(PhpParser\Node\Expr $call, Context $context): ?self
    {
        $receiver_assertions = $context->union_receiver_assertions;

        return $receiver_assertions !== null && $receiver_assertions->call === $call ? $receiver_assertions : null;
    }

    /**
     * The call on one of several receiver types whose arguments are $args, if they hold a closure
     *
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    public static function forArguments(array $args, Context $context): ?self
    {
        $receiver_assertions = $context->union_receiver_assertions;

        return $receiver_assertions !== null
            && $receiver_assertions->closures !== []
            && $receiver_assertions->call->getArgs() === $args
            ? $receiver_assertions
            : null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function startReceiver(): void
    {
        $this->receiver_context = null;
        $this->receiver_asserted_var_ids = [];
        $this->startReceiverBound();
    }

    /**
     * Starts the call on one of the types of the union that bounds a template receiver
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function startReceiverBound(): void
    {
        $this->is_new_receiver = true;
    }

    /**
     * Starts the analysis of the arguments for one of the callables a call may run, from the variables the call starts
     * with: the arguments are evaluated once
     */
    public function startCallee(Context $context): void
    {
        $this->startReceiver();
        $this->callees_vars?->startTarget($context);
    }

    public function endCallee(Context $context): void
    {
        $this->callees_vars?->endTarget($context);
    }

    /**
     * Starts the callee that the rest of the analysis of the call is for
     */
    public function startLastCallee(Context $context): void
    {
        $this->startCallee($context);
        $this->has_last_callee = true;
    }

    /**
     * Starts a callee whose call is tried while the issues are recorded, and dropped: the issues in the closures it
     * is given are kept
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function startTrialCallee(): void
    {
        $this->startReceiver();
        $this->is_trial = true;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function endTrialCallee(): void
    {
        $this->is_trial = false;
    }

    public function startArguments(StatementsAnalyzer $statements_analyzer): void
    {
        // the types the parameters had for the previous receiver type are not those of this one
        if ($this->closure_issues !== []) {
            $traverser = new PhpParser\NodeTraverser;
            $traverser->addVisitor(new NodeCleanerVisitor($statements_analyzer->node_data));
            $traverser->traverse($this->closures);
        }

        if ($this->is_new_receiver) {
            $this->forgetInferredParamTypes($statements_analyzer);
        }

        IssueBuffer::startUnrepeatedRecording();
    }

    /**
     * A receiver or callee gives a closure the parameter types of its own params, or none: it leaves it the types it
     * declares, not those another receiver or an earlier analysis of the call (a loop pass) gave it
     */
    private function forgetInferredParamTypes(StatementsAnalyzer $statements_analyzer): void
    {
        $file_path = $statements_analyzer->getFilePath();

        foreach ($this->closures as $closure) {
            try {
                $closure_storage = $statements_analyzer->codebase->getClosureStorage(
                    $file_path,
                    strtolower($file_path)
                        . ':' . $closure->getLine()
                        . ':' . (int) $closure->getAttribute('startFilePos')
                        . ':-:closure',
                );
            } catch (UnexpectedValueException) {
                continue;
            }

            ClosureAnalyzer::resetInferredParamTypes($closure_storage);
        }
    }

    public function endArguments(StatementsAnalyzer $statements_analyzer): void
    {
        $recorded_issues = IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopUnrepeatedRecording();

        // an intersection analyses them for the method of each of its members
        $issues = $this->is_new_receiver ? [] : array_pop($this->closure_issues) ?? [];
        $this->is_new_receiver = false;

        foreach ($recorded_issues as $recorded_issue) {
            $kind = $this->isInAClosure($recorded_issue, $statements_analyzer->getFilePath())
                ? self::getKindHoldingForEachReceiver($recorded_issue)
                : null;

            if ($kind === null) {
                IssueBuffer::bubbleUp($recorded_issue);

                if ($this->is_trial && $this->isInAClosure($recorded_issue, $statements_analyzer->getFilePath())) {
                    $this->trial_closure_issues[] = $recorded_issue;
                }
            } else {
                $issues[IssueBuffer::getIssueLocationKey($kind, $recorded_issue)][] = $recorded_issue;
            }
        }

        $this->closure_issues[] = $issues;
    }

    /**
     * What an issue says of code that has no use or never runs, whether a docblock or a native type tells so: null for
     * an issue that a single receiver type is enough to raise
     *
     * @psalm-pure
     */
    private static function getKindHoldingForEachReceiver(CodeIssue $issue): ?string
    {
        return match ($issue::class) {
            RedundantCondition::class,
            RedundantConditionGivenDocblockType::class,
            RedundantPropertyInitializationCheck::class => 'redundant-condition',
            DocblockTypeContradiction::class,
            TypeDoesNotContainNull::class,
            TypeDoesNotContainType::class => 'contradiction',
            RedundantCast::class,
            RedundantCastGivenDocblockType::class => 'redundant-cast',
            RedundantFunctionCall::class,
            RedundantFunctionCallGivenDocblockType::class => 'redundant-function-call',
            NoValue::class,
            ParadoxicalCondition::class,
            RedundantFlag::class,
            RedundantIdentityWithTrue::class,
            RedundantNullsafeOperator::class,
            UnevaluatedCode::class => $issue::getIssueType(),
            default => null,
        };
    }

    /**
     * @psalm-mutation-free
     */
    private function isInAClosure(CodeIssue $issue, string $file_path): bool
    {
        [$from, $to] = $issue->code_location->getSelectionBounds();

        return $issue->getFilePath() === $file_path && array_any(
            $this->closures,
            static fn(PhpParser\Node\Expr $closure): bool => $from >= $closure->getStartFilePos()
                && $to <= $closure->getEndFilePos() + 1,
        );
    }

    private function reportClosureIssues(): void
    {
        if ($this->closure_issues === []) {
            return;
        }

        $common_issues = array_intersect_key(...$this->closure_issues);

        foreach ($this->closure_issues as $receiver_issues) {
            foreach (array_intersect_key($receiver_issues, $common_issues) as $issues) {
                foreach ($issues as $issue) {
                    IssueBuffer::bubbleUp($issue);
                }
            }
        }
    }

    /**
     * @param Closure(Context): void $apply_assertions
     */
    public function apply(Context $context, Closure $apply_assertions): void
    {
        $receiver_context = $this->receiver_context ??= clone $context;

        $type_ids_before = array_map(
            static fn(Union $type): string => $type->getId(true),
            $receiver_context->vars_in_scope,
        );

        IssueBuffer::startRecording();

        $apply_assertions($receiver_context);

        $recorded_issues = IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();

        foreach ($recorded_issues as $recorded_issue) {
            if ($recorded_issue instanceof RedundantCondition
                || $recorded_issue instanceof RedundantConditionGivenDocblockType
            ) {
                $this->redundant_condition_issues[] = $recorded_issue;
            } else {
                IssueBuffer::bubbleUp($recorded_issue);
            }
        }

        foreach ($receiver_context->vars_in_scope as $var_id => $type) {
            if (!isset($type_ids_before[$var_id]) || $type_ids_before[$var_id] !== $type->getId(true)) {
                $this->receiver_asserted_var_ids[$var_id] = true;
            }
        }

        foreach ($type_ids_before as $var_id => $_) {
            if (!isset($receiver_context->vars_in_scope[$var_id])) {
                $this->receiver_asserted_var_ids[$var_id] = true;
            }
        }
    }

    /**
     * Whether none of the methods a receiver type runs returns: what holds after the call is what the other receiver
     * types assert
     *
     * @param list<string> $method_ids
     * @psalm-capabilities read-props
     */
    public static function neverReturn(Codebase $codebase, array $method_ids): bool
    {
        foreach ($method_ids as $method_id) {
            $method_id = MethodIdentifier::wrap($method_id);

            // the method of a callable object (`object::__invoke`) has no class
            if (!$codebase->classlike_storage_provider->has(
                $codebase->classlikes->getUnAliasedName($method_id->fq_class_name),
            )) {
                return false;
            }

            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

            if ($declaring_method_id === null || !$codebase->methods->hasStorage($declaring_method_id)) {
                return false;
            }

            $storage = $codebase->methods->getStorage($declaring_method_id);
            $return_type = $storage->return_type ?? $storage->signature_return_type;

            if ($return_type === null || !$return_type->isNever()) {
                return false;
            }
        }

        return $method_ids !== [];
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function endReceiver(): void
    {
        $asserted_types = [];

        foreach ($this->receiver_asserted_var_ids as $var_id => $_) {
            $asserted_types[$var_id] = $this->receiver_context->vars_in_scope[$var_id] ?? null;
        }

        $this->asserted_types[] = $asserted_types;
    }

    public function endCall(Context $context, Codebase $codebase): void
    {
        $context->union_receiver_assertions = $this->previous;

        if ($this->has_last_callee) {
            $this->callees_vars?->endTarget($context);
        }

        $this->callees_vars?->endCall($context, $codebase);

        foreach ($this->trial_closure_issues as $issue) {
            IssueBuffer::bubbleUp($issue);
        }

        $this->reportClosureIssues();

        $asserted_var_ids = [];

        foreach ($this->asserted_types as $asserted_types) {
            foreach ($asserted_types as $var_id => $_) {
                $asserted_var_ids[$var_id] = true;
            }
        }

        // a call is only redundant if what each receiver type asserts is
        if (!$asserted_var_ids) {
            foreach ($this->redundant_condition_issues as $redundant_condition_issue) {
                IssueBuffer::bubbleUp($redundant_condition_issue);
            }

            return;
        }

        foreach ($asserted_var_ids as $var_id => $_) {
            $type = null;

            foreach ($this->asserted_types as $asserted_types) {
                // a receiver type that asserts nothing of the variable leaves it as it is, and the variable
                // combined with its own narrowings is the variable
                if (!array_key_exists($var_id, $asserted_types)) {
                    continue 2;
                }

                if ($asserted_types[$var_id] === null) {
                    unset($context->vars_in_scope[$var_id]);

                    continue 2;
                }

                $type = Type::combineUnionTypes($type, $asserted_types[$var_id], $codebase);
            }

            if ($type !== null) {
                $context->vars_in_scope[$var_id] = $type;
            }
        }
    }
}

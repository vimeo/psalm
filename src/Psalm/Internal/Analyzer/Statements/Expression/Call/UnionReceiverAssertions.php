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

use function array_any;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_pop;

/**
 * The assertions of a call on one of several receiver types (`$a_or_b->check()`, `$a_or_b_class::check()`): each
 * receiver type asserts what it asserts on the variables as they were before the call, not after the assertions of
 * the others, and after the call the variables hold what they hold after the assertions of any of them.
 *
 * A closure given to the call is analysed for each receiver type too, with the parameter types that one gives it: a
 * condition, a cast or a call in it is only redundant if it is for each receiver type.
 *
 * The callables a call may run (`$closure_or_invokable(...)`) are its receiver types.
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

    /**
     * @psalm-capabilities read-props
     */
    private function __construct(
        private readonly MethodCall|StaticCall|FuncCall $call,
        private readonly ?self $previous,
    ) {
        foreach ($call->isFirstClassCallable() ? [] : $call->getArgs() as $arg) {
            if ($arg->value instanceof PhpParser\Node\Expr\Closure
                || $arg->value instanceof PhpParser\Node\Expr\ArrowFunction
            ) {
                $this->closures[] = $arg->value;
            }
        }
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
     * The call on one of several receiver types whose arguments are $args, if a closure is one of them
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
     * A callee of unknown signature may give the closures any argument: no condition in them is redundant for it
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addUnknownReceiver(): void
    {
        if ($this->closures !== []) {
            $this->closure_issues[] = [];
        }
    }

    public function startArguments(StatementsAnalyzer $statements_analyzer): void
    {
        // the types the parameters had for the previous receiver type are not those of this one
        if ($this->closure_issues !== []) {
            $traverser = new PhpParser\NodeTraverser;
            $traverser->addVisitor(new NodeCleanerVisitor($statements_analyzer->node_data));
            $traverser->traverse($this->closures);
        }

        IssueBuffer::startUnrepeatedRecording();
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

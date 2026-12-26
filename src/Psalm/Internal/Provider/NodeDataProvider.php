<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Closure;
use Override;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeAbstract;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\TypeReport\ClassMember;
use Psalm\NodeTypeProvider;
use Psalm\Storage\Assertion;
use Psalm\Storage\Possibilities;
use Psalm\Type\Union;
use SplObjectStorage;
use UnexpectedValueException;

use function array_pop;
use function count;
use function in_array;

/**
 * @internal
 */
final class NodeDataProvider implements NodeTypeProvider
{
    /** @var SplObjectStorage<Node, Union> */
    private SplObjectStorage $node_types;

    /**
     * The types the type report has for nodes whose own type is another one, or is known for a copy of the node only:
     * what the target of an assignment holds after it, what a function returns. Only set while there is a report.
     *
     * @var SplObjectStorage<Node, Union>|null
     */
    private ?SplObjectStorage $reported_types = null;

    /**
     * What the analysis of the class-likes declared in the code found, for the type report
     *
     * @var SplObjectStorage<ClassLike, list<ClassMember>>|null
     */
    private ?SplObjectStorage $class_members = null;

    /**
     * @var SplObjectStorage<Node,list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null>
     */
    private SplObjectStorage $node_assertions;

    /**
     * The formulas of `&&` and `||` expressions, with the conditional id and negation they were made for
     *
     * @var SplObjectStorage<Expr, array{int, bool, list<Clause>}>
     */
    private SplObjectStorage $formulas;

    /**
     * What `||` expressions reconciled where their left side is false, for the `||` they are the left side of
     *
     * @var SplObjectStorage<Expr, NegatedLeftReconciliation>
     */
    private SplObjectStorage $negated_left_reconciliations;

    /** @var SplObjectStorage<Node, array<int, Possibilities>> */
    private SplObjectStorage $node_if_true_assertions;

    /** @var SplObjectStorage<Node, array<int, Possibilities>> */
    private SplObjectStorage $node_if_false_assertions;

    /**
     * The assertions only some targets of a call make, where it returns true and where it returns false
     *
     * @var SplObjectStorage<Expr, array{list<Possibilities>, list<Possibilities>}>
     */
    private SplObjectStorage $assertions_of_some_targets;

    /** @var SplObjectStorage<Expr, list<string>> */
    private SplObjectStorage $node_literal_prefixes;

    /** @var SplObjectStorage<Expr, StringContext> */
    private SplObjectStorage $node_string_contexts;

    /** @var SplObjectStorage<Expr, true> */
    private SplObjectStorage $written_by_reference;

    /** @var SplObjectStorage<Expr, non-empty-array<string, true>> */
    private SplObjectStorage $vars_written_by_call;

    /**
     * Expressions analysed already, whose analysis is not repeated (see markEvaluated()), with how many times
     * they were marked
     *
     * @var SplObjectStorage<Expr, positive-int>
     */
    private SplObjectStorage $evaluated;

    /**
     * Array fetches whose offset was checked in this pass: a fetch that is read and written (`$a[$k]++`) is
     * analyzed twice, and its offset is reported once
     *
     * @var SplObjectStorage<Expr, true>
     */
    private SplObjectStorage $offset_checked;

    /** @var SplObjectStorage<If_, true> */
    private SplObjectStorage $impossible_implicit_elses;

    public bool $cache_assertions = true;

    /**
     * What restores each entry a trial analysis overwrote: see startTrial()
     *
     * @var list<Closure(): void>|null
     */
    private ?array $trial_log = null;

    /**
     * Where each trial in progress starts in $trial_log
     *
     * @var list<int>
     */
    private array $trial_starts = [];

    /**
     * Whether each trial in progress leaves the mixed assignments it narrows reported
     *
     * @var list<bool>
     */
    private array $trials_keep_mixed_assignments = [];

    /**
     * @psalm-capabilities read-props
     */
    public function __construct()
    {
        $this->node_types = new SplObjectStorage();
        $this->node_assertions = new SplObjectStorage();
        $this->formulas = new SplObjectStorage();
        $this->negated_left_reconciliations = new SplObjectStorage();
        $this->node_if_true_assertions = new SplObjectStorage();
        $this->node_if_false_assertions = new SplObjectStorage();
        $this->assertions_of_some_targets = new SplObjectStorage();
        $this->node_literal_prefixes = new SplObjectStorage();
        $this->node_string_contexts = new SplObjectStorage();
        $this->written_by_reference = new SplObjectStorage();
        $this->vars_written_by_call = new SplObjectStorage();
        $this->evaluated = new SplObjectStorage();
        $this->offset_checked = new SplObjectStorage();
        $this->impossible_implicit_elses = new SplObjectStorage();
    }

    /**
     * Starts a trial analysis: what is written until rollbackTrial() is undone then, so that analysing nodes again
     * in another context leaves what their real analysis recorded
     *
     * @param bool $keeps_mixed_assignments whether a mixed variable it narrows may still be mixed after the code
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function startTrial(bool $keeps_mixed_assignments = false): void
    {
        $this->trials_keep_mixed_assignments[] = $keeps_mixed_assignments;
        $this->trial_log ??= [];
        $this->trial_starts[] = count($this->trial_log);
    }

    /**
     * @psalm-mutation-free
     */
    public function isTrialInProgress(): bool
    {
        return $this->trial_starts !== [];
    }

    /**
     * @psalm-mutation-free
     */
    public function keepsMixedAssignments(): bool
    {
        return in_array(true, $this->trials_keep_mixed_assignments, true);
    }

    public function rollbackTrial(): void
    {
        $start = array_pop($this->trial_starts);
        array_pop($this->trials_keep_mixed_assignments);

        if ($start === null || $this->trial_log === null) {
            throw new UnexpectedValueException('No trial analysis to roll back');
        }

        for ($i = count($this->trial_log) - 1; $i >= $start; $i--) {
            ($this->trial_log[$i])();
            array_pop($this->trial_log);
        }

        if ($this->trial_starts === []) {
            $this->trial_log = null;
        }
    }

    /**
     * @template TNode of object
     * @template TValue
     * @param SplObjectStorage<TNode, TValue> $storage
     * @param TNode $node
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function logWrite(SplObjectStorage $storage, object $node): void
    {
        if ($storage->offsetExists($node)) {
            $value = $storage[$node];
            $this->trial_log[] = static function () use ($storage, $node, $value): void {
                $storage[$node] = $value;
            };
        } else {
            $this->trial_log[] = static function () use ($storage, $node): void {
                unset($storage[$node]);
            };
        }
    }

    /**
     * Records whether the conditions of an if without an else matched every value of a variable, so that nothing
     * goes past the if without going through one of its branches
     */
    public function setImplicitElseImpossible(If_ $node, bool $impossible): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->impossible_implicit_elses, $node);
        }

        if ($impossible) {
            $this->impossible_implicit_elses[$node] = true;
        } else {
            unset($this->impossible_implicit_elses[$node]);
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isImplicitElseImpossible(If_ $node): bool
    {
        return isset($this->impossible_implicit_elses[$node]);
    }

    /**
     * @param Expr|Name|Return_ $node
     */
    #[Override]
    public function setType(NodeAbstract $node, Union $type): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_types, $node);
        }

        $this->node_types[$node] = $type;
    }

    /**
     * @param Expr|Name|Return_ $node
     * @psalm-capabilities read-props
     */
    #[Override]
    public function getType(NodeAbstract $node): ?Union
    {
        return $this->node_types[$node] ?? null;
    }

    public function setReportedType(Node $node, Union $type): void
    {
        $this->reported_types ??= new SplObjectStorage();

        if ($this->trial_log !== null) {
            $this->logWrite($this->reported_types, $node);
        }

        $this->reported_types[$node] = $type;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function getReportedType(Node $node): ?Union
    {
        return $this->reported_types[$node] ?? null;
    }

    /**
     * @param list<ClassMember> $members
     */
    public function setClassMembers(ClassLike $node, array $members): void
    {
        $this->class_members ??= new SplObjectStorage();

        if ($this->trial_log !== null) {
            $this->logWrite($this->class_members, $node);
        }

        $this->class_members[$node] = $members;
    }

    /**
     * @return list<ClassMember>
     * @psalm-capabilities read-props
     */
    public function getClassMembers(ClassLike $node): array
    {
        return $this->class_members[$node] ?? [];
    }

    public function forgetReportedType(Node $node): void
    {
        if (!isset($this->reported_types[$node])) {
            return;
        }

        if ($this->trial_log !== null) {
            $this->logWrite($this->reported_types, $node);
        }

        unset($this->reported_types[$node]);
    }

    /**
     * @param list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null $assertions
     */
    public function setAssertions(Expr $node, ?array $assertions): void
    {
        if (!$this->cache_assertions) {
            return;
        }

        if ($this->trial_log !== null) {
            $this->logWrite($this->node_assertions, $node);
        }

        $this->node_assertions[$node] = $assertions;
    }

    /**
     * @return list<non-empty-array<string, non-empty-list<non-empty-list<Assertion>>>>|null
     * @psalm-capabilities read-props
     */
    public function getAssertions(Expr $node): ?array
    {
        if (!$this->cache_assertions) {
            return null;
        }

        return $this->node_assertions[$node] ?? null;
    }

    /**
     * @param list<Clause> $clauses
     */
    public function setFormula(Expr $node, int $conditional_object_id, bool $inside_negation, array $clauses): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->formulas, $node);
        }

        $this->formulas[$node] = [$conditional_object_id, $inside_negation, $clauses];
    }

    /**
     * @return array{int, bool, list<Clause>}|null
     * @psalm-capabilities read-props
     */
    public function getFormula(Expr $node): ?array
    {
        return $this->formulas[$node] ?? null;
    }

    /**
     * Forgets the formula of an expression analysed again, whose operands may have other types
     */
    public function forgetFormula(Expr $node): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->formulas, $node);
        }

        unset($this->formulas[$node]);
    }

    public function setNegatedLeftReconciliation(Expr $node, NegatedLeftReconciliation $reconciliation): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->negated_left_reconciliations, $node);
        }

        $this->negated_left_reconciliations[$node] = $reconciliation;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function getNegatedLeftReconciliation(Expr $node): ?NegatedLeftReconciliation
    {
        return $this->negated_left_reconciliations[$node] ?? null;
    }

    public function forgetNegatedLeftReconciliation(Expr $node): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->negated_left_reconciliations, $node);
        }

        unset($this->negated_left_reconciliations[$node]);
    }

    /**
     * @param FuncCall|MethodCall|NullsafeMethodCall|StaticCall|New_ $node
     * @param array<int, Possibilities>  $assertions
     */
    public function setIfTrueAssertions(Expr $node, array $assertions): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_if_true_assertions, $node);
        }

        $this->node_if_true_assertions[$node] = $assertions;
    }

    /**
     * @param Expr\CallLike $node
     * @return array<int, Possibilities>|null
     * @psalm-capabilities read-props
     */
    public function getIfTrueAssertions(Expr $node): ?array
    {
        return $this->node_if_true_assertions[$node] ?? null;
    }

    /**
     * @param FuncCall|MethodCall|StaticCall|New_ $node
     * @param array<int, Possibilities>  $assertions
     */
    public function setIfFalseAssertions(Expr $node, array $assertions): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_if_false_assertions, $node);
        }

        $this->node_if_false_assertions[$node] = $assertions;
    }

    /**
     * @param Expr\CallLike $node
     * @return array<int, Possibilities>|null
     * @psalm-capabilities read-props
     */
    public function getIfFalseAssertions(Expr $node): ?array
    {
        return $this->node_if_false_assertions[$node] ?? null;
    }

    /**
     * Records the assertions where a call returns true and where it returns false that only some of its targets make
     * (see CallAnalyzer::setCommonAssertions())
     *
     * @param list<Possibilities> $if_true_assertions
     * @param list<Possibilities> $if_false_assertions
     */
    public function setAssertionsOfSomeTargets(
        Expr $node,
        array $if_true_assertions,
        array $if_false_assertions,
    ): void {
        if ($this->trial_log !== null) {
            $this->logWrite($this->assertions_of_some_targets, $node);
        }

        if ($if_true_assertions || $if_false_assertions) {
            $this->assertions_of_some_targets[$node] = [$if_true_assertions, $if_false_assertions];
        } else {
            unset($this->assertions_of_some_targets[$node]);
        }
    }

    /**
     * @return array{list<Possibilities>, list<Possibilities>}
     * @psalm-capabilities read-props
     */
    public function getAssertionsOfSomeTargets(Expr $node): array
    {
        return $this->assertions_of_some_targets[$node] ?? [[], []];
    }

    /**
     * The literal strings a string concatenation or interpolation can start with (see
     * ConcatAnalyzer::getLiteralPrefixes())
     *
     * @param list<string> $prefixes
     */
    public function setLiteralPrefixes(Expr $node, array $prefixes): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_literal_prefixes, $node);
        }

        $this->node_literal_prefixes[$node] = $prefixes;
    }

    /**
     * @return list<string>|null
     * @psalm-capabilities read-props
     */
    public function getLiteralPrefixes(Expr $node): ?array
    {
        return $this->node_literal_prefixes[$node] ?? null;
    }

    /**
     * Where the text of a string concatenation or interpolation ends (see StringContext)
     */
    public function setStringContext(Expr $node, StringContext $context): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_string_contexts, $node);
        }

        $this->node_string_contexts[$node] = $context;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function getStringContext(Expr $node): ?StringContext
    {
        return $this->node_string_contexts[$node] ?? null;
    }

    /**
     * Records an argument passed to a by-reference parameter, which the call may assign
     */
    public function markWrittenByReference(Expr $node): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->written_by_reference, $node);
        }

        $this->written_by_reference[$node] = true;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isWrittenByReference(Expr $node): bool
    {
        return isset($this->written_by_reference[$node]);
    }

    /**
     * Records the variables of the scope that calling the callable may write through what a closure captured by
     * reference, or for the right operand of an `&&` or `||` and a branch of a ternary, the properties its calls may
     * have written
     *
     * @param array<string, true> $var_ids
     */
    public function setVarIdsWrittenByCall(Expr $expr, array $var_ids): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->vars_written_by_call, $expr);
        }

        if ($var_ids !== []) {
            $this->vars_written_by_call[$expr] = $var_ids;
        } else {
            unset($this->vars_written_by_call[$expr]);
        }
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public function getVarIdsWrittenByCall(Expr $expr): array
    {
        return $this->vars_written_by_call[$expr] ?? [];
    }

    /**
     * Until unmarkEvaluated(), ExpressionAnalyzer::analyze() keeps the type of these expressions instead of
     * analysing them again: their side effects happen once
     *
     * @param list<Expr> $nodes
     */
    public function markEvaluated(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($this->trial_log !== null) {
                $this->logWrite($this->evaluated, $node);
            }

            $this->evaluated[$node] = ($this->evaluated[$node] ?? 0) + 1;
        }
    }

    /**
     * @param list<Expr> $nodes
     */
    public function unmarkEvaluated(array $nodes): void
    {
        foreach ($nodes as $node) {
            $count = $this->evaluated[$node] ?? 0;

            if ($this->trial_log !== null) {
                $this->logWrite($this->evaluated, $node);
            }

            if ($count > 1) {
                $this->evaluated[$node] = $count - 1;
            } else {
                unset($this->evaluated[$node]);
            }
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isEvaluated(Expr $node): bool
    {
        return $this->evaluated->count() !== 0
            && isset($this->evaluated[$node], $this->node_types[$node]);
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isPureCompatible(Expr $node): bool
    {
        $node_type = $this->getType($node);

        return $node_type !== null && $node_type->reference_free;
    }

    public function clearNodeOfTypeAndAssertions(Expr $node): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->node_types, $node);
            $this->logWrite($this->node_assertions, $node);
            $this->logWrite($this->node_literal_prefixes, $node);
            $this->logWrite($this->node_string_contexts, $node);
            $this->logWrite($this->offset_checked, $node);
        }

        unset(
            $this->node_types[$node],
            $this->node_assertions[$node],
            $this->node_literal_prefixes[$node],
            $this->node_string_contexts[$node],
            $this->offset_checked[$node],
        );
    }

    public function markOffsetChecked(Expr $node): void
    {
        if ($this->trial_log !== null) {
            $this->logWrite($this->offset_checked, $node);
        }

        $this->offset_checked[$node] = true;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function isOffsetChecked(Expr $node): bool
    {
        return isset($this->offset_checked[$node]);
    }
}

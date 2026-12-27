<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;
use Psalm\Context;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function explode;
use function is_string;
use function str_contains;
use function str_ends_with;
use function str_starts_with;

/**
 * The taints a check removed from a value (`preg_match('/^[0-9]+$/D', $a['k'])`), which the nodes of its type hold
 *
 * @internal
 */
final class NarrowedTaints
{
    /**
     * @param array<string, DataFlowNode> $nodes
     * @param int $narrowed_taints what the value can't carry
     * @param int $whole_narrowed_taints what it can't carry while it stays whole (see TaintShadows)
     * @return array<string, DataFlowNode> nodes standing for $nodes, that those taints don't go through
     */
    public static function narrow(
        DataFlowGraph $graph,
        array $nodes,
        int $narrowed_taints,
        int $whole_narrowed_taints,
    ): array {
        $narrowed_nodes = [];

        foreach ($nodes as $node) {
            // a node narrowed away while whole has an id of its own: its path keeps the shadows
            $narrowed_node = $narrowed_taints === TaintKind::ALL
                ? DataFlowNode::getForNarrowingToScalar($node)
                : DataFlowNode::getForNarrowingAway($node, $narrowed_taints | TaintShadows::of($whole_narrowed_taints));

            if ($narrowed_node->id !== $node->id) {
                $graph->addNode($narrowed_node);
                $graph->addPath($node, $narrowed_node, '=', 0, $narrowed_taints, $whole_narrowed_taints);
            }

            $narrowed_nodes[$narrowed_node->id] = $narrowed_node;
        }

        return $narrowed_nodes;
    }

    /**
     * Whether what is read at the key $key of the scope is an item of the array a variable holds, which takes its nodes
     * from the array at each read. Any call may write a property, through another name of its object, or the session:
     * what was checked of these isn't kept.
     *
     * @psalm-pure
     */
    public static function isItemOfVariable(string $key): bool
    {
        return str_ends_with($key, ']')
            && !str_contains($key, '->')
            && !str_contains($key, '::')
            && !str_starts_with($key, '$_SESSION[')
            && !str_starts_with($key, '$GLOBALS[');
    }

    /**
     * Whether an array holding what is read at $key is a reference, or may have one, as a static variable has: a write
     * through the other one doesn't change the type of $key
     *
     * @psalm-capabilities read-props
     */
    private static function isHolderReferenced(
        string $key,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): bool {
        $root_id = explode('[', $key, 2)[0];

        if ($statements_analyzer->has_reference_to_unknown_variable
            || isset($statements_analyzer->kept_references[$root_id])
            || $statements_analyzer->isCapturedByReference($root_id)
        ) {
            return true;
        }

        foreach ([
            $context->references_in_scope,
            $context->references_to_external_scope,
            $context->referenced_counts,
            $statements_analyzer->byref_uses,
        ] as $references) {
            foreach ($references as $var_id => $_) {
                if (str_starts_with($key, $var_id . '[')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Forgets what checks said of the items in scope whose key starts with $prefix: one of them may be written, not
     * known which
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function forgetAll(Context $context, string $prefix = ''): void
    {
        foreach ($context->vars_in_scope as $var_id => $type) {
            if ($type->narrowed_taints !== 0 && str_starts_with($var_id, $prefix)) {
                $context->vars_in_scope[$var_id] = $type->setProperties(['narrowed_taints' => 0]);
            }
        }
    }

    /**
     * Forgets what checks said of the items in scope if $expr is written and can be any variable, or an item of any, as
     * the value variable of a `foreach` by reference is
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function forgetWrittenBy(
        Expr $expr,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): void {
        $root = self::getRootVariable($expr);

        if ($root === null) {
            return;
        }

        $var_id = self::getKnownVarId($root);

        if ($var_id === null) {
            self::forgetAll($context);

            return;
        }

        foreach ($statements_analyzer->foreach_references[$var_id] ?? [] as $array_id => $_) {
            // the array may be an item itself
            $is_reference = $array_id === ''
                || isset($statements_analyzer->foreach_references[$array_id])
                || isset($context->references_to_external_scope[$array_id]);
            self::forgetAll($context, $is_reference ? '' : $array_id . '[');
        }

        if (isset($context->references_to_external_scope[$var_id])
            && !isset($statements_analyzer->foreach_references[$var_id])
            // a parameter, a global or a captured variable is bound to one variable, not to an item in scope
            && !isset($context->by_ref_param_out_nodes[$var_id])
            && !isset($context->captured_by_ref[$var_id])
        ) {
            self::forgetAll($context);
        }
    }

    /**
     * The value variable of a `foreach` by reference is bound to the items of $array, to the last one after the loop
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function bindToItems(string $value_var_id, Expr $array, StatementsAnalyzer $statements_analyzer): void
    {
        $root = self::getRootVariable($array);
        $array_id = $root !== null ? self::getKnownVarId($root) ?? '' : '';
        $statements_analyzer->foreach_references[$value_var_id][$array_id] = true;
    }

    /**
     * No check of an item is kept once a variable is bound to $expr, if it can be any variable: writes to it don't tell
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function bindTo(Expr $expr, StatementsAnalyzer $statements_analyzer): void
    {
        $root = self::getRootVariable($expr);

        if ($root !== null && self::getKnownVarId($root) === null) {
            $statements_analyzer->has_reference_to_unknown_variable = true;
        }
    }

    /**
     * No check of an item of the array holding $expr is kept once something else can write it: a variable of a
     * destructuring by reference, or an object or a generator a call gives a reference to. The array destructured by a
     * foreach or in another destructuring, or returned by a call, isn't known: it can be any one, or an item of it.
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function keepReferenceTo(Expr $expr, StatementsAnalyzer $statements_analyzer): void
    {
        $root = self::getRootVariable($expr);
        $root_id = $root !== null ? self::getKnownVarId($root) : null;

        if ($root_id !== null) {
            $statements_analyzer->kept_references[$root_id] = true;
        } elseif ($root !== null
            || $expr instanceof List_
            || $expr instanceof Array_
            || $expr instanceof CallLike
        ) {
            $statements_analyzer->has_reference_to_unknown_variable = true;
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function getRootVariable(Expr $expr): ?Variable
    {
        while ($expr instanceof ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr instanceof Variable ? $expr : null;
    }

    /**
     * The id of the variable, null if it can be any one: `$$name`, an item of `$GLOBALS`
     *
     * @psalm-mutation-free
     */
    private static function getKnownVarId(Variable $root): ?string
    {
        return is_string($root->name) && $root->name !== 'GLOBALS' ? '$' . $root->name : null;
    }

    /**
     * The taints as Union::$narrowed_taints holds them: those only a whole value can't carry are told by their shadows
     *
     * @psalm-pure
     */
    public static function encode(int $narrowed_taints, int $whole_narrowed_taints): int
    {
        return $narrowed_taints | TaintShadows::of($narrowed_taints | $whole_narrowed_taints);
    }

    /**
     * What is read from an array without the taints checks removed from it since it was written
     *
     * @param int $encoded_taints Union::$narrowed_taints of the type in scope
     */
    public static function narrowRead(
        StatementsAnalyzer $statements_analyzer,
        Union $read_type,
        int $encoded_taints,
        string $key,
        Context $context,
    ): Union {
        if ($encoded_taints === 0
            || self::isHolderReferenced($key, $context, $statements_analyzer)
            || !$graph = $statements_analyzer->getDataFlowGraphWithSuppressed()
        ) {
            return $read_type;
        }

        return $read_type->setParentNodes(self::narrow(
            $graph,
            $read_type->parent_nodes,
            $encoded_taints === TaintKind::ALL ? TaintKind::ALL : $encoded_taints & ~TaintShadows::ALL,
            TaintShadows::restore($encoded_taints & TaintShadows::ALL)
                & $statements_analyzer->codebase->getInputTaints()
                & ~$encoded_taints,
        ));
    }
}

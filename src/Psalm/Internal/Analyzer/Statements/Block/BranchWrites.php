<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Block;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;

use function array_key_exists;
use function is_array;
use function spl_object_id;
use function str_starts_with;

/**
 * What the statements of a branch write, collected once for all the variables to look for
 *
 * @internal
 */
final class BranchWrites
{
    /** @var list<Expr>|null null until the first search */
    private ?array $targets = null;

    /** @var list<Expr> what a foreach iterates over by reference */
    private array $iterated_by_reference = [];

    /** @var array<int, string|null> the extended var id of each target, by object id */
    private array $target_ids = [];

    /**
     * @param array<Node> $nodes the condition of the branch is left out: only its statements are searched
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly array $nodes,
        private readonly StatementsAnalyzer $statements_analyzer,
    ) {
    }

    /**
     * Whether the statements may assign the variable as a whole, in nested blocks too: an assignment to it
     * (`$a = `, `$a .= `, `[$a] = `, `$a = &$b`, `$b = &$a`, `$a++`), a foreach, static or global declaration of
     * it, `unset($a)`, or passing it by reference to a call or a closure
     *
     * @param bool $or_an_offset whether any of these to an offset of the variable (`$a['k'] = `) counts too
     * @param bool $or_holder whether assigning what holds the variable (`$a` for `$a['k']`) counts too
     */
    public function mayAssignAsAWhole(string $var_id, bool $or_an_offset = false, bool $or_holder = false): bool
    {
        if ($this->targets === null) {
            $this->targets = [];

            foreach ($this->nodes as $node) {
                if ($node instanceof Stmt) {
                    $this->collect($node);
                }
            }
        }

        foreach ($this->targets as $target) {
            if ($this->isTarget($target, $var_id, $or_an_offset, $or_holder)) {
                return true;
            }
        }

        if ($or_an_offset) {
            // the foreach writes the offsets of what it iterates over
            foreach ($this->iterated_by_reference as $target) {
                if ($this->isTarget($target, $var_id, true, $or_holder)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function collect(Node $node): void
    {
        if ($node instanceof Expr\CallLike) {
            foreach ($node->getRawArgs() as $arg) {
                if ($arg instanceof Node\Arg
                    && $this->statements_analyzer->node_data->isWrittenByReference($arg->value)
                ) {
                    $this->targets[] = $arg->value;
                }
            }
        } elseif (ExpressionIdentifier::isVarWrite($node)) {
            $this->targets[] = $node->var;

            // an alias of it may be written whole too
            if ($node instanceof Expr\AssignRef) {
                $this->targets[] = $node->expr;
            }
        } elseif ($node instanceof Stmt\Foreach_) {
            if ($node->keyVar !== null) {
                $this->targets[] = $node->keyVar;
            }

            $this->targets[] = $node->valueVar;

            if ($node->byRef) {
                $this->iterated_by_reference[] = $node->expr;
            }
        } elseif ($node instanceof Stmt\Unset_ || $node instanceof Stmt\Global_) {
            foreach ($node->vars as $var) {
                $this->targets[] = $var;
            }
        } elseif ($node instanceof Stmt\Static_) {
            foreach ($node->vars as $static_var) {
                $this->targets[] = $static_var->var;
            }
        } elseif ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if ($use->byRef) {
                    $this->targets[] = $use->var;
                }
            }
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $sub_node */
            $sub_node = $node->$name;

            if ($sub_node instanceof Node) {
                $this->collect($sub_node);
            } elseif (is_array($sub_node)) {
                /** @var mixed $item */
                foreach ($sub_node as $item) {
                    if ($item instanceof Node) {
                        $this->collect($item);
                    }
                }
            }
        }
    }

    /**
     * Whether the expression is the variable, or a list() destructuring into it
     */
    private function isTarget(Expr $expr, string $var_id, bool $or_an_offset, bool $or_holder): bool
    {
        if ($expr instanceof Expr\List_ || $expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item && $this->isTarget($item->value, $var_id, $or_an_offset, $or_holder)) {
                    return true;
                }
            }

            return false;
        }

        $expr_object_id = spl_object_id($expr);

        if (array_key_exists($expr_object_id, $this->target_ids)) {
            $target_id = $this->target_ids[$expr_object_id];
        } else {
            $target_id = $this->target_ids[$expr_object_id] = ExpressionIdentifier::getExtendedVarId(
                $expr,
                $this->statements_analyzer->getFQCLN(),
                $this->statements_analyzer,
            );
        }

        if ($target_id === $var_id) {
            return true;
        }

        if ($or_holder && $target_id !== null && self::isItemOf($var_id, $target_id)) {
            return true;
        }

        return $or_an_offset
            && $expr instanceof Expr\ArrayDimFetch
            && $this->isTarget($expr->var, $var_id, true, $or_holder);
    }

    /**
     * Whether the variable is an offset or a property of what holds it (`$a['k']`, `$a->p` of `$a`), at any depth
     *
     * @psalm-pure
     */
    public static function isItemOf(string $var_id, string $holder_id): bool
    {
        return str_starts_with($var_id, $holder_id . '[') || str_starts_with($var_id, $holder_id . '->');
    }

    /**
     * @param array<string, mixed> $holder_ids
     * @psalm-pure
     */
    public static function isItemOfAny(string $var_id, array $holder_ids): bool
    {
        foreach ($holder_ids as $holder_id => $_) {
            if (self::isItemOf($var_id, $holder_id)) {
                return true;
            }
        }

        return false;
    }
}

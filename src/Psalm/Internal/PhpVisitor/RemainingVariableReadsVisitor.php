<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser;
use PhpParser\Node\Expr\AssignOp;
use Psalm\NodeTypeProvider;

use function is_string;
use function spl_object_id;

/**
 * Collects the assignments that the variables read by code left after some statements are removed may read
 *
 * @internal
 */
final class RemainingVariableReadsVisitor extends PhpParser\NodeVisitorAbstract
{
    /**
     * The ids of the assignment nodes the reads may read
     *
     * @var array<string, true>
     */
    public array $assignment_ids = [];

    /**
     * The variables read where Psalm doesn't know which assignments they read: an increment, an operator assignment,
     * code that wasn't analysed
     *
     * @var array<string, true>
     */
    public array $var_ids = [];

    /** @var array<int, true> */
    private array $writes = [];

    /**
     * @param array<int, true> $removed_stmts the statements removed whole, by object id
     * @param array<int, true> $removed_assignments the assignments whose variable is removed, by object id
     */
    public function __construct(
        private readonly NodeTypeProvider $node_data,
        private readonly array $removed_stmts,
        private readonly array $removed_assignments,
    ) {
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if (isset($this->removed_stmts[spl_object_id($node)])) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        // the reads of another scope are checked with it, but a closure reads what it captures
        if ($node instanceof PhpParser\Node\Stmt\Function_
            || $node instanceof PhpParser\Node\Stmt\ClassLike
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                $this->addRead($use->var, false);
            }

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($node instanceof PhpParser\Node\Expr\Assign || $node instanceof PhpParser\Node\Expr\AssignRef) {
            $this->addWrites($node->var);
        } elseif ($node instanceof AssignOp) {
            if (isset($this->removed_assignments[spl_object_id($node)])) {
                $this->writes[spl_object_id($node->var)] = true;
            } elseif ($node->var instanceof PhpParser\Node\Expr\Variable) {
                $this->addRead($node->var, true);
            }
        } elseif ($node instanceof PhpParser\Node\Expr\PreInc
            || $node instanceof PhpParser\Node\Expr\PreDec
            || $node instanceof PhpParser\Node\Expr\PostInc
            || $node instanceof PhpParser\Node\Expr\PostDec
        ) {
            if ($node->var instanceof PhpParser\Node\Expr\Variable) {
                $this->addRead($node->var, true);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Unset_) {
            foreach ($node->vars as $var) {
                $this->writes[spl_object_id($var)] = true;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($node->keyVar !== null) {
                $this->addWrites($node->keyVar);
            }

            $this->addWrites($node->valueVar);
        } elseif ($node instanceof PhpParser\Node\Stmt\Catch_) {
            if ($node->var !== null) {
                $this->writes[spl_object_id($node->var)] = true;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Global_) {
            foreach ($node->vars as $var) {
                $this->writes[spl_object_id($var)] = true;
            }
        } elseif ($node instanceof PhpParser\Node\StaticVar || $node instanceof PhpParser\Node\Param) {
            $this->writes[spl_object_id($node->var)] = true;
        } elseif ($node instanceof PhpParser\Node\Expr\Variable) {
            $this->addRead($node, false);
        }

        return null;
    }

    /**
     * Marks the variables $target writes as such: itself, or those a destructuring writes
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addWrites(PhpParser\Node\Expr $target): void
    {
        if ($target instanceof PhpParser\Node\Expr\Variable) {
            $this->writes[spl_object_id($target)] = true;
        } elseif ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->addWrites($item->value);
                }
            }
        }
    }

    private function addRead(PhpParser\Node\Expr $var, bool $is_also_written): void
    {
        if (!$var instanceof PhpParser\Node\Expr\Variable
            || !is_string($var->name)
            || $var->name === 'this'
            || isset($this->writes[spl_object_id($var)])
        ) {
            return;
        }

        $this->writes[spl_object_id($var)] = true;

        $type = $this->node_data->getType($var);

        // the type of an assigned variable is the one it gets, not the one it had
        if ($type === null || $is_also_written) {
            $this->var_ids['$' . $var->name] = true;

            return;
        }

        foreach ($type->parent_nodes as $id => $_) {
            $this->assignment_ids[$id] = true;
        }
    }
}

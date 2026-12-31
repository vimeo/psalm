<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeReport;

use PhpParser\Node;
use PhpParser\Node\Expr;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Union;
use SplObjectStorage;

/**
 * What the events tell of the code one node data is of, next to the types in it
 *
 * @internal
 */
final class BodyTypes
{
    /** @var SplObjectStorage<Node, Union> what a target holds after its assignment, what a function returns */
    private SplObjectStorage $given;

    /**
     * The expression analysed last at each site: a chain with `?->` is analysed on a copy of it, which has the
     * positions of the original
     *
     * @var array<string, Expr>
     */
    private array $last_analysed = [];

    private ?Expr $last_expr = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct()
    {
        $this->given = new SplObjectStorage();
    }

    public function give(Node $node, Union $type): void
    {
        $this->given[$node] = $type;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function setLastAnalysed(SiteKind $kind, Expr $expr): void
    {
        $this->last_analysed[TypeReport::getId($kind, $expr)] = $expr;
        $this->last_expr = $expr;
    }

    /**
     * The call or fetch analysed last
     *
     * @psalm-mutation-free
     */
    public function getLastExpr(): ?Expr
    {
        return $this->last_expr;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getType(SiteKind $kind, Node $node, NodeDataProvider $node_data): ?Union
    {
        if (isset($this->given[$node])) {
            return $this->given[$node];
        }

        if (!$node instanceof Expr || $kind === SiteKind::Assign || $kind === SiteKind::Return) {
            return null;
        }

        $analysed = $this->last_analysed[TypeReport::getId($kind, $node)] ?? $node;
        $receiver_type = $analysed !== $node ? self::getNullsafeReceiverType($node, $node_data) : null;

        if ($receiver_type === null) {
            return $node_data->getType($node);
        }

        if ($receiver_type->isNull()) {
            return $receiver_type;
        }

        // the copy is only analysed where the receiver is not null
        $type = $node_data->getType($analysed);

        return $type !== null ? Type::combineUnionTypes($type, Type::getNull()) : null;
    }

    /**
     * The type of what the first `?->` of the chain is applied to
     *
     * @psalm-capabilities read-props
     */
    private static function getNullsafeReceiverType(Expr $link, NodeDataProvider $node_data): ?Union
    {
        $receiver = null;

        for (; $link !== null; $link = NullsafeAnalyzer::getReceiverOfLink($link)) {
            if ($link instanceof Expr\NullsafeMethodCall || $link instanceof Expr\NullsafePropertyFetch) {
                $receiver = $link->var;
            }
        }

        return $receiver !== null ? $node_data->getType($receiver) : null;
    }
}

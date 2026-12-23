<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Override;
use PhpParser\Node;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeVisitorAbstract;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Union;

/**
 * @internal
 */
final class YieldTypeCollector extends NodeVisitorAbstract
{
    /** @var list<Union> */
    private array $yield_types = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly NodeDataProvider $nodes,
        private readonly bool $has_unanalyzed_code,
    ) {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    public function enterNode(Node $node): ?int
    {
        if (($node instanceof Yield_ || $node instanceof YieldFrom)
            && !$this->has_unanalyzed_code
            && !$this->nodes->getType($node)
        ) {
            // it never runs
            return null;
        }

        if ($node instanceof Yield_) {
            $key_type = null;

            if ($node->key && $node_key_type = $this->nodes->getType($node->key)) {
                $key_type = $node_key_type;
            }

            // a yield without a value yields null
            $value_type = $node->value ? $this->nodes->getType($node->value) : Type::getNull();

            if ($value_type) {
                $generator_type = new TGenericObject(
                    'Generator',
                    [
                        $key_type ?: Type::getInt(),
                        $value_type,
                        Type::getMixed(),
                        Type::getMixed(),
                    ],
                );

                $this->yield_types []= new Union([$generator_type]);
                return null;
            }

            $this->yield_types []= Type::getMixed();
        } elseif ($node instanceof YieldFrom) {
            if ($node_expr_type = $this->nodes->getType($node->expr)) {
                $this->yield_types []= $node_expr_type;
                return null;
            }

            $this->yield_types []= Type::getMixed();
        } elseif ($node instanceof FunctionLike) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        return null;
    }

    /**
     * @return list<Union>
     */
    public function getYieldTypes(): array
    {
        return $this->yield_types;
    }
}

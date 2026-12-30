<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

/**
 * Collects which closures and callables a type holds, nested types too: its id only shows their signatures
 *
 * @internal
 */
final class CallableIdCollector extends TypeVisitor
{
    /** @var list<string> */
    private array $ids = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TClosure || $type instanceof TCallable) {
            $this->ids[] = $type->callable_id ?? '';
        }

        return null;
    }

    /**
     * @return list<string>
     * @psalm-pure
     */
    public static function collect(TypeNode $type): array
    {
        $collector = new self();
        $collector->traverse($type);

        return $collector->ids;
    }
}

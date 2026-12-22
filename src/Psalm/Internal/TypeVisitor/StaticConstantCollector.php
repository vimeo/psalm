<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;

use function strtolower;

/**
 * Collects the `static::NAME` of a type
 *
 * @internal
 */
final class StaticConstantCollector extends TypeVisitor
{
    /** @var list<TClassConstant> */
    private array $constants = [];

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TClassConstant && strtolower($type->fq_classlike_name) === 'static') {
            $this->constants[] = $type;
        }

        return null;
    }

    /**
     * @return list<TClassConstant>
     * @psalm-mutation-free
     */
    public function getConstants(): array
    {
        return $this->constants;
    }
}

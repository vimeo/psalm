<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

use function strtolower;

/**
 * Reads the `static::NAME` of a type in a class known exactly, the other `static` stay as they are
 *
 * @internal
 */
final class StaticConstantClassSetter extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string $class_name,
    ) {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TClassConstant && strtolower($type->fq_classlike_name) === 'static') {
            $type = new TClassConstant($this->class_name, $type->const_name, $type->from_docblock);
        }

        return null;
    }
}

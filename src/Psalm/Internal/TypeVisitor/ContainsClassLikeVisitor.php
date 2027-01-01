<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TypeNode;

use function is_array;
use function strtolower;

/**
 * @internal
 */
final class ContainsClassLikeVisitor extends TypeFinder
{
    /**
     * @param lowercase-string|array<lowercase-string, true>|null $fq_classlike_name null for any class-like
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly string|array|null $fq_classlike_name = null,
    ) {
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if ($type instanceof TNamedObject || $type instanceof TLiteralClassString) {
            $name = $type->value;
        } elseif ($type instanceof TClassConstant) {
            $name = $type->fq_classlike_name;
        } else {
            return null;
        }

        if ($this->fq_classlike_name === null) {
            return self::STOP_TRAVERSAL;
        }

        $name_lc = strtolower($name);

        return (is_array($this->fq_classlike_name)
            ? isset($this->fq_classlike_name[$name_lc])
            : $name_lc === $this->fq_classlike_name)
            ? self::STOP_TRAVERSAL
            : null;
    }
}

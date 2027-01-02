<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;

/**
 * @psalm-immutable
 * @api
 */
final class IsNotAClass extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param Atomic\TTemplateParamClass|Atomic\TNamedObject $type
     * @param bool $strict_subclass whether only the subclasses of the class pass (`is_subclass_of()`), not the class
     *                              itself
     * @param bool $allow_string_certain whether the third argument is a known bool rather than an uncertain expression
     */
    public function __construct(
        public readonly Atomic $type,
        public readonly bool $allow_string,
        public readonly bool $strict_subclass = false,
        public readonly bool $allow_string_certain = true,
    ) {
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function isNegation(): bool
    {
        return true;
    }

    #[Override]
    public function getNegation(): IsAClass
    {
        return new IsAClass(
            $this->type,
            $this->allow_string,
            $this->strict_subclass,
            $this->allow_string_certain,
        );
    }

    #[Override]
    public function getAtomicType(): Atomic
    {
        return $this->type;
    }

    public function __toString(): string
    {
        return '!' . ($this->strict_subclass ? 'subclass-' : 'isa-')
            . ($this->allow_string ? ($this->allow_string_certain ? 'string-' : 'maybe-string-') : '')
            . (string) $this->type;
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof IsAClass
            && $this->type->getId() === $assertion->type->getId()
            && $this->allow_string === $assertion->allow_string
            && $this->strict_subclass === $assertion->strict_subclass
            && $this->allow_string_certain === $assertion->allow_string_certain;
    }
}

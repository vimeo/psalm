<?php

declare(strict_types=1);

namespace Psalm\Storage\Assertion;

use Override;
use Psalm\Storage\Assertion;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;

/**
 * @psalm-immutable
 * @api
 */
final class DoesNotHaveMethod extends Assertion
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @param bool $callable whether the method also has to be callable from outside the class: `is_callable()`
     */
    public function __construct(public readonly string $method, public readonly bool $callable = false)
    {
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
    public function getNegation(): Assertion
    {
        return new HasMethod($this->method, $this->callable);
    }

    public function __toString(): string
    {
        return ($this->callable ? '!method-callable-' : '!method-exists-') . $this->method;
    }

    #[Override]
    public function isNegationOf(Assertion $assertion): bool
    {
        return $assertion instanceof HasMethod
            && $assertion->method === $this->method
            && $assertion->callable === $this->callable;
    }
}

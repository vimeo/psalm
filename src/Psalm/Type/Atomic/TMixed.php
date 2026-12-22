<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;

/**
 * Denotes the `mixed` type, used when you don’t know the type of an expression.
 *
 * @psalm-immutable
 * @api
 */
class TMixed extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * Whether it stands for the value type an iterable was written without (`array`, not `array<mixed>`). It is read
     * as any other `mixed`
     *
     * @internal
     */
    public bool $is_omitted = false;

    /**
     * Whether the value is known to be a number (or a number object), though not which type of number: the result of an
     * arithmetic operation on a mixed operand. It is read as any other `mixed`
     *
     * @internal
     */
    public bool $is_number = false;

    public function __construct(public bool $from_loop_isset = false, bool $from_docblock = false)
    {
        parent::__construct($from_docblock);
    }

    /**
     * The value type of an iterable written without one
     *
     * @internal
     * @psalm-pure
     */
    public static function omitted(bool $from_docblock): self
    {
        $mixed = new self(false, $from_docblock);
        $mixed->is_omitted = true;

        return $mixed;
    }

    /**
     * The result of an arithmetic operation on a mixed operand
     *
     * @internal
     * @psalm-pure
     */
    public static function number(bool $from_loop_isset = false): self
    {
        $mixed = new self($from_loop_isset);
        $mixed->is_number = true;

        return $mixed;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'mixed';
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'mixed';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        return $analysis_php_version_id >= 8_00_00 ? 'mixed' : null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return $analysis_php_version_id >= 8_00_00;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'mixed';
    }
}

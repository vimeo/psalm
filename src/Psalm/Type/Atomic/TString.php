<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;

/**
 * Denotes the `string` type, where the exact value is unknown.
 *
 * @psalm-immutable
 * @api
 */
class TString extends Scalar
{
    /**
     * @param bool $is_php_binary whether it may be the value of PHP_BINARY, which the types of the commands running it
     *                            keep (see InterpreterArguments)
     */
    public function __construct(bool $from_docblock = false, public bool $is_php_binary = false)
    {
        parent::__construct($from_docblock);
    }

    /**
     * @return static
     */
    public function setPhpBinary(bool $is_php_binary = true): self
    {
        if ($is_php_binary === $this->is_php_binary) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->is_php_binary = $is_php_binary;
        return $cloned;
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
        return $analysis_php_version_id >= 7_00_00 ? 'string' : null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'string';
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'string';
    }
}

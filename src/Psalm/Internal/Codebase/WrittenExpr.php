<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Expr;

/**
 * An expression of the code, with the file and the class it is in (see WrittenCode)
 *
 * @internal
 * @psalm-immutable
 */
final readonly class WrittenExpr
{
    public function __construct(
        public Expr $expr,
        public string $file_path,
        public ?string $class,
    ) {
    }

    /**
     * Another expression of the same place
     */
    public function with(Expr $expr): self
    {
        return new self($expr, $this->file_path, $this->class);
    }
}

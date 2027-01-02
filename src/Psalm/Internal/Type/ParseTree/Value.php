<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Psalm\Internal\Type\ParseTree;

/**
 * @internal
 */
final class Value extends ParseTree
{
    public ?string $text = null;

    /** Whether the token was `$this`; `$value` holds `static` */
    public bool $is_this = false;

    /**
     * The constant the name is if no class has it, imported with `use const`
     */
    public ?string $imported_constant = null;

    /**
     * The type a name like `Boolean`, `number` or `callback` is if no class has it
     */
    public ?string $scalar = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public string $value,
        public int $offset_start,
        public int $offset_end,
        ?string $text,
        ?ParseTree $parent = null,
    ) {
        $this->parent = $parent;
        $this->text = $text === $value ? null : $text;
    }
}

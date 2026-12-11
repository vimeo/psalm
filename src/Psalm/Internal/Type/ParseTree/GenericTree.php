<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Override;
use Psalm\Internal\Type\ParseTree;
use Psalm\Internal\Type\TypeArgumentProjection;

/**
 * @internal
 */
final class GenericTree extends ParseTree
{
    public bool $terminated = false;

    /**
     * Where the keyword starts and ends in the type string, if known.
     */
    public ?int $offset_start = null;

    public ?int $offset_end = null;

    /**
     * The name as written, if it differs from the resolved one (an import alias, a qualified name)
     */
    public ?string $text = null;

    /**
     * The purity arguments given in brackets before the type parameters, if any
     * (`Traversable[pure]<int, string>`).
     */
    public ?PurityTree $purity = null;

    /**
     * The `covariant` and `contravariant` arguments, by the offset of the child
     *
     * @var array<int, TypeArgumentProjection>
     */
    public array $projections = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(public string $value, ?ParseTree $parent = null)
    {
        $this->parent = $parent;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function cleanParents(): void
    {
        $this->purity?->cleanParents();

        parent::cleanParents();
    }
}

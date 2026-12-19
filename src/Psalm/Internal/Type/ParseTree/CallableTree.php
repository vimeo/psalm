<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Override;
use Psalm\Internal\Type\ParseTree;

/**
 * @internal
 */
final class CallableTree extends ParseTree
{
    public bool $terminated = false;

    /**
     * Where the keyword starts and ends in the type string, if known.
     */
    public ?int $offset_start = null;

    public ?int $offset_end = null;

    /**
     * The purity given as `Closure[...](...)`/`callable[...](...)`: a capability set or a
     * purity template, if any.
     */
    public ?ParseTree $purity = null;

    /**
     * The templates the callable declares in `<...>` after the keyword and purity, if any
     *
     * @var non-empty-list<CallableTemplateTree>|null
     */
    public ?array $templates = null;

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

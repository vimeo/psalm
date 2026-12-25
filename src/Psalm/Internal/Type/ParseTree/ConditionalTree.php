<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\ParseTree;

use Override;
use Psalm\Internal\Type\ParseTree;

/**
 * @internal
 */
final class ConditionalTree extends ParseTree
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(public TemplateIsTree $condition, ?ParseTree $parent = null)
    {
        $this->parent = $parent;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    public function cleanParents(): void
    {
        $this->condition->cleanParents();
        parent::cleanParents();
    }
}

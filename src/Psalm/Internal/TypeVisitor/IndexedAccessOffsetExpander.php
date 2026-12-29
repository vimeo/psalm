<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;

/**
 * Expands the offsets of `T[...]`, and nothing else: the class constants in them stand for the class a call is for,
 * which is no longer known once the templates are replaced
 *
 * @internal
 */
final class IndexedAccessOffsetExpander extends MutableTypeVisitor
{
    public function __construct(
        private readonly Codebase $codebase,
        private readonly ?string $self_class,
        private readonly string|TNamedObject|TTemplateParam|null $static_class_type,
        private readonly string|false|null $parent_class,
        private readonly bool $final,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof TTemplateIndexedAccess) {
            return null;
        }

        $type = new TTemplateIndexedAccess(
            $type->array_param_name,
            TypeExpander::expandUnion(
                $this->codebase,
                $type->offset,
                $this->self_class,
                $this->static_class_type,
                $this->parent_class,
                true,
                false,
                $this->final,
            ),
            $type->defining_class,
            $type->from_docblock,
            $type->as,
        );

        return self::DONT_TRAVERSE_CHILDREN;
    }
}

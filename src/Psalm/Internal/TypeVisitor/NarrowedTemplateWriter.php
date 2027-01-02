<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces each template a condition narrowed (`T as Throwable` after `$t instanceof Throwable`) with what a docblock
 * can name of it, where the template stands for its declared bound: the intersection of the template with each
 * object type it was narrowed to (`T&Throwable`), and each other type it was narrowed to (`int` after `is_int($t)`)
 *
 * @internal
 */
final class NarrowedTemplateWriter extends MutableTypeVisitor
{
    /**
     * @param array<string, array<string, Union>> $declared_bounds the templates the docblock names, by name and
     *     definer, with the bounds they are declared with
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly Codebase $codebase,
        private readonly array $declared_bounds,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $parts = [];
        $replaced = false;

        foreach ($type->getAtomicTypes() as $part) {
            $declared_bound = $part instanceof TTemplateParam
                ? $this->declared_bounds[$part->param_name][$part->defining_class] ?? null
                : null;

            if (!$part instanceof TTemplateParam
                || $declared_bound === null
                || UnionTypeComparator::isContainedBy($this->codebase, $declared_bound, $part->as)
            ) {
                $parts[] = $part;

                continue;
            }

            foreach ($part->as->getAtomicTypes() as $narrowed_part) {
                $parts[] = $narrowed_part instanceof TNamedObject
                    || $narrowed_part instanceof TIterable
                    || $narrowed_part instanceof TObjectWithProperties
                    ? new TTemplateParam(
                        $part->param_name,
                        new Union([$narrowed_part]),
                        $part->defining_class,
                        [...$part->extra_types, $narrowed_part->getKey() => $narrowed_part],
                        $part->from_docblock,
                    )
                    : $narrowed_part;
            }

            $replaced = true;
        }

        if ($replaced) {
            $type = $type->setTypes(TypeCombiner::combine($parts, $this->codebase)->getAtomicTypes());
        }

        return null;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_values;

/**
 * Replaces each conditional type that the bounds of $template_result decide, however deeply nested, with the branches
 * it takes, as declared
 *
 * @internal
 */
final class DecidedConditionalReplacer extends MutableTypeVisitor
{
    /**
     * @param bool $with_mixed whether a conditional whose branches hold `mixed` is decided too
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly TemplateResult $template_result,
        private readonly Codebase $codebase,
        private readonly bool $with_mixed,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $parts = [];
        $decided = false;

        foreach ($type->getAtomicTypes() as $part) {
            $branches = $part instanceof TConditional
                ? TemplateInferredTypeReplacer::getDecidedBranches($part, $this->template_result, $this->codebase)
                : null;

            if ($branches === null || (!$this->with_mixed && $branches->hasMixed())) {
                $parts[] = $part;
            } else {
                $parts = [...$parts, ...array_values($branches->getAtomicTypes())];
                $decided = true;
            }
        }

        if ($decided) {
            $type = $type->getBuilder()->setTypes(TypeCombiner::combine($parts, $this->codebase)->getAtomicTypes())
                ->freeze();
        }

        return null;
    }
}

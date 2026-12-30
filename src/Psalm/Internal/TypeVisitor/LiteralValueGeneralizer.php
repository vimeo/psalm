<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Replaces the literal values of a type by their type, which absorbs the ranges and literals of that type
 * (`0|int<10, max>` becomes `int`)
 *
 * @internal
 */
final class LiteralValueGeneralizer extends MutableTypeVisitor
{
    public function __construct(
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if (!$type instanceof Union) {
            return null;
        }

        $atomic_types = [];
        $has_literal = false;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $generalized_type = match (true) {
                $atomic_type instanceof TLiteralInt => new TInt(),
                $atomic_type instanceof TLiteralFloat => new TFloat(),
                $atomic_type instanceof TLiteralString && !$atomic_type instanceof TLiteralClassString
                    => new TString(),
                default => $atomic_type,
            };

            $has_literal = $has_literal || $generalized_type !== $atomic_type;
            $atomic_types[] = $generalized_type;
        }

        if ($has_literal) {
            $type = TypeCombiner::combine($atomic_types, $this->codebase)
                ->setProperties(['possibly_undefined' => ($type->flags & Union::POSSIBLY_UNDEFINED) !== 0]);
        }

        return null;
    }
}

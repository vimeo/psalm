<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_any;
use function str_starts_with;

/**
 * Replaces the templates of a method by their bounds, for a type that stands for whatever they may be bound to: those
 * that are a type of the union itself, the purity templates at any depth (`Closure[_](): int`,
 * `list<Closure[P](): int>`, `Traversable[_]<int, int>`) and those of `T[K]` at any depth
 *
 * @internal
 */
final class FunctionTemplateBoundReplacer extends MutableTypeVisitor
{
    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Codebase $codebase)
    {
    }

    public function replace(Union $type): Union
    {
        $builder = $type->getBuilder();

        foreach ($builder->getAtomicTypes() as $k => $t) {
            if ($t instanceof TTemplateParam
                && str_starts_with($t->defining_class, 'fn-')
            ) {
                $builder->removeType($k);

                // a bound may be another template of the method
                foreach ($this->replace($t->as)->getAtomicTypes() as $as_t) {
                    $builder->addType($as_t);
                }
            }
        }

        $type = $builder->freeze();

        (new FunctionPurityTemplateReplacer())->traverse($type);
        $this->traverse($type);

        return $type;
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        // `T[K]` may be several types, so it is replaced in the union it is in
        if (!$type instanceof Union
            || !array_any(
                $type->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TTemplateIndexedAccess,
            )
        ) {
            return null;
        }

        $types = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $types[] = new Union($atomic instanceof TTemplateIndexedAccess
                ? $this->replaceIndexedAccess($atomic)
                : [$atomic]);
        }

        $type = $type->setTypes(Type::combineUnionTypeArray($types, $this->codebase)->getAtomicTypes());

        return null;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private function replaceIndexedAccess(TTemplateIndexedAccess $access): array
    {
        $array_name = $access->array_param_name;
        $defining_class = $access->defining_class;
        $bound = $access->as;

        if ($bound !== null && str_starts_with($defining_class, 'fn-')) {
            $bound = $this->replace($bound);
            $class_template = $bound->isSingleAtomic() ? $bound->getSingleAtomic() : null;

            if (!$class_template instanceof TTemplateParam) {
                // one that depends on the templates of a class is read once these are replaced
                $access_of_bound = new TIndexedAccess(
                    $bound,
                    $this->replace($access->offset),
                    $access->from_docblock,
                );

                return TypeExpander::expandAtomic($this->codebase, $access_of_bound, null, null, null);
            }

            $array_name = $class_template->param_name;
            $defining_class = $class_template->defining_class;
        }

        return [new TTemplateIndexedAccess(
            $array_name,
            $this->replace($access->offset),
            $defining_class,
            $access->from_docblock,
            $bound,
        )];
    }
}

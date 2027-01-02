<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

use function in_array;
use function strtolower;

/**
 * The bounds of the templates a type names that are not declared by the given class or function-likes, as the lower
 * bounds of a TemplateResult: those that a type derived from a template (`class-string<T>`, `key-of<T>`, `T[K]`)
 * names included, with the bound the derived type keeps
 *
 * @internal
 */
final class ForeignTemplateBoundCollector extends TypeVisitor
{
    /** @var array<string, array<string, Union>> */
    private array $bounds = [];

    /**
     * @param list<lowercase-string> $own_definers
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly array $own_definers,
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * @param list<lowercase-string> $own_definers the classes and function-likes (`fn-class::method`) whose templates
     *     are not foreign
     * @return array<string, array<string, Union>>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function collect(Union $type, array $own_definers, Codebase $codebase): array
    {
        $collector = new self($own_definers, $codebase);
        $collector->traverseArray($type->getAtomicTypes());

        return $collector->bounds;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        [$name, $defining_class, $bound] = match (true) {
            $type instanceof TTemplateParam => [$type->param_name, $type->defining_class, $type->as],
            $type instanceof TTemplateParamClass => [
                $type->param_name,
                $type->defining_class,
                $type->union_bound ?? new Union([$type->as_type ?? Type::getObject()->getSingleAtomic()]),
            ],
            $type instanceof TTemplateKeyOf,
            $type instanceof TTemplateValueOf => [$type->param_name, $type->defining_class, self::getBound($type->as)],
            $type instanceof TTemplatePropertiesOf => [$type->param_name, $type->defining_class, $type->as->as],
            $type instanceof TTemplateIndexedAccess => [
                $type->array_param_name,
                $type->defining_class,
                $type->as === null ? Type::getMixed() : self::getBound($type->as),
            ],
            default => [null, null, null],
        };

        // a template a callable type declares is bound by it
        if ($name === null
            || $defining_class === CallableTemplates::OWNER
            || in_array(strtolower($defining_class), $this->own_definers, true)
        ) {
            return null;
        }

        // a template narrowed in between has another bound at each place
        $this->bounds[$name][$defining_class] = Type::combineUnionTypes(
            $this->bounds[$name][$defining_class] ?? null,
            $bound,
            $this->codebase,
        );

        return null;
    }

    /**
     * What a derived type keeps of its template, the template itself or its bound, as the bound
     *
     * @psalm-mutation-free
     */
    private static function getBound(Union $as): Union
    {
        while ($as->isSingle() && ($template = $as->getSingleAtomic()) instanceof TTemplateParam) {
            $as = $template->as;
        }

        return $as;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\MutableTypeVisitor;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

/**
 * Moves the templates of one callable binder between names and slots: binding replaces the templates `$names` of
 * `$owner` with the slots named `$slot_names`, opening replaces the slots `$names` with the templates `$slot_names`
 * of `$owner`. A slot is relative to the binder it is in, so the walk counts the binders it enters.
 *
 * @internal
 */
final class CallableTemplateRenamer extends MutableTypeVisitor
{
    /**
     * @param array<string, int> $names the position of each template renamed, by its name
     * @param list<string> $slot_names the new name of each position
     * @param array<int, Union> $bounds the bound of each position, when opening
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $binding,
        private readonly array $names,
        private readonly array $slot_names,
        private readonly string $owner,
        private readonly array $bounds = [],
        private readonly int $depth = 0,
    ) {
    }

    #[Override]
    protected function enterNode(TypeNode &$type): ?int
    {
        if ($type instanceof TCallable || $type instanceof TClosure) {
            if ($type->templates === null) {
                return null;
            }

            $type = $this->renameInBinder($type);

            return self::DONT_TRAVERSE_CHILDREN;
        }

        if ($type instanceof TTemplateParam) {
            $slot = $this->getSlot($type->param_name, $type->defining_class);

            if ($slot !== null) {
                $type = (new TTemplateParam(
                    $this->slot_names[$slot],
                    $this->binding ? Type::getMixed() : $this->bounds[$slot] ?? Type::getMixed(),
                    $this->getOwner(),
                    [],
                    $type->from_docblock,
                ))->setIntersectionTypes($type->extra_types);
            }
        } elseif ($type instanceof TTemplateParamClass) {
            $slot = $this->getSlot($type->param_name, $type->defining_class);

            if ($slot !== null) {
                $type = new TTemplateParamClass(
                    $this->slot_names[$slot],
                    $type->as,
                    $type->as_type,
                    $this->getOwner(),
                    $type->from_docblock,
                );
            }
        } elseif ($type instanceof TTemplateKeyOf) {
            $slot = $this->getSlot($type->param_name, $type->defining_class);

            if ($slot !== null) {
                $type = new TTemplateKeyOf(
                    $this->slot_names[$slot],
                    $this->getOwner(),
                    $this->binding ? $type->as : $this->bounds[$slot] ?? $type->as,
                    $type->from_docblock,
                );
            }
        } elseif ($type instanceof TTemplateValueOf) {
            $slot = $this->getSlot($type->param_name, $type->defining_class);

            if ($slot !== null) {
                $type = new TTemplateValueOf(
                    $this->slot_names[$slot],
                    $this->getOwner(),
                    $this->binding ? $type->as : $this->bounds[$slot] ?? $type->as,
                    $type->from_docblock,
                );
            }
        } elseif (($type instanceof TConditional
                || $type instanceof TTemplateIndexedAccess
                || $type instanceof TTemplatePropertiesOf)
            && $this->binding
            && $type->defining_class === $this->owner
        ) {
            throw new TypeParseTreeException(
                'Conditional types, indexed access and properties-of cannot use the template of a callable type',
            );
        }

        return null;
    }

    /**
     * The callable declaring templates of its own, renamed one binder deeper
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     */
    private function renameInBinder(TCallable|TClosure $callable): TCallable|TClosure
    {
        $inner = new self(
            $this->binding,
            $this->names,
            $this->slot_names,
            $this->owner,
            $this->bounds,
            $this->depth + 1,
        );

        $params = $callable->params;
        if ($params !== null && $params !== []) {
            $inner->traverseArray($params);
        }

        $return_type = $callable->return_type;
        if ($return_type) {
            $inner->traverse($return_type);
        }

        $templates = $callable->templates;
        if ($templates) {
            $inner->traverseArray($templates);
        }

        return $callable->replace($params, $return_type)->setTemplates($templates);
    }

    /**
     * @psalm-mutation-free
     */
    private function getSlot(string $param_name, string $defining_class): ?int
    {
        $owner = $this->binding ? $this->owner : CallableTemplates::getSlotOwner($this->depth);

        return $defining_class === $owner ? $this->names[$param_name] ?? null : null;
    }

    /**
     * @psalm-mutation-free
     */
    private function getOwner(): string
    {
        return $this->binding ? CallableTemplates::getSlotOwner($this->depth) : $this->owner;
    }
}

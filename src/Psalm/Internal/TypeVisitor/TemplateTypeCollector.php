<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use Override;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;

/**
 * @internal
 */
final class TemplateTypeCollector extends TypeVisitor
{
    /**
     * @var list<TTemplateParam>
     */
    private array $template_types = [];

    /**
     * @param bool $with_derived whether the templates of `key-of<T>`, `value-of<T>`, `properties-of<T>` and
     *     the `T` of `T[K]` count too
     * @param bool $with_bounds whether the templates in the bound (`as`) of a template count too
     * @param bool $with_callable_owned whether the templates a callable type declares count too
     * @param bool $with_possibly_empty_arrays whether the templates that are the key or the value of an array or
     *     iterable that may be empty count too (the `T` of `list<T>`, not the one of `list<Box<T>>`)
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $with_derived = false,
        private readonly bool $with_bounds = true,
        private readonly bool $with_callable_owned = false,
        private readonly bool $with_possibly_empty_arrays = true,
    ) {
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (!$this->with_possibly_empty_arrays) {
            if ($type instanceof TClassStringMap) {
                return self::DONT_TRAVERSE_CHILDREN;
            }

            if (($type instanceof TArray && !$type instanceof TNonEmptyArray) || $type instanceof TIterable) {
                $this->traverseNonTemplates($type->type_params);

                return self::DONT_TRAVERSE_CHILDREN;
            }

            if ($type instanceof TKeyedArray && !$type->isNonEmpty()) {
                $this->traverseNonTemplates([...$type->properties, ...($type->fallback_params ?? [])]);

                return self::DONT_TRAVERSE_CHILDREN;
            }
        }

        if (($type instanceof TTemplateParam
                || $type instanceof TTemplateParamClass
                || $type instanceof TConditional
                || $type instanceof TTemplateKeyOf
                || $type instanceof TTemplateValueOf)
            && $type->defining_class === CallableTemplates::OWNER
            && !$this->with_callable_owned
        ) {
            // a template a callable type declares is bound by it
            return null;
        }

        if ($type instanceof TTemplateParam) {
            $this->template_types[] = $type;
        } elseif ($type instanceof TTemplateParamClass) {
            $extends = $type->as_type;

            $this->template_types[] = new TTemplateParam(
                $type->param_name,
                $extends ? new Union([$extends]) : Type::getMixed(),
                $type->defining_class,
            );
        } elseif ($type instanceof TConditional) {
            $this->template_types[] = new TTemplateParam(
                $type->param_name,
                Type::getMixed(),
                $type->defining_class,
            );
        } elseif ($this->with_derived
            && ($type instanceof TTemplateKeyOf
                || $type instanceof TTemplateValueOf
                || $type instanceof TTemplatePropertiesOf)
        ) {
            $this->template_types[] = new TTemplateParam($type->param_name, Type::getMixed(), $type->defining_class);
        } elseif ($this->with_derived && $type instanceof TTemplateIndexedAccess) {
            $this->template_types[] = new TTemplateParam(
                $type->array_param_name,
                Type::getMixed(),
                $type->defining_class,
            );
        }

        if (!$this->with_bounds && ($type instanceof TTemplateParam || $type instanceof TTemplateParamClass)) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        return null;
    }

    /**
     * @param array<Union> $types
     * @psalm-external-mutation-free
     */
    private function traverseNonTemplates(array $types): void
    {
        foreach ($types as $type) {
            foreach ($type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TTemplateParam
                    && !$atomic_type instanceof TTemplateParamClass
                    && !$atomic_type instanceof TTemplateKeyOf
                    && !$atomic_type instanceof TTemplateValueOf
                    && !$atomic_type instanceof TTemplatePropertiesOf
                    && !$atomic_type instanceof TTemplateIndexedAccess
                ) {
                    $this->traverse($atomic_type);
                }
            }
        }
    }

    /**
     * @return list<TTemplateParam>
     */
    public function getTemplateTypes(): array
    {
        return $this->template_types;
    }
}

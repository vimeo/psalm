<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplatePropertiesOf;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;

use function array_any;

/**
 * @internal
 * @psalm-immutable
 */
final class TemplateKeyOrValueOf
{
    /**
     * The same kind of type, key-of or value-of, of the given template
     *
     * @return ($type is TTemplateKeyOf ? TTemplateKeyOf : TTemplateValueOf)
     * @psalm-pure
     */
    public static function withTemplate(
        TTemplateKeyOf|TTemplateValueOf $type,
        string $param_name,
        string $defining_class,
        Union $as,
    ): TTemplateKeyOf|TTemplateValueOf {
        return $type instanceof TTemplateKeyOf
            ? new TTemplateKeyOf($param_name, $defining_class, $as, $type->from_docblock)
            : new TTemplateValueOf($param_name, $defining_class, $as, $type->from_docblock);
    }

    /**
     * key-of<T> or value-of<T> with the keys or the values of T's array bound narrowed
     *
     * @return ($type is TTemplateKeyOf ? TTemplateKeyOf : TTemplateValueOf)
     * @psalm-pure
     */
    public static function narrow(
        TTemplateKeyOf|TTemplateValueOf $type,
        TTemplateParam $template,
        Union $narrowed,
        Union $key_type,
        Union $value_type,
    ): TTemplateKeyOf|TTemplateValueOf {
        return self::withTemplate(
            $type,
            $type->param_name,
            $type->defining_class,
            new Union([$template->replaceAs(new Union([new TArray(
                $type instanceof TTemplateKeyOf ? [$narrowed, $value_type] : [$key_type, $narrowed],
            )]))]),
        );
    }

    /**
     * Whether the type holds properties-of<T> of a template T, whose properties are known once T is
     *
     * @psalm-pure
     */
    public static function holdsPropertiesOfATemplate(Union $type): bool
    {
        return array_any(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TTemplatePropertiesOf,
        );
    }

    /**
     * Whether the type is key-of<properties-of<T>> or value-of<properties-of<T>> of a template T
     *
     * @psalm-assert-if-true TKeyOf|TValueOf $type
     * @psalm-pure
     */
    public static function isOfPropertiesOfATemplate(Atomic $type): bool
    {
        return ($type instanceof TKeyOf || $type instanceof TValueOf) && self::holdsPropertiesOfATemplate($type->type);
    }

    /**
     * What key-of<T> or value-of<T> of a template T, or key-of<properties-of<T>> or value-of<properties-of<T>>,
     * stands for until T is known: the keys or values of T's `as`, or what the properties were narrowed to, or the keys
     * or values of any properties; null for another type
     */
    public static function getBound(Atomic $type, Codebase $codebase): ?Union
    {
        if ($type instanceof TTemplateKeyOf) {
            return TKeyOf::getArrayKeyType($type->as);
        }

        if ($type instanceof TTemplateValueOf) {
            return TValueOf::getValueType($type->as, $codebase);
        }

        if (!self::isOfPropertiesOfATemplate($type)) {
            return null;
        }

        return $type->bound ?? ($type instanceof TKeyOf
            ? TKeyOf::getArrayKeyType($type->type)
            : TValueOf::getValueType($type->type, $codebase));
    }

    /**
     * The same kind of type, key-of or value-of, of another type: the same instance if the type is the same
     *
     * @return ($type is TKeyOf ? TKeyOf : TValueOf)
     * @psalm-pure
     */
    public static function withType(TKeyOf|TValueOf $type, Union $new_type): TKeyOf|TValueOf
    {
        if ($new_type === $type->type) {
            return $type;
        }

        $bound = self::holdsPropertiesOfATemplate($new_type) ? $type->bound : null;

        return $type instanceof TKeyOf
            ? new TKeyOf($new_type, $type->from_docblock, $bound)
            : new TValueOf($new_type, $type->from_docblock, $bound);
    }

    /**
     * key-of<properties-of<T>> or value-of<properties-of<T>> narrowed to a bound, or not narrowed if it is null
     *
     * @return ($type is TKeyOf ? TKeyOf : TValueOf)
     * @psalm-pure
     */
    public static function withBound(TKeyOf|TValueOf $type, ?Union $bound): TKeyOf|TValueOf
    {
        return $type instanceof TKeyOf
            ? new TKeyOf($type->type, $type->from_docblock, $bound)
            : new TValueOf($type->type, $type->from_docblock, $bound);
    }
}

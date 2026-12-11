<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Union;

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
}

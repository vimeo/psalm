<?php

declare(strict_types=1);

namespace Psalm\Internal\Type\TypeAlias;

use Psalm\Internal\Type\TypeAlias;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;

/**
 * @internal
 * @psalm-immutable
 */
final class ClassTypeAlias implements TypeAlias
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param list<Atomic> $replacement_atomic_types
     * @param ?int $int_mask_bits the bits of an `int-mask<...>` of literals, which the replacement types no longer show
     *                            (see Union::$int_mask_bits)
     * @param array<string, Union> $template_params the templates of `@psalm-type Name<T of bound> = ...`, which are
     *     in the replacement types, with their bounds
     * @param ?TTypeAlias $import the alias of another class that this one is, for a class that imports it
     * @psalm-mutation-free
     */
    public function __construct(
        public array $replacement_atomic_types,
        public ?int $int_mask_bits = null,
        public array $template_params = [],
        public ?TTypeAlias $import = null,
    ) {
    }

    /**
     * The class-like the templates of `@psalm-type Name<T> = ...` belong to, in the TTemplateParams of its type
     *
     * @psalm-pure
     */
    public static function getTemplateDefiningClass(string $fq_classlike_name, string $alias_name): string
    {
        return 'type-alias(' . $fq_classlike_name . '::' . $alias_name . ')';
    }
}

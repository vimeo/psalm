<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Type\Union;

use function array_merge;
use function array_values;

/**
 * Represents an offset of an array.
 *
 * @psalm-immutable
 * @api
 */
final class TKeyOf extends TArrayKey
{
    /**
     * @param Union|null $bound for the {@see TTemplatePropertiesOf} of a template: what it was narrowed to, null if it
     *                          wasn't
     */
    public function __construct(public Union $type, bool $from_docblock = false, public ?Union $bound = null)
    {
        parent::__construct($from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['type'];
    }

    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'key-of<' . (string) $this->type . '>';
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        return 'key-of<' . $this->type->getId() . ($this->bound !== null ? ' as ' . $this->bound->getId() : '') . '>';
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): ?string {
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return false;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getAssertionString(): string
    {
        return 'mixed';
    }

    /**
     * @psalm-pure
     */
    public static function isViableTemplateType(Union $template_type): bool
    {
        foreach ($template_type->getAtomicTypes() as $type) {
            if (!$type instanceof TArray
                && !$type instanceof TClassConstant
                && !$type instanceof TKeyedArray
                && !$type instanceof TShapeWithConstantKeys
                && !$type instanceof TPropertiesOf
                && !$type instanceof TTemplatePropertiesOf
                && !$type instanceof TTypeAlias
                && !$type instanceof TIndexedAccess
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public static function getArrayKeyType(
        Union $type,
        bool $keep_template_params = false,
    ): ?Union {
        $key_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TArray) {
                $array_key_atomics = $atomic_type->type_params[0];
            } elseif ($atomic_type instanceof TKeyedArray) {
                $array_key_atomics = $atomic_type->getGenericKeyType();
            } elseif ($atomic_type instanceof TTemplatePropertiesOf) {
                // the class is not known yet
                $array_key_atomics = new Union([new TNonEmptyString()]);
            } elseif ($atomic_type instanceof TTemplateParam) {
                if ($keep_template_params) {
                    $array_key_atomics = new Union([$atomic_type]);
                } else {
                    $array_key_atomics = static::getArrayKeyType(
                        $atomic_type->as,
                        $keep_template_params,
                    );
                    if ($array_key_atomics === null) {
                        continue;
                    }
                }
            } else {
                continue;
            }

            $key_types = array_merge(
                $key_types,
                array_values($array_key_atomics->getAtomicTypes()),
            );
        }

        if ($key_types === []) {
            return null;
        }
        return new Union($key_types);
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Closure;
use Override;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function implode;

/**
 * Represents an array or object shape with a class constant as a key, such as `array{Field::ID: int}`, until the
 * constant is known: the shape is then a TKeyedArray or a TObjectWithProperties.
 *
 * @psalm-immutable
 * @api
 */
final class TShapeWithConstantKeys extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param array<int|string, Union> $properties a class constant key is written as in the docblock
     * @param non-empty-array<string, TClassConstant> $constant_keys the class constants of those keys
     * @param array<string, bool> $class_strings the keys that are written `Foo::class`
     * @param 'array'|'callable-array'|'object' $type
     * @param array{Union, Union}|null $fallback_params
     */
    public function __construct(
        public array $properties,
        public array $constant_keys,
        public array $class_strings,
        public string $type,
        public bool $non_empty,
        public ?array $fallback_params,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['properties', 'constant_keys', 'fallback_params'];
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return $this->getId();
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getId(bool $exact = true): string
    {
        return $this->format(
            static fn(TClassConstant $key): string => $key->getId(),
            static fn(Union $type): string => $type->getId($exact),
        );
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        if ($use_phpdoc_format) {
            return $this->type === 'object' ? 'object' : 'array';
        }

        return $this->format(
            static fn(TClassConstant $key): string => $key->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                false,
            ),
            static fn(Union $type): string => $type->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                false,
            ),
        );
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): string {
        return $this->type === 'object' ? 'object' : 'array';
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
     * @psalm-mutation-free
     */
    #[Override]
    public function getAssertionString(): string
    {
        return $this->type === 'object' ? 'object' : 'array';
    }

    /**
     * @param Closure[read-props](TClassConstant): string $key_to_string
     * @param Closure[read-props](Union): string $type_to_string
     * @psalm-mutation-free
     */
    private function format(Closure $key_to_string, Closure $type_to_string): string
    {
        $properties = [];

        foreach ($this->properties as $key => $type) {
            $key = isset($this->constant_keys[$key])
                ? $key_to_string($this->constant_keys[$key])
                : TKeyedArray::escapeAndQuote($key) . (isset($this->class_strings[$key]) ? '::class' : '');

            $properties[] = $key . ($type->possibly_undefined ? '?' : '') . ': ' . $type_to_string($type);
        }

        $params_part = $this->fallback_params !== null
            ? ', ...<' . $type_to_string($this->fallback_params[0]) . ', ' . $type_to_string($this->fallback_params[1])
                . '>'
            : '';

        return ($this->non_empty ? 'non-empty-' : '')
            . $this->type . '{' . implode(', ', $properties) . $params_part . '}';
    }
}

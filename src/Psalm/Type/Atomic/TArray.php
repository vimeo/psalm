<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Override;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

/**
 * Denotes a simple array of the form `array<TKey, TValue>`. It expects an array with two elements, both union types.
 *
 * @psalm-immutable
 * @api
 */
class TArray extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;
    /**
     * @use GenericTrait<array{Union, Union}>
     */
    use GenericTrait;

    /**
     * @var array{Union, Union}
     */
    public array $type_params;

    public string $value = 'array';

    /**
     * The key the next append takes when unset() removed the last item of the array: see TKeyedArray::$next_key
     *
     * @internal
     */
    public int|false|null $next_key = null;

    /**
     * Constructs a new instance of a generic type
     *
     * @param array{Union, Union} $type_params
     */
    public function __construct(array $type_params, bool $from_docblock = false)
    {
        $this->type_params = $type_params;
        parent::__construct($from_docblock);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'array';
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     */
    #[Override]
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        [$key_type, $value_type] = $this->type_params;

        if ($use_phpdoc_format) {
            if ($value_type->isMixed() || $value_type->isNever()) {
                return 'array';
            }

            $value_type_string = $value_type->toNamespacedString($namespace, $aliased_classes, $this_class, true);

            // `[]` binds tighter than `|` and `&`: `(A&B)[]`, not `A&B[]`
            return TypeTokenizer::hasTopLevelOperator($value_type_string, '|&')
                ? '(' . $value_type_string . ')[]'
                : $value_type_string . '[]';
        }

        // the key is left out when nothing is known of it, and so is the value then
        if ($key_type->isArrayKey() && $value_type->isMixed()) {
            return $this->value;
        }

        return $this->value . $this->formatTypeParams(
            $key_type->isArrayKey() ? [$value_type] : $this->type_params,
            [],
            static fn(Union $type_param): string =>
                $type_param->toNamespacedString($namespace, $aliased_classes, $this_class, false),
        );
    }

    /**
     * @param  array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    #[Override]
    public function toPhpString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        int $analysis_php_version_id,
    ): string {
        return 'array';
    }

    #[Override]
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        return $this->type_params[0]->isArrayKey() && $this->type_params[1]->isMixed();
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        if ($other_type::class !== static::class) {
            return false;
        }

        if ($this instanceof TNonEmptyArray
            && $other_type instanceof TNonEmptyArray
            && ($this->count !== $other_type->count || $this->min_count !== $other_type->min_count)
        ) {
            return false;
        }

        if ($this->next_key !== $other_type->next_key) {
            return false;
        }

        foreach ($this->type_params as $i => $type_param) {
            if (!$type_param->equals($other_type->type_params[$i], $ensure_source_equality, false)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{Union, Union} $type_params
     * @return static
     */
    public function setTypeParams(array $type_params): self
    {
        if ($this->type_params === $type_params) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->type_params = $type_params;
        return $cloned->setNextKey($cloned->next_key);
    }

    /**
     * @internal
     */
    public function setNextKey(int|false|null $next_key): static
    {
        if (!$this->isEmptyArray() || $next_key === 0) {
            $next_key = null;
        }
        if ($next_key === $this->next_key) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->next_key = $next_key;
        return $cloned;
    }

    /**
     * The key the next append to the array takes, false when it isn't known
     *
     * @internal
     */
    public function getNextKey(): int|false
    {
        return $this->next_key ?? ($this->isEmptyArray() ? 0 : false);
    }

    /**
     * @internal
     */
    #[Override]
    public function isSameAs(Atomic $other): bool
    {
        if ($this === $other) {
            return true;
        }

        if ($other::class !== static::class
            || $this->from_docblock !== $other->from_docblock
            || $this->from_type_variable !== $other->from_type_variable
            || $this->value !== $other->value
            || $this->next_key !== $other->next_key
        ) {
            return false;
        }

        if ($this instanceof TNonEmptyArray
            && $other instanceof TNonEmptyArray
            // the combiner drops the count: array_push($a, ...$b) combines $a and $b to add their items
            && ($this->count !== null || $other->count !== null || $this->min_count !== $other->min_count)
        ) {
            return false;
        }

        return $this->type_params[0]->isSameAs($other->type_params[0])
            && $this->type_params[1]->isSameAs($other->type_params[1]);
    }

    #[Override]
    public function getAssertionString(): string
    {
        if ($this->type_params[0]->isMixed() && $this->type_params[1]->isMixed()) {
            return 'array';
        }

        return $this->getId();
    }

    /**
     * @internal
     */
    #[Override]
    public function isFromTypeVariable(): bool
    {
        return $this->from_type_variable
            || ($this->type_params[1]->isNever() && $this->type_params[1]->isFromTypeVariable());
    }

    public function isEmptyArray(): bool
    {
        return $this->type_params[1]->isNever();
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithStandins(
        TemplateResult $template_result,
        Codebase $codebase,
        ?StatementsAnalyzer $statements_analyzer = null,
        ?Atomic $input_type = null,
        ?int $input_arg_offset = null,
        ?string $calling_class = null,
        ?string $calling_function = null,
        bool $replace = true,
        bool $add_lower_bound = false,
        int $depth = 0,
    ): self {
        $type_params = $this->replaceTypeParamsTemplateTypesWithStandins(
            $template_result,
            $codebase,
            $statements_analyzer,
            $input_type,
            $input_arg_offset,
            $calling_class,
            $calling_function,
            $replace,
            $add_lower_bound,
            $depth,
        );
        if ($type_params) {
            $cloned = clone $this;
            $cloned->type_params = $type_params;
            return $cloned;
        }
        return $this;
    }

    /**
     * @return static
     */
    #[Override]
    public function replaceTemplateTypesWithArgTypes(TemplateResult $template_result, ?Codebase $codebase): self
    {
        $type_params = $this->replaceTypeParamsTemplateTypesWithArgTypes(
            $template_result,
            $codebase,
        );
        if ($type_params) {
            $cloned = clone $this;
            $cloned->type_params = $type_params;
            return $cloned;
        }
        return $this;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['type_params'];
    }
}

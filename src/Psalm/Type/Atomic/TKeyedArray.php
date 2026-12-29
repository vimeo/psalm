<?php

declare(strict_types=1);

namespace Psalm\Type\Atomic;

use Closure;
use Override;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\LeafTypes;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Union;

use function array_diff_key;
use function array_intersect_key;
use function array_key_first;
use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function implode;
use function is_int;
use function is_string;
use function ksort;
use function max;
use function min;
use function ord;
use function preg_match;
use function preg_replace_callback;
use function sort;
use function sprintf;
use function str_replace;
use function strtolower;
use function strtr;

/**
 * Represents an 'object-like array' - an array with known keys.
 *
 * @psalm-api
 * @psalm-immutable
 * @api
 */
final class TKeyedArray extends Atomic
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * Constructs a new instance of a generic type
     *
     * @param non-empty-array<string|int, Union> $properties
     * @param array{Union, Union}|null $fallback_params
     * @param array<string, bool> $class_strings
     */
    private function __construct(
        public array $properties,
        public ?array $class_strings = null,
        /**
         * If the shape has fallback params then they are here
         *
         * @var array{Union, Union}|null
         */
        public ?array $fallback_params = null,
        /**
         * @var bool - if this is a list of sequential elements
         */
        public bool $is_list = false,
        public bool $is_callable = false,
        bool $from_docblock = false,
    ) {
        parent::__construct($from_docblock);
    }

    /**
     * The shapes this one is a union of, when one shape cannot say what they say together.
     * The properties are then those of all of them, combined. Never holds less than two.
     *
     * @var non-empty-list<TKeyedArray>|null
     */
    public ?array $disjoint_shapes = null;

    /**
     * The shapes this one is a union of besides the empty array, when one shape cannot say what they say together.
     * The properties are then those of all of them, combined, every key optional, and `$disjoint_shapes` is null.
     *
     * @var non-empty-list<TKeyedArray>|null
     */
    public ?array $disjoint_shapes_beside_empty = null;

    /**
     * Whether the array has an item though none of its keys is always defined, as in
     * `non-empty-array{a?: int, ...<string, int>}`. Only set on a shape that is not a list, has no required key, has
     * no disjoint shapes and, when sealed, has several keys: in the others, the keys say it.
     */
    public bool $is_non_empty = false;

    /**
     * Whether only a docblock says what the shape or list adds to the native `array` of a signature: an assertion on
     * that (`array_is_list()`) contradicts the docblock, not the signature
     *
     * @internal
     */
    public bool $refines_native_array = false;

    /**
     * The key the next append takes when unset() removed the last items of the list, as PHP doesn't use their keys
     * again: false when it isn't known, null when it is the one after the last item
     *
     * @internal
     */
    public int|false|null $next_key = null;

    /**
     * @internal
     */
    public function setRefinesNativeArray(bool $refines_native_array): self
    {
        if ($refines_native_array === $this->refines_native_array) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->refines_native_array = $refines_native_array;
        return $cloned;
    }

    /**
     * @internal
     */
    public function setNextKey(int|false|null $next_key): self
    {
        if (!$this->is_list
            || ($next_key !== false
                && ($next_key < count($this->properties)
                    || ($next_key === count($this->properties) && $this->allShapeKeysAlwaysDefined())))
        ) {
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
     * The key the next append to the list takes, false when it isn't known
     *
     * @internal
     */
    public function getNextKey(): int|false
    {
        return $this->next_key
            ?? ($this->fallback_params === null && $this->allShapeKeysAlwaysDefined()
                ? count($this->properties)
                : false);
    }

    /**
     * @param list<TKeyedArray> $disjoint_shapes
     */
    public function setDisjointShapes(array $disjoint_shapes): self
    {
        $disjoint_shapes = count($disjoint_shapes) > 1 ? $disjoint_shapes : null;
        if ($disjoint_shapes === $this->disjoint_shapes && $this->disjoint_shapes_beside_empty === null) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->disjoint_shapes = $disjoint_shapes;
        $cloned->disjoint_shapes_beside_empty = null;
        return $cloned;
    }

    /**
     * @param list<TKeyedArray> $shapes
     */
    public function setDisjointShapesBesideEmpty(array $shapes): self
    {
        $shapes = $shapes ?: null;
        if ($shapes === $this->disjoint_shapes_beside_empty && $this->disjoint_shapes === null) {
            return $this;
        }
        $cloned = clone $this;
        $cloned->disjoint_shapes = null;
        $cloned->disjoint_shapes_beside_empty = $shapes;
        return $cloned;
    }

    /**
     * The shapes kept apart, or the shape itself when none are or when the empty array is one of them (see
     * getDisjointMembers())
     *
     * @return non-empty-list<TKeyedArray>
     */
    public function getDisjointShapes(): array
    {
        return $this->disjoint_shapes ?? [$this];
    }

    /**
     * The arrays this one is a union of: its disjoint shapes, and the empty array when it is one of them
     *
     * @return non-empty-list<TKeyedArray|TArray>
     */
    public function getDisjointMembers(): array
    {
        if ($this->disjoint_shapes_beside_empty !== null) {
            return [...$this->disjoint_shapes_beside_empty, Type::getEmptyArrayAtomic()];
        }

        return $this->getDisjointShapes();
    }

    public function hasDisjointMembers(): bool
    {
        return $this->disjoint_shapes !== null || $this->disjoint_shapes_beside_empty !== null;
    }

    #[Override]
    public function isCallableType(): bool
    {
        return $this->is_callable;
    }

    /**
     * @psalm-pure
     * @param non-empty-array<string|int, Union> $properties
     * @param array{Union, Union}|null $fallback_params
     * @param array<string, bool> $class_strings
     */
    public static function make(
        array $properties,
        ?array $class_strings = null,
        ?array $fallback_params = null,
        bool $is_list = false,
        bool $from_docblock = false,
    ): self|TArray {
        if ($is_list && $fallback_params) {
            $fallback_params[0] = Type::getListKey();
        }
        $never_array = self::getNeverArray($properties, $fallback_params, $from_docblock);
        if ($never_array) {
            return $never_array;
        }
        if ($is_list) {
            ksort($properties);
            $is_list = self::isSequentialList($properties);
        }

        return new self($properties, $class_strings, $fallback_params, $is_list, false, $from_docblock);
    }

    /**
     * @psalm-pure
     * @param non-empty-array<string|int, Union> $properties
     * @param array<string, bool> $class_strings
     */
    public static function makeCallable(
        array $properties,
        ?array $class_strings = null,
        bool $is_list = false,
        bool $from_docblock = false,
    ): self {
        return new self($properties, $class_strings, null, $is_list, true, $from_docblock);
    }

    public function setIsCallable(bool $is_callable): self
    {
        if ($is_callable === $this->is_callable) {
            return $this;
        }
        $cloned = clone $this->setDisjointShapes([]);
        $cloned->is_callable = $is_callable;
        return $cloned;
    }

    /**
     * @param non-empty-array<string|int, Union> $properties
     */
    public function setProperties(array $properties): self|TArray
    {
        return $this->withItems($properties, $this->fallback_params);
    }

    /**
     * The same array once its items are narrowed, replaced or written. It keeps what it says beside its items as far
     * as they allow it, except its disjoint shapes. It stays callable while it has a callable's two items: a write,
     * which may leave another value there, starts from `setIsCallable(false)`.
     *
     * @internal
     * @param non-empty-array<string|int, Union> $properties
     * @param array{Union, Union}|null $fallback_params
     * @param array<string, bool> $added_class_strings
     */
    public function withItems(
        array $properties,
        ?array $fallback_params,
        array $added_class_strings = [],
    ): self|TArray {
        if ($properties === $this->properties
            && $fallback_params === $this->fallback_params
            && array_diff_key($added_class_strings, $this->class_strings ?? []) === []
        ) {
            return $this;
        }
        $never_array = self::getNeverArray($properties, $fallback_params, $this->from_docblock);
        if ($never_array) {
            return $never_array;
        }
        $cloned = clone $this->setDisjointShapes([]);
        if ($cloned->is_list) {
            if ($fallback_params !== null) {
                $fallback_params[0] = Type::getListKey();
            }
            ksort($properties);
            $cloned->is_list = self::isSequentialList($properties);
        }
        if ($cloned->class_strings !== null || $added_class_strings !== []) {
            $cloned->class_strings
                = array_intersect_key(($cloned->class_strings ?? []) + $added_class_strings, $properties) ?: null;
        }
        $cloned->is_callable = $cloned->is_callable
            && $fallback_params === null
            && count($properties) === 2
            && isset($properties[0], $properties[1])
            && !$properties[0]->possibly_undefined
            && !$properties[1]->possibly_undefined;
        $cloned->properties = $properties;
        $cloned->fallback_params = $fallback_params;
        return $cloned->setNextKey($cloned->next_key)->normalizeNonEmpty();
    }

    /**
     * The same array with its key `Old::class` renamed to `New::class`
     *
     * @internal
     * @param lowercase-string $old
     */
    public function replaceClassKey(string $old, string $new): self
    {
        if ($this->class_strings === null) {
            return $this;
        }

        $properties = [];
        $class_strings = [];

        foreach ($this->properties as $key => $type) {
            if (isset($this->class_strings[$key])) {
                $key = strtolower((string) $key) === $old ? $new : (string) $key;
                $class_strings[$key] = true;
            }

            $properties[$key] = $type;
        }

        if ($properties === $this->properties) {
            return $this;
        }

        $cloned = clone $this;
        $cloned->properties = $properties;
        $cloned->class_strings = $class_strings;

        return $cloned;
    }

    /**
     * A shape whose only key holds `never` and that has no other value is `array<never, never>`
     *
     * @psalm-pure
     * @param non-empty-array<string|int, Union> $properties
     * @param array{Union, Union}|null $fallback_params
     */
    private static function getNeverArray(
        array $properties,
        ?array $fallback_params,
        bool $from_docblock,
    ): ?TArray {
        if (count($properties) !== 1
            || !$properties[array_key_first($properties)]->isNever()
            || ($fallback_params !== null && !$fallback_params[1]->isNever())
        ) {
            return null;
        }
        $never = $properties[array_key_first($properties)]->setPossiblyUndefined(false);
        return new TArray([$never, $never], $from_docblock);
    }

    /**
     * Whether sorted keys are 0, 1, 2…, with the possibly undefined ones last
     *
     * @psalm-pure
     * @param non-empty-array<string|int, Union> $properties
     */
    private static function isSequentialList(array $properties): bool
    {
        $last_k = -1;
        $had_possibly_undefined = false;
        foreach ($properties as $k => $v) {
            if (is_string($k) || $last_k !== ($k-1) || ($had_possibly_undefined && !$v->possibly_undefined)) {
                return false;
            }
            if ($v->possibly_undefined) {
                $had_possibly_undefined = true;
            }
            $last_k = $k;
        }
        return true;
    }

    /**
     * The array once it is known to have an item
     */
    public function setNonEmpty(): self
    {
        if ($this->isNonEmpty()) {
            return $this;
        }
        $cloned = clone $this->setDisjointShapes([]);
        $cloned->is_non_empty = true;
        return $cloned->normalizeNonEmpty();
    }

    /**
     * Says that the array has an item with its keys when they can say it
     */
    private function normalizeNonEmpty(): self
    {
        if (!$this->is_non_empty) {
            return $this;
        }

        if (!$this->allShapeKeysPossiblyUndefined()) {
            $cloned = clone $this;
            $cloned->is_non_empty = false;
            return $cloned;
        }

        if ($this->is_list || ($this->fallback_params === null && count($this->properties) === 1)) {
            $properties = $this->properties;
            $first_key = array_key_first($properties);
            $properties[$first_key] = $properties[$first_key]->setPossiblyUndefined(false);

            $cloned = clone $this;
            $cloned->properties = $properties;
            $cloned->is_non_empty = false;
            return $cloned;
        }

        return $this;
    }

    private function allShapeKeysPossiblyUndefined(): bool
    {
        foreach ($this->properties as $property) {
            if (!$property->possibly_undefined) {
                return false;
            }
        }

        return true;
    }

    public function makeSealed(): self
    {
        if ($this->fallback_params === null) {
            return $this;
        }
        $cloned = clone $this->setDisjointShapes([]);
        $cloned->fallback_params = null;
        return $cloned->normalizeNonEmpty();
    }

    public function isSealed(): bool
    {
        return $this->fallback_params === null;
    }

    /**
     * @psalm-assert-if-true list{Union} $this->properties
     * @psalm-assert-if-true list{Union, Union} $this->fallback_params
     */
    public function isGenericList(): bool
    {
        return $this->is_list
            && count($this->properties) === 1
            && $this->fallback_params
            && $this->properties[0]->equals($this->fallback_params[1], false, false, false);
    }

    #[Override]
    public function getId(bool $exact = true): string
    {
        if ($this->hasDisjointMembers()) {
            $ids = array_map(
                static fn(TKeyedArray|TArray $member): string => $member->getId($exact),
                $this->getDisjointMembers(),
            );
            sort($ids);
            return implode('|', $ids);
        }

        return $this->format(
            static fn(Union $type): string => $type->getId($exact),
            true,
        );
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
        if ($use_phpdoc_format) {
            return $this->getGenericArrayType()->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                true,
            );
        }

        if ($this->hasDisjointMembers()) {
            $shapes = array_map(
                static fn(TKeyedArray|TArray $member): string => $member->toNamespacedString(
                    $namespace,
                    $aliased_classes,
                    $this_class,
                    false,
                ),
                $this->getDisjointMembers(),
            );
            sort($shapes);
            return implode('|', $shapes);
        }

        return $this->format(
            static fn(Union $type): string => $type->toNamespacedString(
                $namespace,
                $aliased_classes,
                $this_class,
                false,
            ),
            false,
        );
    }

    /**
     * @param Closure[read-props](Union): string $to_string
     */
    private function format(Closure $to_string, bool $sort_keys): string
    {
        if ($this->isGenericList()) {
            $t = $this->properties[0]->possibly_undefined ? 'list' : 'non-empty-list';
            return "$t<" . $to_string($this->fallback_params[1]) . '>';
        }

        $use_list_syntax = $this->is_list && $this->allShapeKeysAlwaysDefined();
        $property_strings = [];

        foreach ($this->properties as $name => $type) {
            $property_strings[] = $use_list_syntax
                ? $to_string($type)
                : $this->getKeyId($name) . ($type->possibly_undefined ? '?' : '') . ': ' . $to_string($type);
        }

        if (!$this->is_list && $sort_keys) {
            sort($property_strings);
        }

        $params_part = $this->fallback_params !== null
            ? ', ...<' . ($this->is_list
                ? $to_string($this->fallback_params[1])
                : $to_string($this->fallback_params[0]) . ', ' . $to_string($this->fallback_params[1])
            ) . '>'
            : '';

        return ($this->is_callable ? 'callable-' : '') . ($this->is_non_empty ? 'non-empty-' : '')
            . ($this->is_list ? 'list' : 'array')
            . '{' . implode(', ', $property_strings) . $params_part . '}';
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
    ): string {
        return 'array';
    }

    public function getGenericKeyType(bool $possibly_undefined = false): Union
    {
        $key_type = $this->getUnmarkedGenericKeyType($possibly_undefined);

        return $this->from_type_variable ? $key_type->setFromTypeVariable(true) : $key_type;
    }

    private function getUnmarkedGenericKeyType(bool $possibly_undefined): Union
    {
        if ($this->is_list) {
            if ($this->fallback_params) {
                return Type::getListKey();
            }
            if (count($this->properties) === 1) {
                return new Union([new TLiteralInt(0)]);
            }
            return Type::getIntRange(0, count($this->properties)-1);
        }

        $key_types = [];

        foreach ($this->properties as $key => $_) {
            if (is_int($key)) {
                $key_types[] = new TLiteralInt($key);
            } elseif (isset($this->class_strings[$key])) {
                $key_types[] = new TLiteralClassString($key);
            } else {
                /** @psalm-suppress ImpureMethodCall let's assume string interpreters are pure */
                $key_types[] = Type::getAtomicStringFromLiteral($key);
            }
        }

        $key_type = TypeCombiner::combine($key_types);

        /** @psalm-suppress InaccessibleProperty, ImpurePropertyAssignment We just created this type */
        $key_type->possibly_undefined = $possibly_undefined;

        if ($this->fallback_params === null) {
            return $key_type;
        }

        return Type::combineUnionTypes($this->fallback_params[0], $key_type);
    }

    public function getGenericValueType(bool $possibly_undefined = false): Union
    {
        $value_type = null;

        foreach ($this->properties as $property) {
            $value_type = Type::combineUnionTypes($property, $value_type);
        }

        return Type::combineUnionTypes(
            $this->fallback_params[1] ?? null,
            $value_type,
            null,
            false,
            true,
            TypeCombiner::LITERAL_LIMIT,
            $possibly_undefined,
        );
    }

    /**
     * The value read under a key that is not known: any value when the keys the shape doesn't list hold any value,
     * whatever its listed keys hold
     */
    public function getValueTypeOfUnknownKey(bool $possibly_undefined = false): Union
    {
        $value_type = $this->getGenericValueType($possibly_undefined);

        if ($this->fallback_params === null || !$this->fallback_params[1]->isVanillaMixed()) {
            return $value_type;
        }

        return $value_type->setTypes($this->fallback_params[1]->getAtomicTypes());
    }

    /**
     * @return TArray|TNonEmptyArray
     */
    public function getGenericArrayType(?string $list_var_id = null): TArray
    {
        return $this->getGenericArrayTypeHolding($this->getGenericValueType(), $list_var_id);
    }

    /**
     * The generic array with the keys of this one and values of the given type
     *
     * @internal
     * @return TArray|TNonEmptyArray
     */
    public function getGenericArrayTypeHolding(Union $value_type, ?string $list_var_id = null): TArray
    {
        $array_type = $this->getUnmarkedGenericArrayType($value_type, $list_var_id);

        if (!$this->from_type_variable) {
            return $array_type;
        }

        return $array_type->setFromTypeVariable(true)->setTypeParams([
            $array_type->type_params[0]->setFromTypeVariable(true),
            $array_type->type_params[1],
        ]);
    }

    private function getUnmarkedGenericArrayType(Union $value_type, ?string $list_var_id): TArray
    {
        if ($this->is_list) {
            $max_key = $this->fallback_params === null ? count($this->properties) - 1 : null;
            $key_type = new Union([new TIntRange(0, $max_key, false, $list_var_id)]);
        } else {
            $key_type = $this->getUnmarkedGenericKeyType(false);
        }

        $type_params = [$key_type, $value_type];

        return $this->isNonEmpty() ? new TNonEmptyArray($type_params) : new TArray($type_params);
    }

    public function isNonEmpty(): bool
    {
        if ($this->is_non_empty) {
            return true;
        }
        if ($this->disjoint_shapes !== null) {
            foreach ($this->disjoint_shapes as $shape) {
                if (!$shape->isNonEmpty()) {
                    return false;
                }
            }
            return true;
        }

        return !$this->allShapeKeysPossiblyUndefined();
    }

    /**
     * @return int<0, max>
     */
    public function getMinCount(): int
    {
        if ($this->is_non_empty) {
            return 1;
        }
        if ($this->disjoint_shapes !== null) {
            return min(array_map(
                static fn(TKeyedArray $shape): int => $shape->getMinCount(),
                $this->disjoint_shapes,
            ));
        }
        if ($this->is_list) {
            foreach ($this->properties as $k => $property) {
                if ($property->possibly_undefined || $property->isNever()) {
                    /** @var int<0, max> */
                    return $k;
                }
            }
            return count($this->properties);
        }
        $prop_min_count = 0;
        foreach ($this->properties as $property) {
            if (!($property->possibly_undefined || $property->isNever())) {
                $prop_min_count++;
            }
        }
        return $prop_min_count;
    }

    /**
     * Returns null if there is no upper limit.
     *
     * @return int<0, max>|null
     */
    public function getMaxCount(): ?int
    {
        if ($this->fallback_params) {
            return null;
        }
        $shapes = $this->disjoint_shapes ?? $this->disjoint_shapes_beside_empty;
        if ($shapes !== null) {
            $max_count = 0;
            foreach ($shapes as $shape) {
                $shape_max_count = $shape->getMaxCount();
                if ($shape_max_count === null) {
                    return null;
                }
                $max_count = max($max_count, $shape_max_count);
            }
            return $max_count;
        }
        $prop_max_count = 0;
        foreach ($this->properties as $property) {
            if (!$property->isNever()) {
                $prop_max_count++;
            }
        }
        return $prop_max_count;
    }

    /**
     * Whether all keys are always defined (ignores unsealedness).
     */
    public function allShapeKeysAlwaysDefined(): bool
    {
        foreach ($this->properties as $property) {
            if ($property->possibly_undefined) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getKey(bool $include_extra = true): string
    {
        return 'array';
    }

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
    ): self|TArray {
        $input_array = $input_type instanceof self ? $input_type : null;

        // the items of a list whose first ones are known all are items of this one
        if ($input_array?->is_list && !$input_array->isGenericList() && $this->isGenericList()) {
            $replaced_list_type = $this
                ->getGenericArrayType()
                ->replaceTemplateTypesWithStandins(
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_array->getGenericArrayType(),
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    $replace,
                    $add_lower_bound,
                    $depth,
                )
                ->type_params[1]
                ->setPossiblyUndefined(!$this->isNonEmpty());

            if ($replaced_list_type->isNever()) {
                $replaced_list_type = $replaced_list_type->setPossiblyUndefined(false);
                return new TArray([
                    $replaced_list_type, $replaced_list_type,
                ], $this->from_docblock);
            }
            $cloned = clone $this->setDisjointShapes([]);
            $cloned->properties = [$replaced_list_type];
            $cloned->fallback_params = [$this->fallback_params[0], $replaced_list_type];

            return $cloned;
        }

        $properties = $this->properties;

        foreach ($properties as $offset => $property) {
            $input_type_param = $input_array->properties[$offset] ?? null;

            $properties[$offset] = TemplateStandinTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type_param,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                null,
                $depth,
            );
        }

        $fallback_params = $this->fallback_params;
        // a leaf type has no template to look the input up for
        $unlisted_items = $fallback_params !== null
            && !(LeafTypes::isLeafUnion($fallback_params[0]) && LeafTypes::isLeafUnion($fallback_params[1]))
            ? $this->getUnlistedItems($input_type)
            : null;

        foreach ($fallback_params ?? [] as $offset => $property) {
            $input_type_param = $unlisted_items[$offset] ?? null;

            $fallback_params[$offset] = TemplateStandinTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
                $statements_analyzer,
                $input_type_param,
                $input_arg_offset,
                $calling_class,
                $calling_function,
                $replace,
                $add_lower_bound,
                null,
                $depth,
            );
        }

        if ($properties === $this->properties && $fallback_params === $this->fallback_params) {
            return $this;
        }
        $never_array = self::getNeverArray($properties, $fallback_params, $this->from_docblock);
        if ($never_array) {
            return $never_array;
        }
        $cloned = clone $this;
        // the bounds are inferred from the merged properties above: a shape matched against the whole input would
        // add the types of the other shapes. A template replaced by its input records no bound, and without the
        // input would become its bound: such a shape is replaced once by each input shape it may be.
        $disjoint_shapes = [];
        foreach ($this->disjoint_shapes ?? $this->disjoint_shapes_beside_empty ?? [] as $shape) {
            $input_shapes = $add_lower_bound ? $shape->getInputShapes($input_type) : [];

            foreach ($input_shapes ?: [null] as $input_shape) {
                $disjoint_shapes[] = $shape->replaceTemplateTypesWithStandins(
                    $template_result,
                    $codebase,
                    $statements_analyzer,
                    $input_shape,
                    $input_arg_offset,
                    $calling_class,
                    $calling_function,
                    $replace,
                    $add_lower_bound,
                    $depth,
                );
            }
        }
        [$cloned->disjoint_shapes, $cloned->disjoint_shapes_beside_empty]
            = $this->getReplacedDisjointShapes($disjoint_shapes);
        $cloned->properties = $properties;
        $cloned->fallback_params = $fallback_params;
        return $cloned;
    }

    #[Override]
    public function replaceTemplateTypesWithArgTypes(
        TemplateResult $template_result,
        ?Codebase $codebase,
    ): self|TArray {
        $properties = $this->properties;
        foreach ($properties as $offset => $property) {
            $properties[$offset] = TemplateInferredTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
            );
        }
        $fallback_params = $this->fallback_params;
        foreach ($fallback_params ?? [] as $offset => $property) {
            $property = TemplateInferredTypeReplacer::replace(
                $property,
                $template_result,
                $codebase,
            );
            // PHP casts a decimal int string key to an int
            $fallback_params[$offset] = $offset === 0 ? ArrayAnalyzer::castArrayKeyType($property) : $property;
        }
        if ($properties !== $this->properties || $fallback_params !== $this->fallback_params) {
            $never_array = self::getNeverArray($properties, $fallback_params, $this->from_docblock);
            if ($never_array) {
                return $never_array;
            }
            $cloned = clone $this;
            $disjoint_shapes = [];
            foreach ($this->disjoint_shapes ?? $this->disjoint_shapes_beside_empty ?? [] as $shape) {
                $disjoint_shapes[] = $shape->replaceTemplateTypesWithArgTypes($template_result, $codebase);
            }
            [$cloned->disjoint_shapes, $cloned->disjoint_shapes_beside_empty]
                = $this->getReplacedDisjointShapes($disjoint_shapes);
            $cloned->properties = $properties;
            $cloned->fallback_params = $fallback_params;
            return $cloned;
        }
        return $this;
    }

    /**
     * The types of the keys and of the values $input_type holds beside the keys of this shape, null when it holds none
     *
     * @return array{Union, Union}|null
     */
    private function getUnlistedItems(?Atomic $input_type): ?array
    {
        if ($input_type instanceof self) {
            $properties = array_diff_key($input_type->properties, $this->properties);

            if ($properties !== []) {
                $unlisted = clone $input_type->setDisjointShapes([]);
                $unlisted->properties = $properties;
                $unlisted->is_list = false;
                $items = $unlisted->getGenericArrayType()->type_params;
            } else {
                $items = $input_type->fallback_params;
            }
        } else {
            $items = $input_type instanceof TArray ? $input_type->type_params : null;
        }

        return $items === null || $items[1]->isNever() ? null : [ArrayAnalyzer::getReadKeyType($items[0]), $items[1]];
    }

    /**
     * The shapes of $input_type that may be this shape: those that have its keys, may hold the same values under
     * those without templates, and have no other key when it is sealed
     *
     * @return list<self>
     */
    private function getInputShapes(?Atomic $input_type): array
    {
        if (!$input_type instanceof self) {
            return [];
        }

        $input_shapes = [];

        foreach ($input_type->getDisjointShapes() as $input_shape) {
            if ($input_shape->is_list !== $this->is_list) {
                continue;
            }

            foreach ($this->properties as $key => $property) {
                if ($property->possibly_undefined) {
                    continue;
                }

                $input_property = $input_shape->properties[$key] ?? null;

                if ($input_property === null) {
                    continue 2;
                }

                if (!self::mayHoldTheSameValue($property, $input_property)) {
                    continue 2;
                }
            }

            if ($this->fallback_params === null) {
                foreach ($input_shape->properties as $key => $input_property) {
                    if (!$input_property->possibly_undefined && !isset($this->properties[$key])) {
                        continue 2;
                    }
                }
            }

            $input_shapes[] = $input_shape;
        }

        return $input_shapes;
    }

    /**
     * @psalm-pure
     */
    private static function mayHoldTheSameValue(Union $a, Union $b): bool
    {
        foreach ($a->getAtomicTypes() as $a_type) {
            foreach ($b->getAtomicTypes() as $b_type) {
                if ($a_type instanceof TLiteralClassString && $b_type instanceof TLiteralClassString) {
                    if (strtolower($a_type->value) === strtolower($b_type->value)) {
                        return true;
                    }

                    continue;
                }

                if (self::isLiteralValue($a_type) && self::isLiteralValue($b_type)) {
                    if ($a_type->getId() === $b_type->getId()) {
                        return true;
                    }

                    continue;
                }

                $a_kind = self::getScalarKind($a_type);
                $b_kind = self::getScalarKind($b_type);

                if ($a_kind === null || $b_kind === null || $a_kind === $b_kind) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @psalm-pure
     */
    private static function isLiteralValue(Atomic $type): bool
    {
        return AtomicKind::isSingleValue($type) && !$type instanceof TLiteralClassString;
    }

    /**
     * @psalm-pure
     */
    private static function getScalarKind(Atomic $type): ?string
    {
        return match (true) {
            $type instanceof TInt => 'int',
            $type instanceof TFloat => 'float',
            $type instanceof TString => 'string',
            $type instanceof TBool => 'bool',
            $type instanceof TNull => 'null',
            default => null,
        };
    }

    /**
     * The disjoint shapes, and those beside the empty array, once their templates are replaced, without the shapes
     * that became the same; none if one of them is no longer a shape
     *
     * @param list<TKeyedArray|TArray> $shapes
     * @return array{non-empty-list<TKeyedArray>|null, non-empty-list<TKeyedArray>|null}
     * @psalm-mutation-free
     */
    private function getReplacedDisjointShapes(array $shapes): array
    {
        $kept_shapes = [];

        foreach ($shapes as $shape) {
            if (!$shape instanceof self) {
                return [null, null];
            }

            $kept_shapes[$shape->getId()] = $shape;
        }

        if (!$kept_shapes || count($kept_shapes) > Config::getInstance()->max_disjoint_shapes) {
            return [null, null];
        }

        if ($this->disjoint_shapes_beside_empty !== null) {
            return [null, array_values($kept_shapes)];
        }

        return [count($kept_shapes) > 1 ? array_values($kept_shapes) : null, null];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    protected function getChildNodeKeys(): array
    {
        return ['properties', 'fallback_params', 'disjoint_shapes', 'disjoint_shapes_beside_empty'];
    }

    /**
     * @param list<TKeyedArray>|null $shapes
     * @param list<TKeyedArray>|null $other_shapes
     * @psalm-mutation-free
     */
    private static function shapesEqual(?array $shapes, ?array $other_shapes, bool $ensure_source_equality): bool
    {
        if (count($shapes ?? []) !== count($other_shapes ?? [])) {
            return false;
        }

        foreach ($shapes ?? [] as $i => $shape) {
            if (!isset($other_shapes[$i]) || !$shape->equals($other_shapes[$i], $ensure_source_equality)) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function equals(Atomic $other_type, bool $ensure_source_equality): bool
    {
        if ($this === $other_type) {
            return true;
        }

        if ($other_type::class !== static::class) {
            return false;
        }

        if ($this->is_list !== $other_type->is_list
            || $this->is_non_empty !== $other_type->is_non_empty
            || $this->next_key !== $other_type->next_key
        ) {
            return false;
        }

        if (count($this->properties) !== count($other_type->properties)) {
            return false;
        }

        if (($this->fallback_params === null) !== ($other_type->fallback_params === null)) {
            return false;
        }

        if ($this->fallback_params !== null && $other_type->fallback_params !== null) {
            if (!$this->fallback_params[0]->equals($other_type->fallback_params[0], false, false)) {
                return false;
            }

            if (!$this->fallback_params[1]->equals($other_type->fallback_params[1], false, false)) {
                return false;
            }
        }

        if (!self::shapesEqual($this->disjoint_shapes, $other_type->disjoint_shapes, $ensure_source_equality)
            || !self::shapesEqual(
                $this->disjoint_shapes_beside_empty,
                $other_type->disjoint_shapes_beside_empty,
                $ensure_source_equality,
            )
        ) {
            return false;
        }

        foreach ($this->properties as $property_name => $property_type) {
            if (!isset($other_type->properties[$property_name])) {
                return false;
            }

            if (!$property_type->equals($other_type->properties[$property_name], $ensure_source_equality, false)) {
                return false;
            }
        }

        return true;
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

        if (!$other instanceof self
            || count($this->properties) !== count($other->properties)
            || $this->is_list !== $other->is_list
            || $this->is_callable !== $other->is_callable
            || $this->is_non_empty !== $other->is_non_empty
            || $this->refines_native_array !== $other->refines_native_array
            || $this->next_key !== $other->next_key
            || $this->from_docblock !== $other->from_docblock
            || $this->from_type_variable !== $other->from_type_variable
            || $this->class_strings !== $other->class_strings
            || ($this->fallback_params === null) !== ($other->fallback_params === null)
            || ($this->fallback_params !== null
                && $other->fallback_params !== null
                && (!$this->fallback_params[0]->isSameAs($other->fallback_params[0])
                    || !$this->fallback_params[1]->isSameAs($other->fallback_params[1])))
        ) {
            return false;
        }

        foreach ($this->properties as $key => $property) {
            $other_property = $other->properties[$key] ?? null;

            if ($other_property === null || !$property->isSameAs($other_property)) {
                return false;
            }
        }

        return self::areSameShapes($this->disjoint_shapes, $other->disjoint_shapes)
            && self::areSameShapes($this->disjoint_shapes_beside_empty, $other->disjoint_shapes_beside_empty);
    }

    /**
     * @param list<TKeyedArray>|null $shapes
     * @param list<TKeyedArray>|null $other_shapes
     * @psalm-pure
     */
    private static function areSameShapes(?array $shapes, ?array $other_shapes): bool
    {
        if ($shapes === $other_shapes) {
            return true;
        }

        if ($shapes === null || $other_shapes === null || count($shapes) !== count($other_shapes)) {
            return false;
        }

        foreach ($shapes as $i => $shape) {
            if (!$shape->isSameAs($other_shapes[$i])) {
                return false;
            }
        }

        return true;
    }

    #[Override]
    public function getAssertionString(): string
    {
        return $this->is_list ? 'list' : 'array';
    }

    /**
     * A key as getId() prints it, before the `?` of an optional key: `id`, `'a b'`, `Foo::class`
     *
     * @internal
     * @psalm-mutation-free
     */
    public function getKeyId(string|int $name): string
    {
        return self::escapeAndQuote($name) . (isset($this->class_strings[$name]) ? '::class' : '');
    }

    /**
     * @internal
     * @psalm-pure
     */
    public static function escapeAndQuote(string|int $name): string|int
    {
        if (is_string($name)) {
            // a key of only these characters needs quotes only if it starts with a digit (a `-` already does)
            $quote = $name === ''
                || preg_match('/[^a-zA-Z0-9_]/', $name)
                || (ctype_digit($name[0])
                    && (
                        // an int string that overflows
                        (preg_match('/^[1-9][0-9]*$/', $name) && (string)(int) $name !== $name)
                        || preg_match('/^[1-9][0-9]*_([0-9]+_)*[0-9]+$/', $name)
                        // 08 should be quoted since it's numeric but it's handled as string and not cast to int
                        || preg_match('/^0[0-9]+$/', $name)
                        || preg_match('/^[0-9]+e-?[0-9]+$/', $name)
                    )
                );

            if ($quote) {
                // a literal that reads back as the same key: only a double-quoted one can hold control characters,
                // and `*/` is written `*\057` there so that it does not end the docblock the type is written in
                $name = preg_match('@[\x00-\x1f\x7f]|\*/@', $name)
                    ? '"' . str_replace('*/', '*\\057', (string) preg_replace_callback(
                        '/[\x00-\x1f\x7f\\\\"$]/',
                        static function (array $match): string {
                            $char = $match[0] ?? '';

                            return match ($char) {
                                "\n" => '\n',
                                "\r" => '\r',
                                "\t" => '\t',
                                "\v" => '\v',
                                "\e" => '\e',
                                "\f" => '\f',
                                '\\', '"', '$' => '\\' . $char,
                                default => sprintf('\\%03o', ord($char)),
                            };
                        },
                        $name,
                    )) . '"'
                    : '\'' . strtr($name, ['\\' => '\\\\', '\'' => '\\\'']) . '\'';
            }
        }

        return $name;
    }
}

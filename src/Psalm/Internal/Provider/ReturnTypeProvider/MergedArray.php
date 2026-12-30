<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function count;
use function is_int;
use function is_string;
use function max;

/**
 * The array array_merge() or array_replace() returns, built by adding the arrays it merges one after the other
 *
 * @internal
 */
final class MergedArray
{
    /**
     * The type of each known key
     *
     * @var array<array-key, Union>
     */
    private array $properties = [];

    /** @var array<string, true> */
    private array $class_strings = [];

    /** @var list<Atomic> */
    private array $rest_key_types = [];

    /** @var list<Atomic> */
    private array $rest_value_types = [];

    /**
     * The key and value types of the merged arrays whose keys aren't known
     *
     * @var list<array{Union, Union}>
     */
    private array $sources = [];

    private int $max_shape_size = 0;

    /**
     * Whether array_merge() appends an item under a new int key: such a merge adds keys each time it runs
     */
    private bool $appends_items = false;

    /**
     * After an array with an unknown number of int keys, the elements of the next lists land at unknown positions
     */
    private bool $offsets_unknown = false;

    private bool $is_list = true;

    private bool $is_non_empty = false;

    /**
     * @param bool $keeps_int_keys array_replace() keeps the int keys, array_merge() appends their values
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly bool $keeps_int_keys,
        private readonly Codebase $codebase,
    ) {
    }

    /**
     * @param bool $any_number whether the shape is merged an unknown number of times
     * @param bool $possibly_none whether the shape may not be merged at all
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addShape(TKeyedArray $shape, bool $any_number, bool $possibly_none): void
    {
        $this->max_shape_size = max($this->max_shape_size, count($shape->properties));
        $this->is_non_empty = $this->is_non_empty || (!$possibly_none && $shape->isNonEmpty());

        // array_replace() keeps the keys, so a shape that is not a list stays unlisted
        if ($this->keeps_int_keys && !$shape->is_list) {
            $this->is_list = false;
        }

        if ($shape->fallback_params !== null) {
            $this->addValueToKnownKeys($shape->fallback_params, $shape->properties);
        }

        // a shape that is not a list does not order its int keys: only a single one has a known offset
        $offsets_unknown = $any_number
            || $this->offsets_unknown
            || (!$shape->is_list
                && (ArrayAnalyzer::hasSeveralIntKeys($shape)
                    || ($shape->fallback_params !== null
                        && ArrayAnalyzer::canHoldAnInt($shape->fallback_params[0]))));

        foreach ($shape->properties as $key => $type) {
            if (is_string($key)) {
                $this->is_list = false;

                if (isset($shape->class_strings[$key])) {
                    $this->class_strings[$key] = true;
                }
            } elseif (!$this->keeps_int_keys) {
                if ($offsets_unknown || ($type->flags & Union::POSSIBLY_UNDEFINED) !== 0) {
                    $this->offsets_unknown = true;
                    $this->addRest([new TInt()], $type);
                } else {
                    $this->properties[] = $type;
                    $this->appends_items = true;
                }

                continue;
            }

            $this->addKnownKey($key, $possibly_none ? $type->setPossiblyUndefined(true) : $type);
        }

        if ($shape->fallback_params !== null) {
            $this->addSource($shape->fallback_params);
        }
    }

    /**
     * @param bool $possibly_none whether the array may not be merged at all
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addArray(TArray $array, bool $possibly_none): void
    {
        if ($array->isEmptyArray()) {
            return;
        }

        // array_replace() keeps the keys, so only array_merge() renumbers int keys into a list
        if ($this->keeps_int_keys) {
            $this->is_list = false;
        }

        $this->is_non_empty = $this->is_non_empty || (!$possibly_none && $array instanceof TNonEmptyArray);

        $this->addValueToKnownKeys($array->type_params, []);
        $this->addSource($array->type_params);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getType(): Union
    {
        if ($this->properties !== []) {
            $keeps_shape = $this->canKeepShape();

            $shape = TKeyedArray::make(
                $this->properties,
                $this->class_strings ?: null,
                $keeps_shape ? $this->getRestParams() : null,
                $keeps_shape && $this->is_list,
            );

            if ($keeps_shape) {
                return new Union([
                    $this->is_non_empty && $shape instanceof TKeyedArray ? $shape->setNonEmpty() : $shape,
                ]);
            }

            if (count($this->properties) > $this->codebase->config->max_shaped_array_size) {
                Perf\Collector::cap('shaped_array.size');
            }

            // a shape too big to keep goes into the generic array
            [$key_type, $value_type] = $shape instanceof TKeyedArray
                ? [$shape->getGenericKeyType(), $shape->getGenericValueType()]
                : $shape->type_params;
            $this->addRest($key_type->getAtomicTypes(), $value_type);
        }

        $type_params = $this->getRestParams();

        if ($type_params === null) {
            return Type::getEmptyArray();
        }

        if ($this->is_list) {
            return $this->is_non_empty ? Type::getNonEmptyList($type_params[1]) : Type::getList($type_params[1]);
        }

        return new Union([$this->is_non_empty ? new TNonEmptyArray($type_params) : new TArray($type_params)]);
    }

    /**
     * A merge that adds no key to its biggest shape keeps that shape whatever its size. One that appends no item
     * returns the union of its arguments' keys, so running it again on its result adds no key: it keeps the shape up
     * to maxShapedArraySize keys.
     *
     * @psalm-capabilities read-props
     */
    private function canKeepShape(): bool
    {
        $size = count($this->properties);

        return $size <= $this->max_shape_size
            || $size < 16
            || ($size < 64 && $size < $this->max_shape_size * 2)
            || (!$this->appends_items && $size <= $this->codebase->config->max_shaped_array_size);
    }

    /**
     * The key and value types of the items whose keys aren't known, null if there are none
     *
     * @return array{Union, Union}|null
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function getRestParams(): ?array
    {
        if ($this->rest_key_types === [] || $this->rest_value_types === []) {
            return null;
        }

        return [
            TypeCombiner::combine($this->rest_key_types, $this->codebase, true),
            TypeCombiner::combine($this->rest_value_types, $this->codebase),
        ];
    }

    /**
     * Sets the type of a key of a shape. Where the shape may not have the key, it keeps the values it has, or those
     * the earlier arrays whose keys aren't known may have under it: such a key is new, as it would replace the known
     * value otherwise. array_merge() appends int keys, so only string keys reach here for it.
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addKnownKey(int|string $key, Union $type): void
    {
        if (($type->flags & Union::POSSIBLY_UNDEFINED) !== 0) {
            $known_type = $this->properties[$key] ?? null;

            if ($known_type !== null) {
                $type = Type::combineUnionTypes(
                    $known_type,
                    $type,
                    $this->codebase,
                    possibly_undefined: ($known_type->flags & Union::POSSIBLY_UNDEFINED) !== 0,
                );
            } else {
                foreach ($this->sources as [$key_type, $value_type]) {
                    if (self::canHoldKey($key_type, $key)) {
                        $type = Type::combineUnionTypes($type, $value_type)->setPossiblyUndefined(true);
                    }
                }
            }
        }

        $this->properties[$key] = $type;
    }

    /**
     * The unknown keys of an array may be any key merged before it that the array does not list. array_merge() appends
     * int keys, so only array_replace() replaces them.
     *
     * @param array{Union, Union} $params the key and value types of the unknown keys
     * @param array<array-key, Union> $listed_keys
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addValueToKnownKeys(array $params, array $listed_keys): void
    {
        [$key_type, $value_type] = $params;

        foreach ($this->properties as $key => $known_type) {
            if (($this->keeps_int_keys || is_string($key))
                && !isset($listed_keys[$key])
                && self::canHoldKey($key_type, $key)
            ) {
                $this->properties[$key] = Type::combineUnionTypes($known_type, $value_type, $this->codebase);
            }
        }
    }

    /**
     * Adds the items of an array under keys that aren't known
     *
     * @param array{Union, Union} $params the key and value types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addSource(array $params): void
    {
        [$key_type, $value_type] = $params;

        $this->sources[] = $params;
        $this->is_list = $this->is_list && $key_type->isInt();
        $this->offsets_unknown = $this->offsets_unknown || ArrayAnalyzer::canHoldAnInt($key_type);

        if (!$this->keeps_int_keys) {
            $key_type = ArrayAnalyzer::getRenumberedKeyType($key_type, new TIntRange(0, null));
        }

        $this->addRest($key_type->getAtomicTypes(), $value_type);
    }

    /**
     * @param array<Atomic> $key_types
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function addRest(array $key_types, Union $value_type): void
    {
        foreach ($key_types as $atomic_type) {
            $this->rest_key_types[] = $atomic_type;
        }

        foreach ($value_type->getAtomicTypes() as $atomic_type) {
            $this->rest_value_types[] = $atomic_type;
        }
    }

    /**
     * Whether a key type can hold the key. PHP casts a key like `'5'` to an int, which a string type may hide. Literal,
     * int range and refined string types can rule a key out, as can the bound of a template; any other type, a
     * class-string among them, may hold it.
     *
     * @param array-key $key
     * @psalm-pure
     */
    public static function canHoldKey(Union $key_type, int|string $key): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $holds_key = self::canHoldKey($atomic_type->as, $key);
            } elseif ($atomic_type instanceof TInt) {
                $holds_key = is_int($key)
                    && (!$atomic_type instanceof TLiteralInt || $atomic_type->value === $key)
                    && (!$atomic_type instanceof TIntRange || $atomic_type->contains($key));
            } elseif (!$atomic_type instanceof TString) {
                $holds_key = true;
            } elseif (is_int($key)) {
                $holds_key = ArrayAnalyzer::mayHideIntKey(new Union([$atomic_type]));
            } elseif ($atomic_type instanceof TLiteralClassString) {
                $holds_key = true;
            } elseif ($atomic_type instanceof TLiteralString) {
                $holds_key = $atomic_type->value === $key;
            } else {
                $refinements = StringRefinement::get($atomic_type);
                $holds_key = $refinements === null
                    || $refinements === 0
                    || ($refinements & ~StringRefinement::getOfValue($key)) === 0;
            }

            if ($holds_key) {
                return true;
            }
        }

        return false;
    }
}

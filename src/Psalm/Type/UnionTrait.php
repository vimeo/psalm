<?php

declare(strict_types=1);

namespace Psalm\Type;

use InvalidArgumentException;
use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\TypeVisitor\CanContainObjectTypeVisitor;
use Psalm\Internal\TypeVisitor\ClasslikeReplacer;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Internal\TypeVisitor\ContainsFromTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\ContainsLiteralVisitor;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\RecursiveUnionCollector;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\StatementsSource;
use Psalm\Storage\FileStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClassStringMap;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEmptyMixed;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNonEmptyNonspecificLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseNumericString;
use Psalm\Type\Atomic\TNonFalsyLowercaseString;
use Psalm\Type\Atomic\TNonspecificLiteralInt;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TVoid;

use function array_all;
use function array_any;
use function array_diff;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_unique;
use function count;
use function explode;
use function implode;
use function in_array;
use function ksort;
use function sort;
use function str_contains;
use function strpos;
use function strtolower;

/**
 * @psalm-immutable
 * @psalm-import-type TProperties from Union
 * @api
 */
trait UnionTrait
{
    /**
     * Constructs a Union instance
     *
     * @param non-empty-array<Atomic>     $types
     * @param TProperties $properties
     * @psalm-mutation-free
     */
    public function __construct(array $types, array $properties = [])
    {
        if ($properties !== []) {
            foreach ($properties as $key => $value) {
                $this->{$key} = $value;
            }
            // a new union is always unchecked, whatever $properties say
            $this->checked = false;
        }

        $keyed_types = [];

        $from_docblock = $this->from_docblock;
        foreach ($types as $type) {
            $key = $type->getKey();
            $keyed_types[$key] = $type;

            if ($type instanceof TLiteralInt) {
                $this->literal_int_types[$key] = $type;
            } elseif ($type instanceof TLiteralString) {
                $this->literal_string_types[$key] = $type;
            } elseif ($type instanceof TLiteralFloat) {
                $this->literal_float_types[$key] = $type;
            } elseif ($type instanceof TClassString
                && ($type->as_type || $type instanceof TTemplateParamClass)
            ) {
                $this->typed_class_strings[$key] = $type;
            } elseif ($type instanceof TNever) {
                $this->explicit_never = true;
            }

            $from_docblock = $from_docblock || $type->from_docblock;
        }

        $this->from_docblock = $from_docblock;
        $this->types = $keyed_types;
    }

    /**
     * The properties that the constructor takes and that differ from their defaults, to make a union of the same
     * atomic types with the same flags.
     *
     * Don't hand get_object_vars() to the constructor instead: it would also copy the type maps and the cached ids,
     * which the constructor does not reset.
     *
     * @return TProperties
     * @psalm-mutation-free
     */
    private function getNonDefaultProperties(): array
    {
        $properties = [];

        if ($this->from_docblock) {
            $properties['from_docblock'] = true;
        }

        if ($this->from_calculation) {
            $properties['from_calculation'] = true;
        }

        if ($this->from_array_key) {
            $properties['from_array_key'] = true;
        }

        if ($this->int_mask_bits !== null) {
            $properties['int_mask_bits'] = $this->int_mask_bits;
        }

        if ($this->from_property) {
            $properties['from_property'] = true;
        }

        if ($this->from_static_property) {
            $properties['from_static_property'] = true;
        }

        if ($this->from_global_state) {
            $properties['from_global_state'] = true;
        }

        if ($this->possibly_filled_by_include) {
            $properties['possibly_filled_by_include'] = true;
        }

        if ($this->possibly_missing_offset) {
            $properties['possibly_missing_offset'] = true;
        }

        if (!$this->initialized) {
            $properties['initialized'] = false;
        }

        if ($this->initialized_class !== null) {
            $properties['initialized_class'] = $this->initialized_class;
        }

        if ($this->failed_reconciliation) {
            $properties['failed_reconciliation'] = true;
        }

        if ($this->ignore_nullable_issues) {
            $properties['ignore_nullable_issues'] = true;
        }

        if ($this->ignore_falsable_issues) {
            $properties['ignore_falsable_issues'] = true;
        }

        if ($this->ignore_isset) {
            $properties['ignore_isset'] = true;
        }

        if ($this->possibly_undefined) {
            $properties['possibly_undefined'] = true;
        }

        if ($this->possibly_undefined_from_try) {
            $properties['possibly_undefined_from_try'] = true;
        }

        if ($this->explicit_never) {
            $properties['explicit_never'] = true;
        }

        if ($this->had_template) {
            $properties['had_template'] = true;
        }

        if ($this->from_template_default) {
            $properties['from_template_default'] = true;
        }

        if ($this->by_ref) {
            $properties['by_ref'] = true;
        }

        if ($this->reference_free) {
            $properties['reference_free'] = true;
        }

        if ($this->closure_state) {
            $properties['closure_state'] = true;
        }

        if (!$this->allow_mutations) {
            $properties['allow_mutations'] = false;
        }

        if (!$this->has_mutations) {
            $properties['has_mutations'] = false;
        }

        if ($this->parent_nodes !== []) {
            $properties['parent_nodes'] = $this->parent_nodes;
        }

        if ($this->propagate_parent_nodes) {
            $properties['propagate_parent_nodes'] = true;
        }

        if ($this->different) {
            $properties['different'] = true;
        }

        return $properties;
    }

    /**
     * @psalm-mutation-free
     * @return non-empty-array<string, Atomic>
     */
    public function getAtomicTypes(): array
    {
        return $this->types;
    }

    /**
     * The id of the type, see getId()
     *
     * @psalm-mutation-free
     */
    public function __toString(): string
    {
        return $this->getId();
    }

    /**
     * @deprecated A union has no key of its own: use getId() to identify a type, and Atomic::getKey() for the slot
     *     of an atomic type in a union. Will be removed in Psalm 8.
     * @psalm-mutation-free
     */
    public function getKey(): string
    {
        $types = [];

        $printed_int = false;
        $printed_float = false;
        $printed_string = false;

        foreach ($this->types as $type) {
            if ($type instanceof TLiteralFloat) {
                if ($printed_float) {
                    continue;
                }

                $types[] = 'float';
                $printed_float = true;
            } elseif ($type instanceof TLiteralString) {
                if ($printed_string) {
                    continue;
                }

                $types[] = 'string';
                $printed_string = true;
            } elseif ($type instanceof TLiteralInt) {
                if ($printed_int) {
                    continue;
                }

                $types[] = 'int';
                $printed_int = true;
            } else {
                $types[] = $type->getKey();
            }
        }

        sort($types);
        return implode('|', $types);
    }

    /**
     * The string that identifies the type (see Atomic::getId()): the ids of its atomic types, sorted and joined by
     * `|`, with a template in parentheses when there are several types (`(T:fn-f as int)|null`)
     *
     * @psalm-mutation-free
     */
    public function getId(bool $exact = true): string
    {
        if ($exact && $this->exact_id) {
            return $this->exact_id;
        } elseif (!$exact && $this->id) {
            return $this->id;
        }

        if (count($this->types) === 1) {
            $id = $this->types[array_key_first($this->types)]->getId($exact);
        } else {
            $types = [];
            foreach ($this->types as $type) {
                $types[] = $type->getId($exact);
            }
            $types = array_unique($types);
            sort($types);

            if (count($types) > 1) {
                foreach ($types as $i => $type) {
                    if (strpos($type, ' as ') && !str_contains($type, '(')) {
                        $types[$i] = '(' . $type . ')';
                    }
                }
            }

            $id = implode('|', $types);
        }

        // a type variable is printed through the bounds it has so far, and later uses add to them
        if ($exact) {
            if (!str_contains($id, '`_')) {
                /** @psalm-suppress ImpurePropertyAssignment, InaccessibleProperty Cache */
                $this->exact_id = $id;
            }
        } else {
            $type_variable_visitor = new ContainsTypeVariableVisitor();
            $type_variable_visitor->traverseArray($this->types);

            if (!$type_variable_visitor->matches()) {
                /** @psalm-suppress ImpurePropertyAssignment, InaccessibleProperty Cache */
                $this->id = $id;
            }
        }

        return $id;
    }

    /**
     * The type as Psalm writes it in the docblocks and stubs it generates, see Atomic::toNamespacedString()
     *
     * @param  array<lowercase-string, string> $aliased_classes
     * @psalm-mutation-free
     */
    public function toNamespacedString(
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $use_phpdoc_format,
    ): string {
        // the alias can't be named out of the class that declares it
        if ($this->recursive_parts !== null) {
            return 'mixed';
        }

        $other_types = [];

        $literal_ints = [];
        $literal_strings = [];

        $has_non_literal_int = false;
        $has_non_literal_string = false;

        foreach ($this->types as $type) {
            $type_string = $type->toNamespacedString($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
            if ($type instanceof TLiteralInt) {
                $literal_ints[] = $type_string;
            } elseif ($type instanceof TLiteralString) {
                $literal_strings[] = $type_string;
            } else {
                if ($type::class === TString::class) {
                    $has_non_literal_string = true;
                } elseif ($type::class === TInt::class) {
                    $has_non_literal_int = true;
                }
                $other_types[] = $type_string;
            }
        }

        if (count($literal_ints) <= 3 && !$has_non_literal_int) {
            $other_types = [...$other_types, ...$literal_ints];
        } else {
            $other_types[] = 'int';
        }

        if (count($literal_strings) <= 3 && !$has_non_literal_string) {
            $other_types = [...$other_types, ...$literal_strings];
        } else {
            $other_types[] = 'string';
        }

        sort($other_types);
        return implode('|', array_unique($other_types));
    }

    /**
     * The type as a native type declaration, see Atomic::toPhpString()
     *
     * @psalm-mutation-free
     * @param  array<lowercase-string, string> $aliased_classes
     */
    public function toPhpString(
        ?string $namespace,
        array   $aliased_classes,
        ?string $this_class,
        int     $analysis_php_version_id,
    ): ?string {
        // mixed contains the other types, and can't be combined with them natively
        if (isset($this->types['mixed'])) {
            return $this->types['mixed']->toPhpString(
                $namespace,
                $aliased_classes,
                $this_class,
                $analysis_php_version_id,
            );
        }

        if (!$this->isSingleAndMaybeNullable()) {
            if ($analysis_php_version_id < 8_00_00) {
                return null;
            }
        } elseif ($analysis_php_version_id < 7_00_00
            || (isset($this->types['null']) && $analysis_php_version_id < 7_01_00)
        ) {
            return null;
        }

        $types = $this->types;

        $nullable = false;

        if (isset($types['null']) && count($types) > 1) {
            unset($types['null']);

            $nullable = true;
        }

        $falsable = false;

        if (isset($types['false']) && count($types) > 1) {
            unset($types['false']);

            $falsable = true;
        }

        $php_types = [];
        $class_types = [];
        $iterable_types = ['array'];

        foreach ($types as $atomic_type) {
            $php_type = $atomic_type->toPhpString(
                $namespace,
                $aliased_classes,
                $this_class,
                $analysis_php_version_id,
            );

            if (!$php_type) {
                return null;
            }

            if ($atomic_type instanceof TNamedObject && $php_type !== 'object') {
                $class_types[] = $php_type;

                if ($atomic_type->value === 'Traversable' || isset($atomic_type->extra_types['Traversable'])) {
                    $iterable_types[] = $php_type;
                }
            }

            // array-key is declared int|string
            foreach (explode('|', $php_type) as $php_member_type) {
                $php_types[] = $php_member_type;
            }
        }

        // PHP rejects a class next to `object`, and `array` or `Traversable` next to `iterable`
        if (in_array('object', $php_types, true)) {
            $php_types = array_diff($php_types, $class_types);
        }
        if (in_array('iterable', $php_types, true)) {
            $php_types = array_diff($php_types, $iterable_types);
        }

        $php_types = array_unique($php_types);

        // PHP rejects a member whose classes include all those of another member: `Foo|(Foo&Countable)`
        $class_sets = [];
        foreach ($php_types as $i => $php_type) {
            $class_sets[$i] = explode('&', strtolower($php_type));
        }
        foreach ($class_sets as $i => $classes) {
            foreach ($class_sets as $j => $other_classes) {
                if ($j !== $i
                    && (count($other_classes) < count($classes) || $j < $i)
                    && !array_diff($other_classes, $classes)
                ) {
                    unset($php_types[$i]);
                    break;
                }
            }
        }

        if (count($php_types) > 1 || $nullable || $falsable) {
            foreach ($php_types as $i => $php_type) {
                if (str_contains($php_type, '&')) {
                    // an intersection in a union is a DNF type
                    if ($analysis_php_version_id < 8_02_00) {
                        return null;
                    }

                    $php_types[$i] = '(' . $php_type . ')';
                }
            }
        }

        if ($falsable) {
            if ($nullable) {
                $php_types['null'] = 'null';
            }
            $php_types['false'] = 'false';
            ksort($php_types);
            return implode('|', array_unique($php_types));
        }

        if ($analysis_php_version_id < 8_00_00) {
            return ($nullable ? '?' : '') . implode('|', array_unique($php_types));
        }
        if ($nullable) {
            $php_types['null'] = 'null';
        }
        return implode('|', array_unique($php_types));
    }

    /**
     * @psalm-mutation-free
     */
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        if (isset($this->types['mixed'])) {
            return $this->types['mixed']->canBeFullyExpressedInPhp($analysis_php_version_id);
        }

        if ($analysis_php_version_id < 7_00_00
            || (!$this->isSingleAndMaybeNullable() && $analysis_php_version_id < 8_00_00)
        ) {
            return false;
        }

        $types = $this->types;

        if (isset($types['null']) && count($types) > 1) {
            if ($analysis_php_version_id < 7_01_00) {
                return false;
            }

            unset($types['null']);
        }

        if (isset($types['false']) && count($types) > 1) {
            unset($types['false']);
        }

        foreach ($types as $t) {
            if (!$t->canBeFullyExpressedInPhp($analysis_php_version_id)) {
                return false;
            }

            if (count($this->types) > 1
                && $analysis_php_version_id < 8_02_00
                && $t instanceof TNamedObject
                && $t->extra_types
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasType(string $type_string): bool
    {
        return isset($this->types[$type_string]);
    }

    /**
     * Whether the type holds a union of array shapes that are kept apart.
     *
     * @psalm-mutation-free
     */
    public function hasDisjointShapes(): bool
    {
        return isset($this->types['array'])
            && $this->types['array'] instanceof TKeyedArray
            && $this->types['array']->hasDisjointMembers();
    }

    /**
     * @psalm-mutation-free
     */
    public function hasArray(): bool
    {
        return isset($this->types['array']);
    }

    /**
     * @return TArray|TKeyedArray|TClassStringMap
     */
    public function getArray(): Atomic
    {
        return $this->types['array'];
    }

    /**
     * @psalm-mutation-free
     */
    public function hasIterable(): bool
    {
        return isset($this->types['iterable']);
    }

    /**
     * @psalm-mutation-free
     * @psalm-api
     */
    public function hasIterableType(Codebase $codebase): bool
    {
        if (isset($this->types['iterable'])) {
            return true;
        }
        foreach ($this->types as $t) {
            if ($t->isIterable($codebase)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasList(): bool
    {
        return isset($this->types['array'])
            && $this->types['array'] instanceof TKeyedArray
            && $this->types['array']->is_list;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasClassStringMap(): bool
    {
        return isset($this->types['array']) && $this->types['array'] instanceof TClassStringMap;
    }

    /**
     * @psalm-mutation-free
     */
    public function isTemplatedClassString(): bool
    {
        if (!$this->isSingleAtomic()) {
            return false;
        }
        $has = false;
        foreach ($this->types as $t) {
            if ($t instanceof TTemplateParamClass) {
                if ($has) {
                    return false;
                }
                $has = true;
            }
        }
        return $has;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasArrayAccessInterface(Codebase $codebase): bool
    {
        foreach ($this->types as $t) {
            if ($t->hasArrayAccessInterface($codebase)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the union names a type alias that has not been expanded yet.
     *
     * @psalm-mutation-free
     */
    public function hasTypeAlias(): bool
    {
        foreach ($this->types as $t) {
            if ($t instanceof TTypeAlias) {
                return true;
            }
        }
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasCallableType(): bool
    {
        foreach ($this->types as $t) {
            if ($t instanceof TCallable || $t instanceof TClosure) {
                return true;
            }
        }
        return false;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TCallable>
     */
    public function getCallableTypes(): array
    {
        return array_filter(
            $this->types,
            static fn($type): bool => $type instanceof TCallable,
        );
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TClosure>
     */
    public function getClosureTypes(): array
    {
        return array_filter(
            $this->types,
            static fn($type): bool => $type instanceof TClosure,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function hasObject(): bool
    {
        return isset($this->types['object']);
    }

    /**
     * Whether the value holds no object: only scalars and arrays of them, not even a closure or an iterator
     *
     * @psalm-mutation-free
     */
    public function holdsNoObject(): bool
    {
        return $this->recursive_parts === null
            ? $this->layerHoldsNoObject(false)
            : array_all(
                RecursiveUnionCollector::collect($this),
                static fn(Union $layer): bool => $layer->layerHoldsNoObject(true),
            );
    }

    /**
     * @psalm-pure
     */
    private static function itemHoldsNoObject(Union $item, bool $is_layer): bool
    {
        return $is_layer
            ? $item->getRecursiveParts() !== null || $item->layerHoldsNoObject(true)
            : $item->holdsNoObject();
    }

    /**
     * @internal
     * @param bool $is_layer whether the recursive unions this one holds are read apart, see holdsNoObject()
     * @psalm-mutation-free
     */
    public function layerHoldsNoObject(bool $is_layer): bool
    {
        foreach ($this->types as $type) {
            if ($type instanceof TArray) {
                if (!self::itemHoldsNoObject($type->type_params[1], $is_layer)) {
                    return false;
                }
            } elseif ($type instanceof TKeyedArray) {
                foreach ($type->properties as $property) {
                    if (!self::itemHoldsNoObject($property, $is_layer)) {
                        return false;
                    }
                }

                if ($type->fallback_params !== null
                    && !self::itemHoldsNoObject($type->fallback_params[1], $is_layer)
                ) {
                    return false;
                }
            } elseif (!$type instanceof Scalar
                && !$type instanceof TEnumCase
                && !$type instanceof TNull
                && !$type instanceof TVoid
                && !$type instanceof TNever
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasObjectType(): bool
    {
        foreach ($this->types as $type) {
            if ($type->isObjectType()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function canContainObjectType(Codebase $codebase): bool
    {
        $object_type_visitor = new CanContainObjectTypeVisitor($codebase);

        $object_type_visitor->traverseArray($this->types);

        return $object_type_visitor->matches();
    }

    /**
     * @psalm-mutation-free
     */
    public function isObjectType(): bool
    {
        foreach ($this->types as $type) {
            if (!$type->isObjectType()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNamedObjectType(): bool
    {
        foreach ($this->types as $type) {
            if ($type->isNamedObjectType()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function isStaticObject(): bool
    {
        foreach ($this->types as $type) {
            if (!$type instanceof TNamedObject
                || !$type->is_static
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasStaticObject(): bool
    {
        foreach ($this->types as $type) {
            if ($type instanceof TNamedObject
                && $type->is_static
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function isNullable(): bool
    {
        if (isset($this->types['null'])) {
            return true;
        }

        foreach ($this->types as $type) {
            if ($type instanceof TTemplateParam && $type->canBeNull()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function isFalsable(): bool
    {
        if (isset($this->types['false'])) {
            return true;
        }

        foreach ($this->types as $type) {
            if ($type instanceof TTemplateParam && $type->canBeFalse()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasBool(): bool
    {
        return isset($this->types['bool']) || isset($this->types['false']) || isset($this->types['true']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNull(): bool
    {
        return isset($this->types['null']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasString(): bool
    {
        foreach ($this->types as $type) {
            if ($type instanceof TString || $type instanceof TArrayKey) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLowercaseString(): bool
    {
        return (isset($this->types['string'])
                && ($this->types['string'] instanceof TLowercaseString
                    || $this->types['string'] instanceof TNonEmptyLowercaseString
                    || $this->types['string'] instanceof TNonFalsyLowercaseString))
            || (isset($this->types['numeric-string'])
                && ($this->types['numeric-string'] instanceof TLowercaseNumericString
                    || $this->types['numeric-string'] instanceof TNonFalsyLowercaseNumericString));
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralClassString(): bool
    {
        return count($this->typed_class_strings) > 0;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasInt(): bool
    {
        if (isset($this->types['int']) || isset($this->types['array-key']) || $this->literal_int_types) {
            return true;
        }
        foreach ($this->types as $t) {
            if ($t instanceof TIntRange) {
                return true;
            }
        }
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasArrayKey(): bool
    {
        return isset($this->types['array-key']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasFloat(): bool
    {
        return isset($this->types['float']) || $this->literal_float_types;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasScalar(): bool
    {
        return isset($this->types['scalar']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNumeric(): bool
    {
        return isset($this->types['numeric']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasScalarType(): bool
    {
        return isset($this->types['int'])
            || isset($this->types['float'])
            || isset($this->types['string'])
            || isset($this->types['class-string'])
            || isset($this->types['trait-string'])
            || isset($this->types['bool'])
            || isset($this->types['false'])
            || isset($this->types['true'])
            || isset($this->types['numeric'])
            || isset($this->types['numeric-string'])
            || $this->literal_int_types
            || $this->literal_float_types
            || $this->literal_string_types
            || $this->typed_class_strings;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasTemplate(): bool
    {
        foreach ($this->types as $t) {
            if ($t instanceof TTemplateParam) {
                return true;
            }

            if ($t instanceof TNamedObject) {
                foreach ($t->extra_types as $sub) {
                    if ($sub instanceof TTemplateParam) {
                        return true;
                    }
                }
            }
            if ($t instanceof TIntersection
                && array_any($t->types, static fn(Union $type): bool => $type->hasTemplate())
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a template of the type is bounded by `mixed`, directly or through another template, and so takes null.
     * isNullable() tells about a template whose bound has null.
     *
     * @psalm-mutation-free
     */
    public function hasUnconstrainedMixedTemplate(): bool
    {
        foreach ($this->types as $type) {
            // a template intersected with a class is an object
            if ($type instanceof TTemplateParam
                && array_all(
                    [$type, ...$type->extra_types],
                    static fn(Atomic $part): bool => $part instanceof TTemplateParam
                        && ($part->as->hasUnconstrainedMixed() || $part->as->hasUnconstrainedMixedTemplate()),
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasConditional(): bool
    {
        foreach ($this->types as $t) {
            if ($t instanceof TConditional) {
                return true;
            }
        }
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasTemplateOrStatic(): bool
    {
        foreach ($this->types as $t) {
            if ($t instanceof TTemplateParam) {
                return true;
            }
            if ($t instanceof TNamedObject) {
                if ($t->is_static) {
                    return true;
                }
                foreach ($t->extra_types as $sub) {
                    if ($sub instanceof TTemplateParam) {
                        return true;
                    }
                }
            }
            if ($t instanceof TIntersection
                && array_any($t->types, static fn(Union $type): bool => $type->hasTemplateOrStatic())
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the type is a plain `mixed`, not a `non-empty-mixed`, which doesn't take a falsy value
     *
     * @psalm-mutation-free
     */
    public function hasUnconstrainedMixed(): bool
    {
        $mixed = $this->types['mixed'] ?? null;

        return $mixed !== null && !$mixed instanceof TNonEmptyMixed && !$mixed instanceof TEmptyMixed;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasMixed(): bool
    {
        return isset($this->types['mixed']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isMixed(bool $check_templates = false): bool
    {
        if ($this->recursive_parts !== null) {
            return false;
        }

        foreach ($this->types as $key => $t) {
            if ($key === 'mixed' || $t instanceof TMixed) {
                continue;
            }
            if ($check_templates
                && $t instanceof TTemplateParam
                && $t->as->isMixed()
            ) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmptyMixed(): bool
    {
        return isset($this->types['mixed'])
            && $this->types['mixed'] instanceof TEmptyMixed
            && count($this->types) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isVanillaMixed(): bool
    {
        if ($this->recursive_parts !== null) {
            return false;
        }

        return isset($this->types['mixed'])
            && $this->types['mixed']::class === TMixed::class
            && !$this->types['mixed']->from_loop_isset
            && count($this->types) === 1;
    }

    /**
     * Whether the type is the `mixed` of a value known to be a number
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isMixedNumber(): bool
    {
        return isset($this->types['mixed'])
            && $this->types['mixed'] instanceof TMixed
            && $this->types['mixed']->is_number
            && count($this->types) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isArrayKey(): bool
    {
        return isset($this->types['array-key']) && count($this->types) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isNull(): bool
    {
        return count($this->types) === 1 && isset($this->types['null']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isFalse(): bool
    {
        return count($this->types) === 1 && isset($this->types['false']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isAlwaysFalsy(): bool
    {
        foreach ($this->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type->isFalsy()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isTrue(): bool
    {
        return count($this->types) === 1 && isset($this->types['true']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isAlwaysTruthy(): bool
    {
        if ($this->possibly_undefined || $this->possibly_undefined_from_try) {
            return false;
        }

        foreach ($this->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type->isTruthy()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function isVoid(): bool
    {
        return isset($this->types['void']) && count($this->types) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isNever(): bool
    {
        if ($this->recursive_parts !== null) {
            return false;
        }

        return isset($this->types['never']) && count($this->types) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isGenerator(): bool
    {
        return count($this->types) === 1
            && (($single_type = $this->types[array_key_first($this->types)]) instanceof TNamedObject)
            && ($single_type->value === 'Generator');
    }

    /**
     * Whether the union holds exactly one atomic type, which getSingleAtomic() then returns
     *
     * @psalm-mutation-free
     */
    public function isSingleAtomic(): bool
    {
        return count($this->types) === 1;
    }

    /**
     * Whether the union is one type once its literals are grouped by kind: `1|2` and `A::class|B::class` are single,
     * but getSingleAtomic() then returns only their first literal
     *
     * @deprecated use isSingleAtomic() before getSingleAtomic(), or allIntLiterals(), allStringLiterals() and
     *     allFloatLiterals() for a union of literals. It will be removed in Psalm 8.
     * @psalm-mutation-free
     */
    public function isSingle(): bool
    {
        return $this->countTypesWithLiteralsGroupedByKind() === 1;
    }

    /**
     * Whether PHP writes the union as one type besides `null`: literals are written as their kind (`4|20` is `int`)
     *
     * @psalm-mutation-free
     */
    public function isSingleAndMaybeNullable(): bool
    {
        return $this->countTypesWithLiteralsGroupedByKind() - (int) isset($this->types['null']) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    private function countTypesWithLiteralsGroupedByKind(): int
    {
        $type_count = count($this->types);

        foreach ([$this->literal_int_types, $this->literal_string_types, $this->literal_float_types] as $literals) {
            if ($literals !== []) {
                $type_count -= count($literals) - 1;
            }
        }

        return $type_count;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is an int
     */
    public function isInt(bool $check_templates = false): bool
    {
        foreach ($this->types as $type) {
            if (!($type instanceof TInt
                || ($check_templates
                    && $type instanceof TTemplateParam
                    && $type->as->isInt()
                )
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a float
     */
    public function isFloat(): bool
    {
        if ($this->types === []) {
            return false;
        }

        foreach ($this->types as $type) {
            if (!$type instanceof TFloat) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a string
     */
    public function isString(bool $check_templates = false): bool
    {
        foreach ($this->types as $type) {
            if (!($type instanceof TString
                || ($check_templates
                    && $type instanceof TTemplateParam
                    && $type->as->isString()
                ))
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a string
     */
    public function isNonEmptyString(bool $check_templates = false): bool
    {
        foreach ($this->types as $type) {
            if (!($type instanceof TNonEmptyString
                    || $type instanceof TNonEmptyNonspecificLiteralString
                    || ($type instanceof TLiteralString && $type->value !== '')
                    || ($check_templates
                        && $type instanceof TTemplateParam
                        && $type->as->isNonEmptyString()
                    )
                )
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a boolean
     */
    public function isBool(): bool
    {
        foreach ($this->types as $type) {
            if (!$type instanceof TBool) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is an array
     */
    public function isArray(): bool
    {
        foreach ($this->types as $type) {
            if (!($type instanceof TArray || $type instanceof TKeyedArray || $type instanceof TClassStringMap)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a string literal with only one possible value
     */
    public function isSingleStringLiteral(): bool
    {
        return count($this->types) === 1 && count($this->literal_string_types) === 1;
    }


    /**
     * @psalm-mutation-free
     * @return bool true if this type is a safe operand for string concatenation (int|string|array-key)
     */
    public function isConcatSafe(): bool
    {
        foreach ($this->types as $type) {
            if (!($type instanceof TInt)
            && !($type instanceof TString)
            && !($type instanceof TArrayKey)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @throws InvalidArgumentException if isSingleStringLiteral is false
     * @psalm-mutation-free
     * @return TLiteralString the only string literal represented by this union type
     */
    public function getSingleStringLiteral(): TLiteralString
    {
        if (count($this->types) !== 1 || count($this->literal_string_types) !== 1) {
            throw new InvalidArgumentException('Not a string literal');
        }

        return $this->literal_string_types[array_key_first($this->literal_string_types)];
    }

    /**
     * @psalm-mutation-free
     */
    public function allStringLiterals(): bool
    {
        foreach ($this->types as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralString) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function allIntLiterals(): bool
    {
        foreach ($this->types as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralInt) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function allFloatLiterals(): bool
    {
        foreach ($this->types as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralFloat) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     * @psalm-assert-if-true array<
     *     array-key,
     *     TLiteralString|TLiteralInt|TLiteralFloat|TFalse|TTrue
     * > $this->getAtomicTypes()
     */
    public function allSpecificLiterals(): bool
    {
        foreach ($this->types as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralString
                && !$atomic_key_type instanceof TLiteralInt
                && !$atomic_key_type instanceof TLiteralFloat
                && !$atomic_key_type instanceof TFalse
                && !$atomic_key_type instanceof TTrue
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     * @psalm-assert-if-true array<
     *     array-key,
     *     TLiteralString|TLiteralInt|TLiteralFloat|TNonspecificLiteralString|TNonSpecificLiteralInt|TFalse|TTrue
     * > $this->getAtomicTypes()
     */
    public function allLiterals(): bool
    {
        foreach ($this->types as $atomic_key_type) {
            if (!$atomic_key_type instanceof TLiteralString
                && !$atomic_key_type instanceof TLiteralInt
                && !$atomic_key_type instanceof TLiteralFloat
                && !$atomic_key_type instanceof TNonspecificLiteralString
                && !$atomic_key_type instanceof TNonspecificLiteralInt
                && !$atomic_key_type instanceof TFalse
                && !$atomic_key_type instanceof TTrue
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralValue(): bool
    {
        return $this->literal_int_types
            || $this->literal_string_types
            || $this->literal_float_types
            || isset($this->types['false'])
            || isset($this->types['true']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isSingleLiteral(): bool
    {
        return count($this->types) === 1
            && count($this->literal_int_types)
                + count($this->literal_string_types)
                + count($this->literal_float_types) === 1
        ;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSingleLiteral(): TLiteralInt|TLiteralString|TLiteralFloat
    {
        if ($this->isSingleLiteral()) {
            if ($this->literal_int_types) {
                return $this->literal_int_types[array_key_first($this->literal_int_types)];
            }

            if ($this->literal_string_types) {
                return $this->literal_string_types[array_key_first($this->literal_string_types)];
            }

            if ($this->literal_float_types) {
                return $this->literal_float_types[array_key_first($this->literal_float_types)];
            }
        }

        throw new InvalidArgumentException("Not a single literal");
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralString(): bool
    {
        return count($this->literal_string_types) > 0;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralInt(): bool
    {
        return count($this->literal_int_types) > 0;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is an int literal with only one possible value
     */
    public function isSingleIntLiteral(): bool
    {
        return count($this->types) === 1 && count($this->literal_int_types) === 1;
    }

    /**
     * @throws InvalidArgumentException if isSingleIntLiteral is false
     * @psalm-mutation-free
     * @return TLiteralInt the only int literal represented by this union type
     */
    public function getSingleIntLiteral(): TLiteralInt
    {
        if (count($this->types) !== 1 || count($this->literal_int_types) !== 1) {
            throw new InvalidArgumentException('Not an int literal');
        }

        return $this->literal_int_types[array_key_first($this->literal_int_types)];
    }

    /**
     * @param  array<string>    $suppressed_issues
     * @param  array<string, bool> $phantom_classes
     */
    public function check(
        StatementsSource $source,
        CodeLocation $code_location,
        array $suppressed_issues,
        array $phantom_classes = [],
        bool $inferred = true,
        bool $inherited = false,
        bool $prevent_template_covariance = false,
        ?Context $context = null,
    ): bool {
        if ($this->checked) {
            return true;
        }

        $checker = new TypeChecker(
            $source,
            $code_location,
            $suppressed_issues,
            $phantom_classes,
            $inferred,
            $inherited,
            $prevent_template_covariance ? TemplateVariance::Contravariant : null,
            $context,
        );

        return $checker->check($this);
    }

    /**
     * @param  array<string, mixed> $phantom_classes
     */
    public function queueClassLikesForScanning(
        Codebase $codebase,
        ?FileStorage $file_storage = null,
        array $phantom_classes = [],
    ): void {
        $scanner_visitor = new TypeScanner(
            $codebase->scanner,
            $file_storage,
            $phantom_classes,
        );

        $scanner_visitor->traverseArray($this->types);
    }

    /**
     * @param  lowercase-string $fq_class_like_name
     * @psalm-mutation-free
     */
    public function containsClassLike(string $fq_class_like_name): bool
    {
        $classlike_visitor = new ContainsClassLikeVisitor($fq_class_like_name);

        $classlike_visitor->traverseArray($this->types);

        return $classlike_visitor->matches();
    }

    /**
     * @return static
     */
    public function replaceClassLike(string $old, string $new): self
    {
        $type = $this;
        (new ClasslikeReplacer(
            $old,
            $new,
        ))->traverse($type);
        return $type;
    }

    /** @psalm-mutation-free */
    public function containsAnyLiteral(): bool
    {
        $literal_visitor = new ContainsLiteralVisitor();

        $literal_visitor->traverseArray($this->types);

        return $literal_visitor->matches();
    }

    /**
     * @psalm-mutation-free
     * @return list<TTemplateParam>
     */
    public function getTemplateTypes(): array
    {
        $template_type_collector = new TemplateTypeCollector();

        $template_type_collector->traverseArray($this->types);

        return $template_type_collector->getTemplateTypes();
    }

    /**
     * The ids of $parent_nodes, with those of nodes narrowed to a scalar (see
     * DataFlowNode::getForNarrowingToScalar()) replaced by the ids of the nodes they narrow, or null
     * if there is none of those.
     *
     * @param array<string, DataFlowNode> $parent_nodes
     * @return list<array-key>|null
     * @psalm-pure
     */
    private static function getParentNodeIdsWithoutNarrowing(array $parent_nodes): ?array
    {
        $parent_node_ids = [];
        $has_narrowing = false;

        foreach ($parent_nodes as $parent_node_id => $parent_node) {
            $narrowed_node_id = $parent_node->getNarrowedNodeId();

            if ($narrowed_node_id !== null) {
                $parent_node_id = $narrowed_node_id;
                $has_narrowing = true;
            }

            $parent_node_ids[$parent_node_id] = true;
        }

        return $has_narrowing ? array_keys($parent_node_ids) : null;
    }

    /**
     * @psalm-mutation-free
     */
    public function equals(
        self $other_type,
        bool $ensure_source_equality = true,
        bool $ensure_parent_node_equality = true,
        bool $ensure_possibly_undefined_equality = true,
    ): bool {
        if ($other_type === $this) {
            return true;
        }

        if ($other_type->id && $this->id && $other_type->id !== $this->id) {
            return false;
        }

        if ($other_type->exact_id && $this->exact_id && $other_type->exact_id !== $this->exact_id) {
            return false;
        }

        if ($this->possibly_undefined !== $other_type->possibly_undefined && $ensure_possibly_undefined_equality) {
            return false;
        }

        if ($this->had_template !== $other_type->had_template) {
            return false;
        }

        if ($this->possibly_undefined_from_try !== $other_type->possibly_undefined_from_try) {
            return false;
        }

        if ($this->from_calculation !== $other_type->from_calculation) {
            return false;
        }

        if ($this->initialized !== $other_type->initialized) {
            return false;
        }

        if ($this->possibly_filled_by_include !== $other_type->possibly_filled_by_include) {
            return false;
        }

        if ($ensure_source_equality && $this->from_docblock !== $other_type->from_docblock) {
            return false;
        }

        if ($ensure_source_equality
            && ($this->reference_free !== $other_type->reference_free
                || $this->closure_state !== $other_type->closure_state)
        ) {
            return false;
        }

        $recursive = $this->recursive_parts !== null || $other_type->recursive_parts !== null;

        if ($recursive ? $this->getId() !== $other_type->getId() : count($this->types) !== count($other_type->types)) {
            return false;
        }

        if ($ensure_parent_node_equality && $this->parent_nodes !== $other_type->parent_nodes) {
            // A value narrowed to a type that cannot carry taints only hides its parent nodes from
            // the taint graph (see Reconciler): its data flow is the same.
            $parent_node_ids = self::getParentNodeIdsWithoutNarrowing($this->parent_nodes);
            $other_parent_node_ids = self::getParentNodeIdsWithoutNarrowing($other_type->parent_nodes);

            if (($parent_node_ids === null && $other_parent_node_ids === null)
                || ($parent_node_ids ?? array_keys($this->parent_nodes))
                    !== ($other_parent_node_ids ?? array_keys($other_type->parent_nodes))
            ) {
                return false;
            }
        }

        if ($this->different || $other_type->different) {
            return false;
        }

        if ($recursive) {
            return true;
        }

        $other_atomic_types = $other_type->types;

        foreach ($this->types as $key => $atomic_type) {
            if (!isset($other_atomic_types[$key])) {
                return false;
            }

            if (!$atomic_type->equals($other_atomic_types[$key], $ensure_source_equality)
                || $atomic_type->from_type_variable !== $other_atomic_types[$key]->from_type_variable
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the other union, possibly another object, has the same atomic types, flags and data-flow nodes
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isSameAs(self $other): bool
    {
        return $this === $other
            || ($this->getNonDefaultProperties() === $other->getNonDefaultProperties()
                && $this->hasSameTypesAs($other));
    }

    /**
     * @internal
     * @psalm-mutation-free
     */
    public function hasSameTypesAs(self $other): bool
    {
        if ($this->recursive_parts !== null || $other->recursive_parts !== null) {
            // ids leave out the data-flow nodes of the types next to the aliases
            return $this->getId() === $other->getId()
                && ($this->recursive_parts === null || $other->recursive_parts === null || array_all(
                    $this->recursive_parts,
                    static fn(Atomic $part, int $i): bool => isset($other->recursive_parts[$i])
                        && $part->isSameAs($other->recursive_parts[$i]),
                ));
        }

        if ($this->types === $other->types) {
            return true;
        }

        if (count($this->types) !== count($other->types)) {
            return false;
        }

        foreach ($this->types as $key => $type) {
            $other_type = $other->types[$key] ?? null;

            if ($other_type === null || !$type->isSameAs($other_type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralString>
     */
    public function getLiteralStrings(): array
    {
        return $this->literal_string_types;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralInt>
     */
    public function getLiteralInts(): array
    {
        return $this->literal_int_types;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TIntRange>
     */
    public function getRangeInts(): array
    {
        $ranges = [];
        foreach ($this->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TIntRange) {
                $ranges[$atomic->getKey()] = $atomic;
            }
        }

        return $ranges;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralFloat>
     */
    public function getLiteralFloats(): array
    {
        return $this->literal_float_types;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a float literal with only one possible value
     */
    public function isSingleFloatLiteral(): bool
    {
        return count($this->types) === 1 && count($this->literal_float_types) === 1;
    }

    /**
     * @psalm-mutation-free
     * @throws InvalidArgumentException if isSingleFloatLiteral is false
     * @return TLiteralFloat the only float literal represented by this union type
     */
    public function getSingleFloatLiteral(): TLiteralFloat
    {
        if (count($this->types) !== 1 || count($this->literal_float_types) !== 1) {
            throw new InvalidArgumentException('Not a float literal');
        }

        return $this->literal_float_types[array_key_first($this->literal_float_types)];
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralFloat(): bool
    {
        return count($this->literal_float_types) > 0;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSingleAtomic(): Atomic
    {
        return $this->types[array_key_first($this->types)];
    }

    /**
     * @psalm-api
     * @psalm-mutation-free
     */
    public function isEmptyArray(): bool
    {
        return count($this->types) === 1
            && isset($this->types['array'])
            && $this->types['array'] instanceof TArray
            && $this->types['array']->isEmptyArray();
    }

    /**
     * @psalm-mutation-free
     */
    public function isUnionEmpty(): bool
    {
        return $this->types === [];
    }

    /**
     * Whether the value may be something else than the types say (see Atomic::$from_type_variable)
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isFromTypeVariable(): bool
    {
        foreach ($this->types as $atomic) {
            if ($atomic->isFromTypeVariable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the value, or what it holds, may be something else than the types say
     *
     * @internal
     * @psalm-mutation-free
     */
    public function containsFromTypeVariable(): bool
    {
        $visitor = new ContainsFromTypeVariableVisitor();
        $visitor->traverseArray($this->types);

        return $visitor->matches();
    }

    /**
     * The taints of user input a value of this type can't hold
     *
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     */
    public function getTaintsToRemove(int $input_taints): int
    {
        if ($this->recursive_parts === null) {
            return $this->getTaintsToRemoveOfLayer($input_taints, false);
        }

        $taints_to_remove = $input_taints;
        foreach (RecursiveUnionCollector::collect($this) as $layer) {
            $taints_to_remove &= $layer->getTaintsToRemoveOfLayer($input_taints, true);
        }

        return $taints_to_remove;
    }

    /**
     * @internal
     * @param bool $is_layer whether the recursive unions this one holds are read apart, see getTaintsToRemove()
     */
    public function getTaintsToRemoveOfLayer(int $input_taints, bool $is_layer): int
    {
        // a value has a taint only if every type it can have holds it
        $taints_to_remove = $input_taints;
        foreach ($this->types as $atomic) {
            $taints_to_remove &= self::getAtomicTaintsToRemove($atomic, $input_taints, $is_layer);
            if ($taints_to_remove === 0) {
                break;
            }
        }

        // what can't hold text can't hold the digits user input is encoded as either
        if (($taints_to_remove & TaintKind::INPUT_HTML) !== 0) {
            $taints_to_remove |= TaintKind::ENCODED_INPUT;
        }

        return $taints_to_remove;
    }

    /**
     * @psalm-pure
     */
    private static function getItemTaintsToRemove(Union $item, int $input_taints, bool $is_layer): int
    {
        if (!$is_layer) {
            return $item->getTaintsToRemove($input_taints);
        }

        return $item->getRecursiveParts() === null
            ? $item->getTaintsToRemoveOfLayer($input_taints, true)
            : $input_taints;
    }

    /**
     * @psalm-pure
     */
    private static function getAtomicTaintsToRemove(Atomic $atomic, int $input_taints, bool $is_layer = false): int
    {
        if ($atomic->isFromTypeVariable()) {
            return 0;
        }

        // the value of a template is always within its bound
        if ($atomic instanceof TTemplateParam) {
            return self::getItemTaintsToRemove($atomic->as, $input_taints, $is_layer);
        }

        // a value the code wrote, or null, cannot hold what the client sends
        if ($atomic instanceof TLiteralString
            || $atomic instanceof TNonspecificLiteralString
            || $atomic instanceof TLiteralInt
            || $atomic instanceof TLiteralFloat
            || $atomic instanceof TTrue
            || $atomic instanceof TFalse
            || $atomic instanceof TNull
        ) {
            return $input_taints;
        }

        // numeric types can't be tainted (except sleep & the custom taints not added to `input`), neither can bool
        if ($atomic instanceof TInt || $atomic instanceof TFloat) {
            return $input_taints & ~TaintKind::NUMERIC_ONLY;
        }

        // a numeric string can also hold whitespace, such as a newline
        if ($atomic instanceof TNumeric || $atomic instanceof TNumericString) {
            return $input_taints & ~(TaintKind::NUMERIC_ONLY | TaintKind::INPUT_SHELL | TaintKind::INPUT_HEADER);
        }

        if ($atomic instanceof TBool) {
            return $input_taints & ~TaintKind::BOOL_ONLY;
        }

        // a plain string can't carry a NoSQL query (only arrays/objects can),
        // so casting user input to string escapes the nosql taint
        if ($atomic instanceof TString) {
            return TaintKind::ARRAY_ONLY;
        }

        // neither can any other scalar, such as scalar or array-key
        if ($atomic instanceof Scalar) {
            return TaintKind::ARRAY_ONLY;
        }

        // nor a BSON value: the driver stores it as that BSON type, never as a document that could hold an operator.
        // These classes are final, unlike their interfaces, which a class of the code can implement and then be stored
        // as the document of its properties. A regex or JavaScript code chooses what matches, and a Document or a
        // PackedArray is a document, so those keep it.
        if ($atomic instanceof TNamedObject) {
            return match (strtolower($atomic->value)) {
                'mongodb\\bson\\objectid',
                'mongodb\\bson\\utcdatetime',
                'mongodb\\bson\\decimal128',
                'mongodb\\bson\\int64',
                'mongodb\\bson\\binary',
                'mongodb\\bson\\timestamp',
                'mongodb\\bson\\minkey',
                'mongodb\\bson\\maxkey' => TaintKind::ARRAY_ONLY,
                default => 0,
            };
        }

        // an array holds what its keys and its values can hold: the keys of an array shape are written by the code
        if ($atomic instanceof TKeyedArray) {
            $taints_to_remove = $input_taints;
            foreach ($atomic->properties as $property) {
                $taints_to_remove &= self::getItemTaintsToRemove($property, $input_taints, $is_layer);
            }

            if ($atomic->fallback_params !== null) {
                $taints_to_remove &= self::getArrayKeyTaintsToRemove($atomic->fallback_params[0], $input_taints)
                    & self::getItemTaintsToRemove($atomic->fallback_params[1], $input_taints, $is_layer);
            }

            return $taints_to_remove;
        }

        if ($atomic instanceof TArray) {
            return self::getArrayKeyTaintsToRemove($atomic->type_params[0], $input_taints)
                & self::getItemTaintsToRemove($atomic->type_params[1], $input_taints, $is_layer);
        }

        return 0;
    }

    /**
     * Unlike a string value, a string key can carry a NoSQL query operator.
     *
     * @psalm-pure
     */
    private static function getArrayKeyTaintsToRemove(Union $key_type, int $input_taints): int
    {
        $taints_to_remove = $input_taints;
        foreach ($key_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TLiteralString || $atomic instanceof TNever) {
                continue;
            }

            if (!$atomic instanceof TInt) {
                return 0;
            }

            $taints_to_remove &= $input_taints & ~TaintKind::NUMERIC_ONLY;
        }

        return $taints_to_remove;
    }
    #[Override]
    public function visit(TypeVisitor $visitor): bool
    {
        foreach ($this->types as $type) {
            if ($visitor->traverse($type) === false) {
                return false;
            }
        }

        return true;
    }
}

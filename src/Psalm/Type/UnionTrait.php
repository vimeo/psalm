<?php

declare(strict_types=1);

namespace Psalm\Type;

use InvalidArgumentException;
use Override;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\LeafTypes;
use Psalm\Internal\TypeVisitor\CanContainObjectTypeVisitor;
use Psalm\Internal\TypeVisitor\ClasslikeReplacer;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Internal\TypeVisitor\ContainsFromTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\ContainsLiteralVisitor;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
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
use Psalm\Type\Atomic\TGenericObject;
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
        $flags = Union::DEFAULT_FLAGS;

        foreach ($properties as $key => $value) {
            if ($key === 'flags') {
                $flags = $value;
            } elseif (isset(Union::FLAGS[$key])) {
                $flags = $value ? $flags | Union::FLAGS[$key] : $flags & ~Union::FLAGS[$key];
            } else {
                $this->{$key} = $value;
            }
        }

        $only_type = null;
        $keyed_types = [];
        $holds_only_type = self::HOLDS_ONLY_TYPE && count($types) === 1;

        foreach ($types as $type) {
            if ($holds_only_type) {
                $only_type = $type;
            } else {
                $keyed_types[$type->getKey()] = $type;
            }

            if ($type->from_docblock) {
                $flags |= Union::FROM_DOCBLOCK;
            }

            if ($type instanceof TNever) {
                $flags |= Union::EXPLICIT_NEVER;
            }
        }

        // a new union is always unchecked, whatever $properties say
        $this->flags = $flags & ~Union::CHECKED;
        $this->types = $only_type ?? $keyed_types;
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
        $flags = $this->flags & ~Union::CHECKED;

        if ($flags !== Union::DEFAULT_FLAGS) {
            $properties['flags'] = $flags;
        }

        if ($this->int_mask_bits !== null) {
            $properties['int_mask_bits'] = $this->int_mask_bits;
        }

        if ($this->initialized_class !== null) {
            $properties['initialized_class'] = $this->initialized_class;
        }

        if ($this->parent_nodes !== []) {
            $properties['parent_nodes'] = $this->parent_nodes;
        }

        return $properties;
    }

    /**
     * @psalm-mutation-free
     * @return non-empty-array<string, Atomic>
     */
    public function getAtomicTypes(): array
    {
        $types = $this->types;

        if ($types instanceof Atomic) {
            /** @psalm-suppress ImpurePropertyAssignment, InaccessibleProperty Cache */
            $this->types = $types = [$types->getKey() => $types];
        }

        return $types;
    }

    /**
     * @psalm-mutation-free
     */
    private function countAtomicTypes(): int
    {
        return $this->types instanceof Atomic ? 1 : count($this->types);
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

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        }

        if (!$exact && $this->id) {
            return $this->id;
        }

        if ($this->countAtomicTypes() === 1) {
            $id = $this->getSingleAtomic()->getId($exact);
        } else {
            $types = [];
            foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
            if (!(new ContainsTypeVariableVisitor())->isInAny($this->types instanceof Atomic ? [$this->types] : $this->types)) {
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
        $types = [];

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            $types[] = $type->toNamespacedString($namespace, $aliased_classes, $this_class, $use_phpdoc_format);
        }

        sort($types);
        return implode('|', array_unique($types));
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
        if (($this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']))) {
            return $this->getAtomicTypes()['mixed']->toPhpString(
                $namespace,
                $aliased_classes,
                $this_class,
                $analysis_php_version_id,
            );
        }

        if (!$this->canPhpDeclareAsManyTypes($analysis_php_version_id)) {
            return null;
        }

        $types = $this->getAtomicTypes();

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
            $php_types[] = 'false';
        }

        if ($nullable) {
            if ($analysis_php_version_id < 8_00_00) {
                return '?' . implode('|', $php_types);
            }

            $php_types[] = 'null';
        }

        return implode('|', array_unique($php_types));
    }

    /**
     * Whether the PHP version has a syntax for a declaration of that many types: union types are from PHP 8.0, and
     * `?` from PHP 7.1
     *
     * @psalm-mutation-free
     */
    private function canPhpDeclareAsManyTypes(int $analysis_php_version_id): bool
    {
        if (!$this->isSingleAndMaybeNullable()) {
            return $analysis_php_version_id >= 8_00_00;
        }

        return $analysis_php_version_id >= (($this->types instanceof Atomic ? $this->types->getKey() === 'null' : isset($this->types['null'])) ? 7_01_00 : 7_00_00);
    }

    /**
     * @psalm-mutation-free
     */
    public function canBeFullyExpressedInPhp(int $analysis_php_version_id): bool
    {
        if (($this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']))) {
            return $this->getAtomicTypes()['mixed']->canBeFullyExpressedInPhp($analysis_php_version_id);
        }

        if (!$this->canPhpDeclareAsManyTypes($analysis_php_version_id)) {
            return false;
        }

        $types = $this->getAtomicTypes();

        if (isset($types['null']) && count($types) > 1) {
            unset($types['null']);
        }

        if (isset($types['false']) && count($types) > 1) {
            unset($types['false']);
        }

        foreach ($types as $t) {
            if (!$t->canBeFullyExpressedInPhp($analysis_php_version_id)) {
                return false;
            }

            if ($this->countAtomicTypes() > 1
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
        return isset($this->getAtomicTypes()[$type_string]);
    }

    /**
     * Whether the type holds a union of array shapes that are kept apart.
     *
     * @psalm-mutation-free
     */
    public function hasDisjointShapes(): bool
    {
        return isset($this->getAtomicTypes()['array'])
            && $this->getAtomicTypes()['array'] instanceof TKeyedArray
            && $this->getAtomicTypes()['array']->hasDisjointMembers();
    }

    /**
     * @psalm-mutation-free
     */
    public function hasArray(): bool
    {
        return isset($this->getAtomicTypes()['array']);
    }

    /**
     * @return TArray|TKeyedArray|TClassStringMap
     */
    public function getArray(): Atomic
    {
        return $this->getAtomicTypes()['array'];
    }

    /**
     * @psalm-mutation-free
     */
    public function hasIterable(): bool
    {
        return isset($this->getAtomicTypes()['iterable']);
    }

    /**
     * @psalm-mutation-free
     * @psalm-api
     */
    public function hasIterableType(Codebase $codebase): bool
    {
        if (isset($this->getAtomicTypes()['iterable'])) {
            return true;
        }
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        return isset($this->getAtomicTypes()['array'])
            && $this->getAtomicTypes()['array'] instanceof TKeyedArray
            && $this->getAtomicTypes()['array']->is_list;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasClassStringMap(): bool
    {
        return isset($this->getAtomicTypes()['array']) && $this->getAtomicTypes()['array'] instanceof TClassStringMap;
    }

    /**
     * @psalm-mutation-free
     */
    public function isTemplatedClassString(): bool
    {
        return $this->isSingleAtomic() && $this->getSingleAtomic() instanceof TTemplateParamClass;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasArrayAccessInterface(Codebase $codebase): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
            $this->getAtomicTypes(),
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
            $this->getAtomicTypes(),
            static fn($type): bool => $type instanceof TClosure,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function hasObject(): bool
    {
        return isset($this->getAtomicTypes()['object']);
    }

    /**
     * The types and aliases of a recursive union, null for another one
     *
     * @internal
     * @return non-empty-list<Atomic>|null
     * @psalm-mutation-free
     */
    public function getRecursiveParts(): ?array
    {
        return null;
    }

    /**
     * Whether the value holds no object: only scalars and arrays of them, not even a closure or an iterator
     *
     * @psalm-mutation-free
     */
    public function holdsNoObject(): bool
    {
        return $this->layerHoldsNoObject(false);
    }

    /**
     * @internal
     * @param bool $is_layer whether the recursive unions this one holds are read apart, see holdsNoObject()
     * @psalm-mutation-free
     */
    public function layerHoldsNoObject(bool $is_layer): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TArray) {
                if (!$type->type_params[1]->layerHoldsNoObject($is_layer)) {
                    return false;
                }
            } elseif ($type instanceof TKeyedArray) {
                foreach ($type->properties as $property) {
                    if (!$property->layerHoldsNoObject($is_layer)) {
                        return false;
                    }
                }

                if ($type->fallback_params !== null
                    && !$type->fallback_params[1]->layerHoldsNoObject($is_layer)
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        return (new CanContainObjectTypeVisitor($codebase))->isInAny($this->types instanceof Atomic ? [$this->types] : $this->types);
    }

    /**
     * @psalm-mutation-free
     */
    public function isObjectType(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        if (($this->types instanceof Atomic ? $this->types->getKey() === 'null' : isset($this->types['null']))) {
            return true;
        }

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        if (($this->types instanceof Atomic ? $this->types->getKey() === 'false' : isset($this->types['false']))) {
            return true;
        }

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        return isset($this->getAtomicTypes()['bool']) || ($this->types instanceof Atomic ? $this->types->getKey() === 'false' : isset($this->types['false'])) || ($this->types instanceof Atomic ? $this->types->getKey() === 'true' : isset($this->types['true']));
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNull(): bool
    {
        return $this->types instanceof Atomic ? $this->types->getKey() === 'null' : isset($this->types['null']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasString(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        return (isset($this->getAtomicTypes()['string'])
                && ($this->getAtomicTypes()['string'] instanceof TLowercaseString
                    || $this->getAtomicTypes()['string'] instanceof TNonEmptyLowercaseString
                    || $this->getAtomicTypes()['string'] instanceof TNonFalsyLowercaseString))
            || (isset($this->getAtomicTypes()['numeric-string'])
                && ($this->getAtomicTypes()['numeric-string'] instanceof TLowercaseNumericString
                    || $this->getAtomicTypes()['numeric-string'] instanceof TNonFalsyLowercaseNumericString));
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralClassString(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TClassString && ($type->as_type || $type instanceof TTemplateParamClass)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasInt(): bool
    {
        if (isset($this->getAtomicTypes()['int']) || isset($this->getAtomicTypes()['array-key'])) {
            return true;
        }
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
            if ($t instanceof TLiteralInt || $t instanceof TIntRange) {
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
        return isset($this->getAtomicTypes()['array-key']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasFloat(): bool
    {
        return isset($this->getAtomicTypes()['float']) || $this->hasLiteralFloat();
    }

    /**
     * @psalm-mutation-free
     */
    public function hasScalar(): bool
    {
        return isset($this->getAtomicTypes()['scalar']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasNumeric(): bool
    {
        return isset($this->getAtomicTypes()['numeric']);
    }

    /**
     * @psalm-mutation-free
     */
    public function hasScalarType(): bool
    {
        return isset($this->getAtomicTypes()['int'])
            || isset($this->getAtomicTypes()['float'])
            || isset($this->getAtomicTypes()['string'])
            || isset($this->getAtomicTypes()['class-string'])
            || isset($this->getAtomicTypes()['trait-string'])
            || isset($this->getAtomicTypes()['bool'])
            || ($this->types instanceof Atomic ? $this->types->getKey() === 'false' : isset($this->types['false']))
            || ($this->types instanceof Atomic ? $this->types->getKey() === 'true' : isset($this->types['true']))
            || isset($this->getAtomicTypes()['numeric'])
            || isset($this->getAtomicTypes()['numeric-string'])
            || $this->hasLiteral()
            || $this->hasLiteralClassString();
    }

    /**
     * @psalm-mutation-free
     */
    public function hasTemplate(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            $bounds = $type instanceof TTemplateParam ? $type->getIntersectedBounds() : null;

            if ($bounds !== null
                && array_all(
                    $bounds,
                    static fn(Union $bound): bool => $bound->hasUnconstrainedMixed()
                        || $bound->hasUnconstrainedMixedTemplate(),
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $t) {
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
        $mixed = $this->getAtomicTypes()['mixed'] ?? null;

        return $mixed !== null && !$mixed instanceof TNonEmptyMixed && !$mixed instanceof TEmptyMixed;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasMixed(): bool
    {
        return $this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']);
    }

    /**
     * @psalm-mutation-free
     */
    public function isMixed(bool $check_templates = false): bool
    {
        if (!$check_templates && $this->types instanceof Atomic) {
            return $this->types instanceof TMixed || $this->types->getKey() === 'mixed';
        }

        foreach ($this->getAtomicTypes() as $key => $t) {
            if ($key === 'mixed' || $t instanceof TMixed) {
                continue;
            }
            if ($check_templates
                && $t instanceof TTemplateParam
                && $t->as->isMixed(true)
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
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']))
            && $this->getAtomicTypes()['mixed'] instanceof TEmptyMixed
            && $this->countAtomicTypes() === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isVanillaMixed(): bool
    {
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']))
            && $this->getAtomicTypes()['mixed']::class === TMixed::class
            && !$this->getAtomicTypes()['mixed']->from_loop_isset
            && $this->countAtomicTypes() === 1;
    }

    /**
     * Whether the type is the `mixed` of a value known to be a number
     *
     * @internal
     * @psalm-mutation-free
     */
    public function isMixedNumber(): bool
    {
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'mixed' : isset($this->types['mixed']))
            && $this->getAtomicTypes()['mixed'] instanceof TMixed
            && $this->getAtomicTypes()['mixed']->is_number
            && $this->countAtomicTypes() === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isArrayKey(): bool
    {
        return isset($this->getAtomicTypes()['array-key']) && $this->countAtomicTypes() === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isNull(): bool
    {
        return $this->countAtomicTypes() === 1 && ($this->types instanceof Atomic ? $this->types->getKey() === 'null' : isset($this->types['null']));
    }

    /**
     * @psalm-mutation-free
     */
    public function isFalse(): bool
    {
        return $this->countAtomicTypes() === 1 && ($this->types instanceof Atomic ? $this->types->getKey() === 'false' : isset($this->types['false']));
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
        return $this->countAtomicTypes() === 1 && ($this->types instanceof Atomic ? $this->types->getKey() === 'true' : isset($this->types['true']));
    }

    /**
     * @psalm-mutation-free
     */
    public function isAlwaysTruthy(): bool
    {
        if (($this->flags & Union::POSSIBLY_UNDEFINED) !== 0 || ($this->flags & Union::POSSIBLY_UNDEFINED_FROM_TRY) !== 0) {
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
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'void' : isset($this->types['void'])) && $this->countAtomicTypes() === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isNever(): bool
    {
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'never' : isset($this->types['never'])) && $this->countAtomicTypes() === 1;
    }

    /**
     * @psalm-mutation-free
     */
    public function isGenerator(): bool
    {
        return $this->countAtomicTypes() === 1
            && (($single_type = $this->getSingleAtomic()) instanceof TNamedObject)
            && ($single_type->value === 'Generator');
    }

    /**
     * Whether the union holds exactly one atomic type, which getSingleAtomic() then returns
     *
     * @psalm-mutation-free
     */
    public function isSingleAtomic(): bool
    {
        return $this->countAtomicTypes() === 1;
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
        return $this->countTypesWithLiteralsGroupedByKind() - (int) ($this->types instanceof Atomic ? $this->types->getKey() === 'null' : isset($this->types['null'])) === 1;
    }

    /**
     * @psalm-mutation-free
     */
    private function countTypesWithLiteralsGroupedByKind(): int
    {
        $type_count = 0;
        $has_literal_int = $has_literal_string = $has_literal_float = 0;

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TLiteralInt) {
                $has_literal_int = 1;
            } elseif ($type instanceof TLiteralString) {
                $has_literal_string = 1;
            } elseif ($type instanceof TLiteralFloat) {
                $has_literal_float = 1;
            } else {
                ++$type_count;
            }
        }

        return $type_count + $has_literal_int + $has_literal_string + $has_literal_float;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is an int
     */
    public function isInt(bool $check_templates = false): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if (!($type instanceof TInt
                || ($check_templates
                    && $type instanceof TTemplateParam
                    && $type->as->isInt(true)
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
        if ($this->isUnionEmpty()) {
            return false;
        }

        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if (!($type instanceof TString
                || ($check_templates
                    && $type instanceof TTemplateParam
                    && $type->as->isString(true)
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if (!($type instanceof TNonEmptyString
                    || $type instanceof TNonEmptyNonspecificLiteralString
                    || $type instanceof TClassString
                    || ($type instanceof TLiteralString && $type->value !== '')
                    || ($check_templates
                        && $type instanceof TTemplateParam
                        && $type->as->isNonEmptyString(true)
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        return $this->countAtomicTypes() === 1 && $this->getSingleAtomic() instanceof TLiteralString;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this type is a safe operand for string concatenation (int|string|array-key)
     */
    public function isConcatSafe(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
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
        $type = $this->getSingleAtomic();

        if ($this->countAtomicTypes() !== 1 || !$type instanceof TLiteralString) {
            throw new InvalidArgumentException('Not a string literal');
        }

        return $type;
    }

    /**
     * @psalm-mutation-free
     */
    public function allStringLiterals(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic_key_type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic_key_type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic_key_type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic_key_type) {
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic_key_type) {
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
        return ($this->types instanceof Atomic ? $this->types->getKey() === 'false' : isset($this->types['false']))
            || ($this->types instanceof Atomic ? $this->types->getKey() === 'true' : isset($this->types['true']))
            || $this->hasLiteral();
    }

    /**
     * @psalm-mutation-free
     */
    private function hasLiteral(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TLiteralInt || $type instanceof TLiteralString || $type instanceof TLiteralFloat) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TClassString>
     */
    private function getTypedClassStrings(): array
    {
        $class_strings = [];

        foreach ($this->getAtomicTypes() as $key => $type) {
            if ($type instanceof TClassString && ($type->as_type || $type instanceof TTemplateParamClass)) {
                $class_strings[$key] = $type;
            }
        }

        return $class_strings;
    }

    /**
     * @psalm-mutation-free
     */
    public function isSingleLiteral(): bool
    {
        return $this->countAtomicTypes() === 1 && $this->hasLiteral();
    }

    /**
     * @psalm-mutation-free
     */
    public function getSingleLiteral(): TLiteralInt|TLiteralString|TLiteralFloat
    {
        if ($this->isSingleAtomic()) {
            $type = $this->getSingleAtomic();

            if ($type instanceof TLiteralInt || $type instanceof TLiteralString || $type instanceof TLiteralFloat) {
                return $type;
            }
        }

        throw new InvalidArgumentException("Not a single literal");
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralString(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TLiteralString) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralInt(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TLiteralInt) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is an int literal with only one possible value
     */
    public function isSingleIntLiteral(): bool
    {
        return $this->countAtomicTypes() === 1 && $this->getSingleAtomic() instanceof TLiteralInt;
    }

    /**
     * @throws InvalidArgumentException if isSingleIntLiteral is false
     * @psalm-mutation-free
     * @return TLiteralInt the only int literal represented by this union type
     */
    public function getSingleIntLiteral(): TLiteralInt
    {
        $type = $this->getSingleAtomic();

        if ($this->countAtomicTypes() !== 1 || !$type instanceof TLiteralInt) {
            throw new InvalidArgumentException('Not an int literal');
        }

        return $type;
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
        if (($this->flags & Union::CHECKED) !== 0) {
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

        $scanner_visitor->traverseArray($this->types instanceof Atomic ? [$this->types] : $this->types);
    }

    /**
     * @param  lowercase-string $fq_class_like_name
     * @psalm-mutation-free
     */
    public function containsClassLike(string $fq_class_like_name): bool
    {
        return (new ContainsClassLikeVisitor($fq_class_like_name))->isInAny($this->types instanceof Atomic ? [$this->types] : $this->types);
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
        return (new ContainsLiteralVisitor())->isInAny($this->types instanceof Atomic ? [$this->types] : $this->types);
    }

    /**
     * @psalm-mutation-free
     * @return list<TTemplateParam>
     */
    public function getTemplateTypes(): array
    {
        if (LeafTypes::isLeafUnion($this)) {
            return [];
        }

        $template_type_collector = new TemplateTypeCollector();

        $template_type_collector->traverseArray($this->types instanceof Atomic ? [$this->types] : $this->types);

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

        $compared_flags = Union::HAD_TEMPLATE
            | Union::POSSIBLY_UNDEFINED_FROM_TRY
            | Union::FROM_CALCULATION
            | Union::INITIALIZED
            | Union::POSSIBLY_FILLED_BY_INCLUDE;

        if ($ensure_possibly_undefined_equality) {
            $compared_flags |= Union::POSSIBLY_UNDEFINED;
        }

        if ($ensure_source_equality) {
            $compared_flags |= Union::FROM_DOCBLOCK
                | Union::REFERENCE_FREE
                | Union::CLOSURE_STATE
                | Union::IGNORE_NULLABLE_ISSUES
                | Union::IGNORE_FALSABLE_ISSUES;
        }

        if ((($this->flags ^ $other_type->flags) & $compared_flags) !== 0) {
            return false;
        }

        $recursive = $this->getRecursiveParts() !== null || $other_type->getRecursiveParts() !== null;

        if ($recursive ? $this->getId() !== $other_type->getId() : $this->countAtomicTypes() !== $other_type->countAtomicTypes()) {
            return false;
        }

        if (($this->flags & Union::DIFFERENT) !== 0 || ($other_type->flags & Union::DIFFERENT) !== 0) {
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

        if ($recursive) {
            return true;
        }

        $atomic_type = $this->types;
        $other_atomic_type = $other_type->types;

        if ($atomic_type instanceof Atomic && $other_atomic_type instanceof Atomic) {
            return $atomic_type->getKey() === $other_atomic_type->getKey()
                && $atomic_type->equals($other_atomic_type, $ensure_source_equality)
                && $atomic_type->from_type_variable === $other_atomic_type->from_type_variable;
        }

        $other_atomic_types = $other_type->getAtomicTypes();

        foreach ($this->getAtomicTypes() as $key => $atomic_type) {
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
        $parts = $this->getRecursiveParts();
        $other_parts = $other->getRecursiveParts();

        if ($parts !== null || $other_parts !== null) {
            // ids leave out the data-flow nodes of the types next to the aliases
            return $this->getId() === $other->getId()
                && ($parts === null || $other_parts === null || array_all(
                    $parts,
                    static fn(Atomic $part, int $i): bool => isset($other_parts[$i])
                        && $part->isSameAs($other_parts[$i]),
                ));
        }

        if ($this->types === $other->types) {
            return true;
        }

        if ($this->countAtomicTypes() !== $other->countAtomicTypes()) {
            return false;
        }

        foreach ($this->getAtomicTypes() as $key => $type) {
            $other_type = $other->getAtomicTypes()[$key] ?? null;

            if ($other_type === null
                || !$type->isSameAs($other_type)
                || ($type !== $other_type
                    && $type instanceof TGenericObject
                    && $this->hasTypeCombiningWith($type))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether combining the union again may change the object or another type: with a codebase, a class drops the
     * classes that extend it, and a type from a docblock marks the others
     *
     * @psalm-mutation-free
     */
    private function hasTypeCombiningWith(TGenericObject $object): bool
    {
        return array_any(
            $this->getAtomicTypes(),
            static fn(Atomic $type): bool => $type !== $object
                && ($type instanceof TNamedObject || $type->from_docblock !== $object->from_docblock),
        );
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralString>
     */
    public function getLiteralStrings(): array
    {
        $literals = [];

        foreach ($this->getAtomicTypes() as $key => $type) {
            if ($type instanceof TLiteralString) {
                $literals[$key] = $type;
            }
        }

        return $literals;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralInt>
     */
    public function getLiteralInts(): array
    {
        $literals = [];

        foreach ($this->getAtomicTypes() as $key => $type) {
            if ($type instanceof TLiteralInt) {
                $literals[$key] = $type;
            }
        }

        return $literals;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TIntRange>
     */
    public function getRangeInts(): array
    {
        return array_filter(
            $this->getAtomicTypes(),
            static fn($type): bool => $type instanceof TIntRange,
        );
    }

    /**
     * @psalm-mutation-free
     * @return array<string, TLiteralFloat>
     */
    public function getLiteralFloats(): array
    {
        $literals = [];

        foreach ($this->getAtomicTypes() as $key => $type) {
            if ($type instanceof TLiteralFloat) {
                $literals[$key] = $type;
            }
        }

        return $literals;
    }

    /**
     * @psalm-mutation-free
     * @return bool true if this is a float literal with only one possible value
     */
    public function isSingleFloatLiteral(): bool
    {
        return $this->countAtomicTypes() === 1 && $this->getSingleAtomic() instanceof TLiteralFloat;
    }

    /**
     * @psalm-mutation-free
     * @throws InvalidArgumentException if isSingleFloatLiteral is false
     * @return TLiteralFloat the only float literal represented by this union type
     */
    public function getSingleFloatLiteral(): TLiteralFloat
    {
        $type = $this->getSingleAtomic();

        if ($this->countAtomicTypes() !== 1 || !$type instanceof TLiteralFloat) {
            throw new InvalidArgumentException('Not a float literal');
        }

        return $type;
    }

    /**
     * @psalm-mutation-free
     */
    public function hasLiteralFloat(): bool
    {
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($type instanceof TLiteralFloat) {
                return true;
            }
        }

        return false;
    }

    /**
     * @psalm-mutation-free
     */
    public function getSingleAtomic(): Atomic
    {
        $types = $this->types;

        return $types instanceof Atomic ? $types : $types[array_key_first($types)];
    }

    /**
     * @psalm-api
     * @psalm-mutation-free
     */
    public function isEmptyArray(): bool
    {
        return $this->countAtomicTypes() === 1
            && isset($this->getAtomicTypes()['array'])
            && $this->getAtomicTypes()['array'] instanceof TArray
            && $this->getAtomicTypes()['array']->isEmptyArray();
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic) {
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
        return (new ContainsFromTypeVariableVisitor())->isInAny($this->types instanceof Atomic ? [$this->types] : $this->types);
    }

    /**
     * The taints of user input a value of this type can't hold
     *
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     */
    public function getTaintsToRemove(int $input_taints): int
    {
        return $this->getTaintsToRemoveOfLayer($input_taints, false);
    }

    /**
     * @internal
     * @param bool $is_layer whether the recursive unions this one holds are read apart, see getTaintsToRemove()
     */
    public function getTaintsToRemoveOfLayer(int $input_taints, bool $is_layer): int
    {
        // a value has a taint only if every type it can have holds it
        $taints_to_remove = $input_taints;
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $atomic) {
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
    private static function getAtomicTaintsToRemove(Atomic $atomic, int $input_taints, bool $is_layer = false): int
    {
        if ($atomic->isFromTypeVariable()) {
            return 0;
        }

        // the value of a template is always within its bound
        if ($atomic instanceof TTemplateParam) {
            return $atomic->as->getTaintsToRemoveOfLayer($input_taints, $is_layer);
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

        // a string or any other scalar (such as scalar or array-key) can't carry a NoSQL query (only arrays/objects
        // can), so casting user input to string escapes the nosql taint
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
                $taints_to_remove &= $property->getTaintsToRemoveOfLayer($input_taints, $is_layer);

                if ($taints_to_remove === 0) {
                    return 0;
                }
            }

            if ($atomic->fallback_params !== null) {
                $taints_to_remove &= self::getArrayKeyTaintsToRemove($atomic->fallback_params[0], $input_taints)
                    & $atomic->fallback_params[1]->getTaintsToRemoveOfLayer($input_taints, $is_layer);
            }

            return $taints_to_remove;
        }

        if ($atomic instanceof TArray) {
            return self::getArrayKeyTaintsToRemove($atomic->type_params[0], $input_taints)
                & $atomic->type_params[1]->getTaintsToRemoveOfLayer($input_taints, $is_layer);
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
        foreach ($this->types instanceof Atomic ? [$this->types] : $this->types as $type) {
            if ($visitor->traverse($type) === false) {
                return false;
            }
        }

        return true;
    }
}

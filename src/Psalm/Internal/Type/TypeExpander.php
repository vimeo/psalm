<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Exception\UnresolvableConstantException;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Internal\TypeVisitor\ContainsParentNodesVisitor;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\StaticConstantCollector;
use Psalm\Internal\TypeVisitor\TemplateBoundNarrower;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeAliasCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TGlobalConstant;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntMask;
use Psalm\Type\Atomic\TIntMaskOf;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TPropertiesOf;
use Psalm\Type\Atomic\TShapeWithConstantKeys;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TUnknownClassString;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;
use ReflectionProperty;
use WeakMap;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_fill;
use function array_filter;
use function array_key_first;
use function array_key_last;
use function array_map;
use function array_merge;
use function array_pop;
use function array_shift;
use function array_values;
use function assert;
use function count;
use function is_string;
use function min;
use function reset;
use function str_contains;
use function strcasecmp;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class TypeExpander
{
    /**
     * The combination of each union whose types expand to themselves, true if it is the union itself
     *
     * @var ?WeakMap<Union, Union|true>
     */
    private static ?WeakMap $combined = null;

    /** The names of classes that depend on where the type is read */
    private const RELATIVE_NAMES = ['self' => true, 'static' => true, 'parent' => true, '$this' => true];

    /**
     * The number of the last generation of the classes (see startGeneration())
     */
    private static int $last_generation = 0;

    /**
     * The generation of the classes, -1 while some of them may not be populated
     */
    private static int $generation = -1;

    /**
     * The constants whose types are being expanded around this one
     *
     * @var array<string, true>
     */
    private static array $expanding_constants = [];

    /**
     * The type aliases whose types are being expanded around this one
     *
     * @var array<string, true>
     */
    private static array $expanding_aliases = [];

    /**
     * Whether a type alias refers to itself, by its id
     *
     * @var array<string, bool>
     */
    private static array $recursive_aliases = [];

    /**
     * The types of the recursive unions, by their id
     *
     * @var array<string, Union>
     */
    private static array $unfolded = [];

    /**
     * The types of the recursive unions whose id doesn't tell the data flow they hold
     *
     * @var WeakMap<Union, Union>|null
     */
    private static ?WeakMap $unfolded_by_union = null;

    /**
     * The unfolded types above, for the recursive unions that are not from a docblock
     *
     * @var WeakMap<Union, Union>|null
     */
    private static ?WeakMap $unfolded_not_from_docblock = null;

    /**
     * The recursive unions being unfolded, by their id, with how many are being unfolded around them
     *
     * @var array<string, int>
     */
    private static array $unfolding = [];

    /**
     * The first of $unfolding that was read while it was being unfolded, as the union being unfolded needs
     */
    private static int $read_again = PHP_INT_MAX;

    /**
     * The recursive unions whose types are computed from themselves, by their id
     *
     * @var array<string, true>
     */
    private static array $computed_from_themselves = [];

    /**
     * The classes whose properties are being listed around this one
     *
     * @var array<lowercase-string, true>
     */
    private static array $expanding_properties = [];

    /**
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly ?string $self_class,
        private readonly string|TNamedObject|TTemplateParam|null $static_class_type,
        private readonly ?string $parent_class,
        private readonly bool $evaluate_class_constants = true,
        private readonly bool $evaluate_conditional_types = false,
        private readonly bool $final = false,
        private readonly bool $expand_generic = false,
        private readonly bool $expand_templates = false,
        private readonly bool $throw_on_unresolvable_constant = false,
    ) {
    }

    /**
     * @psalm-capabilities read-globals
     */
    public static function isUnfoldingAny(): bool
    {
        return self::$unfolding !== [];
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$combined = null;
        self::$generation = -1;
        self::$recursive_aliases = [];
        self::$unfolded = [];
        self::$unfolded_by_union = null;
        self::$unfolded_not_from_docblock = null;
        self::$computed_from_themselves = [];
    }

    /**
     * Every class is populated, or a plugin may just have changed some: what expanding a type gave before may not hold
     *
     * @psalm-capabilities write-globals
     */
    public static function startGeneration(): void
    {
        self::clearCache();
        self::$generation = ++self::$last_generation;
    }

    /**
     * Whether the type is known to hold no template, and to be kept by an expansion but for its flags
     *
     * @psalm-mutation-free
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function isKnownToBeKept(Union $type): bool
    {
        return $type->expanded_generation === self::$generation;
    }

    /**
     * Whether a type that was just expanded to itself is, wherever it is read, and holds no template. The types
     * inside it were expanded before it.
     *
     * @psalm-mutation-free
     */
    private static function isAlwaysKept(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if (isset(LeafTypes::LEAF_CLASSES[$atomic::class]) || $atomic::class === TEnumCase::class) {
                continue;
            }

            if ($atomic::class === TNamedObject::class || $atomic::class === TGenericObject::class) {
                if ($atomic->is_static
                    || $atomic->extra_types !== []
                    || isset(self::RELATIVE_NAMES[strtolower($atomic->value)])
                ) {
                    return false;
                }

                if (!$atomic instanceof TGenericObject) {
                    continue;
                }

                if ($atomic->getProjections() !== []) {
                    return false;
                }

                $inner_types = $atomic->type_params;
            } elseif ($atomic::class === TArray::class || $atomic::class === TNonEmptyArray::class) {
                // replacing templates makes a mixed key an array-key
                if ($atomic->type_params[0]->hasMixed()) {
                    return false;
                }

                $inner_types = $atomic->type_params;
            } elseif ($atomic instanceof TKeyedArray) {
                // `self::class` keys are only replaced where the class is known
                if ($atomic->hasDisjointMembers()
                    || isset($atomic->class_strings['self'])
                    || isset($atomic->class_strings['parent'])
                ) {
                    return false;
                }

                $inner_types = [...array_values($atomic->properties), ...($atomic->fallback_params ?? [])];
            } else {
                return false;
            }

            foreach ($inner_types as $inner_type) {
                if (!self::isKnownToBeKept($inner_type)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether expanding the type, but for the type arguments left out, gives it back with the same flags
     *
     * @psalm-mutation-free
     */
    private static function isKeptAsIs(Union $type): bool
    {
        return self::isKnownToBeKept($type)
            && $type->int_mask_bits === null
            && self::hasFlagsOfExpandedType($type);
    }

    /**
     * Whether the type has the flags an expanded type has: see expand(), which sets them
     *
     * @psalm-mutation-free
     */
    private static function hasFlagsOfExpandedType(Union $type): bool
    {
        return !$type->from_calculation
            && $type->initialized_class === null
            && !$type->failed_reconciliation
            && !$type->ignore_isset
            && !$type->from_template_default
            && !$type->reference_free
            && !$type->closure_state
            && $type->allow_mutations
            && $type->has_mutations
            && !$type->propagate_parent_nodes
            && !$type->different;
    }

    /**
     * The types a recursive union stands for, one level deep (see RecursiveUnion)
     */
    public static function unfoldRecursive(Union $union): Union
    {
        $unfolded_by_union = self::$unfolded_by_union ??= new WeakMap();

        $unfolded = $unfolded_by_union[$union] ?? null;

        if ($unfolded === null) {
            $parts = $union->getRecursiveParts();
            assert($parts !== null);

            $unfolded = self::unfoldParts(
                ProjectAnalyzer::getInstance()->getCodebase(),
                $parts,
                $union->getId(),
                $union,
            );
        }

        if ($union->from_docblock) {
            return $unfolded;
        }

        // a docblock declares the aliases, but not the values PHP gives, like those of $_GET
        $not_from_docblock = self::$unfolded_not_from_docblock ??= new WeakMap();

        return $not_from_docblock[$unfolded] ??= $unfolded->setFromDocblock(false);
    }

    /**
     * @param non-empty-list<Atomic> $parts
     */
    private static function unfoldParts(Codebase $codebase, array $parts, string $id, ?Union $union = null): Union
    {
        // the types next to the aliases hold the data flow of their own arrays, which the id doesn't tell
        $has_parent_nodes = $union !== null && ContainsParentNodesVisitor::anyMatches($parts);

        if (!$has_parent_nodes && isset(self::$unfolded[$id])) {
            return self::$unfolded[$id];
        }

        // computing these types needs these types: see isComputedFromItself()
        if (isset(self::$unfolding[$id])) {
            self::$read_again = min(self::$read_again, self::$unfolding[$id]);

            return Type::getMixed();
        }

        $position = count(self::$unfolding);
        $outer_read_again = self::$read_again;
        $expanding_aliases = self::$expanding_aliases;
        $expanding_properties = self::$expanding_properties;
        // what the comparison reading the union assumes isn't true of the types kept here
        $comparisons = UnionTypeComparator::setComparisons([[], [], 0]);
        self::$unfolding[$id] = $position;
        self::$read_again = PHP_INT_MAX;
        self::$expanding_aliases = [];
        self::$expanding_properties = [];
        $types = [];

        try {
            foreach ($parts as $part) {
                $types = [
                    ...$types,
                    ...($part instanceof TTypeAlias ? self::expandAliasOfItsClass($codebase, $part) : [$part]),
                ];
            }

            $unfolded = TypeCombiner::combineDeclared($types, $codebase);
        } finally {
            // the types of a union that read one being unfolded around it are not the same when they are read first
            $depends_on_outer = self::$read_again < $position;

            if (self::$read_again === $position) {
                self::$computed_from_themselves[$id] = true;
            }

            self::$read_again = $depends_on_outer
                ? min($outer_read_again, self::$read_again)
                : $outer_read_again;
            self::$expanding_aliases = $expanding_aliases;
            self::$expanding_properties = $expanding_properties;
            UnionTypeComparator::setComparisons($comparisons);
            unset(self::$unfolding[$id]);
        }

        if ($depends_on_outer) {
            return $unfolded;
        }

        if ($union !== null && $has_parent_nodes) {
            $unfolded_by_union = self::$unfolded_by_union ??= new WeakMap();
            $unfolded_by_union[$union] = $unfolded;
        } else {
            self::$unfolded[$id] = $unfolded;
        }

        return $unfolded;
    }

    /**
     * The types at the head of $parts, as the aliases write them
     *
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-mutation-free
     */
    private static function getHeadTypes(Codebase $codebase, array $parts): array
    {
        $heads = [];
        $seen = [];

        while (($part = array_shift($parts)) !== null) {
            if (!$part instanceof TTypeAlias) {
                $heads[] = $part;
            } elseif (!isset($seen[$part->getId()])) {
                $seen[$part->getId()] = true;

                if (self::isCircularTypeAlias($codebase, $part->declaring_fq_classlike_name, $part->alias_name, true)) {
                    return [new TMixed()];
                }

                $alias = self::getClassTypeAlias($codebase, $part);
                $parts = [...$parts, ...($alias->replacement_atomic_types ?? [])];
            }
        }

        return $heads;
    }

    /**
     * Whether the type alias refers to itself, directly or through other aliases
     */
    private static function isRecursiveAlias(Codebase $codebase, TTypeAlias $alias): bool
    {
        return self::$recursive_aliases[$alias->getId()] ??= self::isCircularTypeAlias(
            $codebase,
            $codebase->classlikes->getUnAliasedName($alias->declaring_fq_classlike_name),
            $alias->alias_name,
        );
    }

    /**
     * The union left to unfold when it is read, if it names a recursive alias inside the type of an alias
     */
    private static function keepRecursive(Codebase $codebase, Union $type): ?Union
    {
        if (!$type->hasTypeAlias()) {
            return null;
        }

        $parts = [];
        $is_recursive = false;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTypeAlias && self::isRecursiveAlias($codebase, $atomic)) {
                $is_recursive = true;
                // the same alias whatever the class it is imported from, or the case or the class_alias() of its class
                $atomic = self::getDeclaredAlias($codebase, $atomic);
                $class = $codebase->classlikes->getUnAliasedName($atomic->declaring_fq_classlike_name);
                $parts[] = new TTypeAlias(
                    $codebase->classlikes->getStorageFor($class)->name ?? $class,
                    $atomic->alias_name,
                    $atomic->type_params,
                );
            } else {
                $parts = [...$parts, ...self::expandAtomic($codebase, $atomic, null, null, null, true, true)];
            }
        }

        if (!$is_recursive) {
            return null;
        }

        $properties = ['from_docblock' => $type->from_docblock, 'possibly_undefined' => $type->possibly_undefined];
        $is_never = true;

        // so a recursive union is neither mixed nor never, which is told without unfolding it
        foreach (self::getHeadTypes($codebase, $parts) as $head) {
            if ($head instanceof TMixed) {
                return new Union([$head], $properties);
            }

            $is_never = $is_never && $head instanceof TNever;
        }

        return $is_never ? new Union([new TNever()], $properties) : Union::makeRecursive($parts, $properties);
    }

    /**
     * @param bool $final whether `static` is the class of $static_class_type, not late static: the class is final, or
     *                    the object a method is called on isn't late static itself
     */
    public static function expandUnion(
        Codebase $codebase,
        Union $return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): Union {
        // expand() checks it too: this saves creating the expander
        if (!$expand_generic && self::isKeptAsIs($return_type)) {
            return $return_type;
        }

        return (new self(
            $codebase,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        ))->expand($return_type);
    }

    /**
     * @param-out Atomic $return_type
     * @return non-empty-list<Atomic>
     */
    public static function expandAtomic(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
    ): array {
        return (new self(
            $codebase,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
        ))->expandPart($return_type);
    }

    /**
     * The same expansion, but for the type arguments left out and the templates
     *
     * @psalm-mutation-free
     */
    private function with(bool $expand_generic, bool $expand_templates): self
    {
        return $expand_generic === $this->expand_generic && $expand_templates === $this->expand_templates
            ? $this
            : new self(
                $this->codebase,
                $this->self_class,
                $this->static_class_type,
                $this->parent_class,
                $this->evaluate_class_constants,
                $this->evaluate_conditional_types,
                $this->final,
                $expand_generic,
                $expand_templates,
                $this->throw_on_unresolvable_constant,
            );
    }

    /**
     * @psalm-suppress InaccessibleProperty We just created the type
     */
    private function expand(Union $return_type): Union
    {
        if (!$this->expand_generic && self::isKeptAsIs($return_type)) {
            return $return_type;
        }

        // the aliases are expanded when it is unfolded, the types next to them here, like `static`
        if ($return_type instanceof RecursiveUnion) {
            $recursive_parts = $return_type->getRecursiveParts();
            $expanded_parts = [];

            foreach ($recursive_parts as $part) {
                $expanded_parts = [
                    ...$expanded_parts,
                    ...($part instanceof TTypeAlias ? [$part] : $this->expandPart($part)),
                ];
            }

            return $expanded_parts === $recursive_parts ? $return_type : Union::makeRecursive($expanded_parts, [
                'from_docblock' => $return_type->from_docblock,
                'possibly_undefined' => $return_type->possibly_undefined,
                'parent_nodes' => $return_type->parent_nodes,
            ]);
        }

        $recursive_type = $this->evaluate_class_constants && self::$expanding_aliases !== []
            ? self::keepRecursive($this->codebase, $return_type)
            : null;

        if ($recursive_type !== null) {
            return $recursive_type;
        }

        $new_return_type_parts = [];
        $int_mask_bits = $return_type->int_mask_bits;
        $changed = $int_mask_bits !== null;

        foreach ($return_type->getAtomicTypes() as $return_type_part) {
            if (isset(LeafTypes::LEAF_CLASSES[$return_type_part::class])) {
                $new_return_type_parts[] = $return_type_part;

                continue;
            }

            $type_alias = $return_type_part instanceof TTypeAlias
                ? self::getClassTypeAlias($this->codebase, $return_type_part)
                : null;
            $is_int_mask = $return_type_part instanceof TIntMask
                || $return_type_part instanceof TIntMaskOf
                || ($type_alias !== null && self::isIntMaskAlias($type_alias));
            $original_part = $return_type_part;

            $parts = $this->expandPart($return_type_part);

            // the alias keeps the bits of an int-mask of literals, which its expansion may not show (`...|null`)
            $part_int_mask_bits = $type_alias->int_mask_bits
                ?? ($is_int_mask ? IntMask::getExpandedBits($parts) : null);

            if ($part_int_mask_bits !== null) {
                $int_mask_bits = ($int_mask_bits ?? 0) | $part_int_mask_bits;
            }

            if ($is_int_mask || count($parts) !== 1 || $parts[0] !== $original_part) {
                $changed = true;
            }

            foreach ($parts as $part) {
                $new_return_type_parts[] = $part;
            }
        }

        $fleshed_out_type = null;
        $combined = null;

        // combining can still simplify the parts, e.g. drop a subclass of another class of the union
        if (!$changed && count($new_return_type_parts) > 1) {
            $combined = self::$combined ??= new WeakMap();

            $kept = $combined[$return_type] ?? null;

            if ($kept instanceof Union && $kept->parent_nodes === $return_type->parent_nodes) {
                return $kept;
            }

            if ($kept !== true) {
                $fleshed_out_type = TypeCombiner::combineDeclared($new_return_type_parts, $this->codebase);
                $changed = $fleshed_out_type->getAtomicTypes() !== $return_type->getAtomicTypes();

                if (!$changed) {
                    $combined[$return_type] = true;
                }
            }
        }

        // keeps the type, its cached ids and the types that hold it, with what a rebuilt type would reset
        if (!$changed) {
            // without evaluating the constants, a name that is one is left as it is
            if ($this->evaluate_class_constants && self::$generation > 0 && self::isAlwaysKept($return_type)) {
                $return_type->expanded_generation = self::$generation;
            }

            // the usual case, where the type already has the values set below, without the dynamic reads of
            // setProperties(): keep both lists in sync
            if (self::hasFlagsOfExpandedType($return_type)) {
                return $return_type;
            }

            return $return_type->setProperties([
                'from_calculation' => false,
                'initialized_class' => null,
                'failed_reconciliation' => false,
                'ignore_isset' => false,
                'from_template_default' => false,
                'reference_free' => false,
                'closure_state' => false,
                'allow_mutations' => true,
                'has_mutations' => true,
                'propagate_parent_nodes' => false,
                'different' => false,
            ]);
        }

        $fleshed_out_type ??= TypeCombiner::combineDeclared(
            $new_return_type_parts,
            $this->codebase,
        );

        $fleshed_out_type->from_docblock = $return_type->from_docblock;
        $fleshed_out_type->ignore_nullable_issues = $return_type->ignore_nullable_issues;
        $fleshed_out_type->ignore_falsable_issues = $return_type->ignore_falsable_issues;
        $fleshed_out_type->possibly_undefined = $return_type->possibly_undefined;
        $fleshed_out_type->possibly_undefined_from_try = $return_type->possibly_undefined_from_try;
        $fleshed_out_type->by_ref = $return_type->by_ref;
        $fleshed_out_type->initialized = $return_type->initialized;
        $fleshed_out_type->from_property = $return_type->from_property;
        $fleshed_out_type->from_static_property = $return_type->from_static_property;
        $fleshed_out_type->from_global_state = $return_type->from_global_state;
        $fleshed_out_type->explicit_never = $return_type->explicit_never;
        // the union of the branches of a conditional is not a type argument to match exactly: the type is one of them
        $fleshed_out_type->had_template = $return_type->had_template
            || ($this->evaluate_conditional_types
                && $return_type->hasConditional()
                && $fleshed_out_type->hasTemplate());
        $fleshed_out_type->parent_nodes = $return_type->parent_nodes;
        $fleshed_out_type->int_mask_bits = $int_mask_bits !== null && IntMask::fits($fleshed_out_type, $int_mask_bits)
            ? $int_mask_bits
            : null;

        // a recursive union being unfolded doesn't combine as it will once it is
        if ($combined !== null && self::$unfolding === []) {
            $combined[$return_type] = $fleshed_out_type;
        }

        return $fleshed_out_type;
    }

    /**
     * The type with key-of<T> and value-of<T> replaced by their bound, the keys or values of T's `as` (or what
     * key-of or value-of properties-of<T> stands for), also in the `as` of a template param, for the operations that
     * read a template param through its `as`
     */
    public static function expandTemplateKeyOfAndValueOf(Codebase $codebase, Union $type): Union
    {
        $builder = null;

        foreach ($type->getAtomicTypes() as $atomic_key => $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $as = self::expandTemplateKeyOfAndValueOf($codebase, $atomic->as);

                if ($as !== $atomic->as) {
                    $builder ??= $type->getBuilder();
                    $builder->removeType($atomic_key);
                    $builder->addType($atomic->replaceAs($as));
                }

                continue;
            }

            // T[K] is one of the values of T
            if ($atomic instanceof TTemplateIndexedAccess) {
                $atomic = $atomic->getValueOf() ?? $atomic;
            }

            $bound = TemplateKeyOrValueOf::getBound($atomic, $codebase);

            if ($bound === null) {
                continue;
            }

            $builder ??= $type->getBuilder();
            $builder->removeType($atomic_key);

            foreach (self::expandTemplateKeyOfAndValueOf($codebase, $bound)->getAtomicTypes() as $bound_atomic) {
                $builder->addType($bound_atomic);
            }
        }

        return $builder ? $builder->freeze() : $type;
    }

    /**
     * The type expanded with $static_class_type when it has `static`, as is otherwise
     *
     * @param ?string $self_class the class declaring the type, whose templates the arguments of `static<...>` are
     */
    public static function expandStatic(
        Codebase $codebase,
        Union $type,
        string|TNamedObject $static_class_type,
        bool $final,
        ?string $self_class = null,
    ): Union {
        return (new ContainsStaticVisitor(with_class_constants: $final))->isIn($type)
            ? self::expandUnion($codebase, $type, $self_class, $static_class_type, null, true, false, $final)
            : $type;
    }

    /**
     * The types of an alias, with `self` and `parent` its class and the parent of its class: unlike `static`, they
     * are known where it is declared, so a recursive alias that names `static` is `mixed`
     *
     * @return non-empty-list<Atomic>
     */
    private static function expandAliasOfItsClass(Codebase $codebase, TTypeAlias $alias): array
    {
        $declaring_class = $codebase->classlikes->getUnAliasedName($alias->declaring_fq_classlike_name);

        // reported where it is declared
        if (self::isCircularTypeAlias($codebase, $declaring_class, $alias->alias_name)
            && self::namesStatic($codebase, $declaring_class, $alias->alias_name)
        ) {
            return [new TMixed(false, $alias->from_docblock)];
        }

        return self::expandAtomic(
            $codebase,
            $alias,
            $declaring_class,
            null,
            $codebase->classlikes->getStorageFor($declaring_class)?->parent_class,
            true,
            true,
        );
    }

    /**
     * The storage of the class type alias a TTypeAlias names, if it is known.
     *
     * @psalm-mutation-free
     */
    public static function getClassTypeAlias(Codebase $codebase, TTypeAlias $atomic): ?ClassTypeAlias
    {
        $atomic = self::getDeclaredAlias($codebase, $atomic);
        $class_storage = self::getStorageOfAlias($codebase, $atomic);

        return $class_storage?->type_aliases[$atomic->alias_name] ?? null;
    }

    /**
     * Whether the types expand to `mixed` because of an alias that no class declares, which is reported where it is
     * imported, unlike for an alias of `mixed`
     *
     * @param non-empty-array<Atomic> $types
     * @psalm-mutation-free
     */
    public static function isOfUnknownAlias(Codebase $codebase, array $types, Union $expanded_type): bool
    {
        if (!$expanded_type->hasMixed()) {
            return false;
        }

        $to_visit = TypeAliasCollector::collect($types);
        $visited = [];

        while (($alias = array_pop($to_visit)) !== null) {
            $id = $alias->declaring_fq_classlike_name . '::' . $alias->alias_name;

            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $type_alias = self::getClassTypeAlias($codebase, $alias);

            // still an import: classes import it from each other
            if ($type_alias === null
                || $type_alias->import !== null
                || $type_alias->replacement_atomic_types === []
            ) {
                return true;
            }

            $to_visit = [...$to_visit, ...TypeAliasCollector::collect($type_alias->replacement_atomic_types)];
        }

        return false;
    }

    /**
     * The alias in the class that declares it, with the same type arguments, for one named in a class that imports it
     *
     * @psalm-mutation-free
     */
    public static function getDeclaredAlias(Codebase $codebase, TTypeAlias $alias): TTypeAlias
    {
        $visited = [];

        // classes that import the alias from each other are reported on the import
        while (!isset($visited[$alias->getId()])) {
            $visited[$alias->getId()] = true;
            $storage = self::getStorageOfAlias($codebase, $alias);
            $import = $storage?->type_aliases[$alias->alias_name]->import ?? null;

            if ($import === null) {
                break;
            }

            $alias = new TTypeAlias($import->declaring_fq_classlike_name, $import->alias_name, $alias->type_params);
        }

        return $alias;
    }

    /**
     * The storage of the class that declares a type alias, null for a class that is unknown or not scanned yet
     *
     * @psalm-mutation-free
     */
    private static function getStorageOfAlias(Codebase $codebase, TTypeAlias $atomic): ?ClassLikeStorage
    {
        $declaring_fq_classlike_name = $codebase->classlikes->getUnAliasedName($atomic->declaring_fq_classlike_name);

        return $codebase->classlikes->doesClassLikeExist(strtolower($declaring_fq_classlike_name))
            ? $codebase->classlikes->getStorageFor($declaring_fq_classlike_name)
            : null;
    }

    /**
     * Whether a class type alias contains itself, through other aliases or not
     *
     * @param bool $unguarded whether it must be with no type around it, like `A = A|int`, which no type is
     * @psalm-mutation-free
     */
    public static function isCircularTypeAlias(
        Codebase $codebase,
        string $fq_classlike_name,
        string $alias_name,
        bool $unguarded = false,
    ): bool {
        $alias_id = strtolower($fq_classlike_name) . '::' . $alias_name;
        $to_visit = [[$fq_classlike_name, $alias_name]];
        $visited = [];

        while ($to_visit) {
            [$declaring_classlike, $name] = array_pop($to_visit);

            $storage = $codebase->classlikes->getStorageFor($declaring_classlike);
            $replacement_atomic_types = $storage->type_aliases[$name]->replacement_atomic_types ?? [];

            if ($replacement_atomic_types === []) {
                continue;
            }

            foreach ($unguarded
                ? TypeAliasCollector::getUnguardedTypeAliases($replacement_atomic_types)
                : TypeAliasCollector::collect($replacement_atomic_types) as $imported_alias
            ) {
                $imported_classlike = $codebase->classlikes->getUnAliasedName(
                    $imported_alias->declaring_fq_classlike_name,
                );
                $imported_id = strtolower($imported_classlike) . '::' . $imported_alias->alias_name;

                if ($imported_id === $alias_id) {
                    return true;
                }

                if (!isset($visited[$imported_id])) {
                    $visited[$imported_id] = true;
                    $to_visit[] = [$imported_classlike, $imported_alias->alias_name];
                }
            }
        }

        return false;
    }

    /**
     * Why a class type alias that contains itself can't be unfolded, if it can't
     */
    public static function getRecursiveAliasError(
        Codebase $codebase,
        string $fq_classlike_name,
        string $alias_name,
    ): ?string {
        // an alias without a type around it is reported where it is declared or imported
        if (!self::isCircularTypeAlias($codebase, $fq_classlike_name, $alias_name)
            || self::isCircularTypeAlias($codebase, $fq_classlike_name, $alias_name, true)
        ) {
            return null;
        }

        // its unfolded type would be kept without its arguments: `Node<T>` imports `Branch<T>`, which names `Node<T>`
        $storage = $codebase->classlikes->getStorageFor($fq_classlike_name);

        if (($storage->type_aliases[$alias_name]->template_params ?? []) !== []) {
            return 'it has templates, so it cannot refer to itself';
        }

        if (self::namesStatic($codebase, $fq_classlike_name, $alias_name)) {
            return 'it refers to itself, so it can\'t use static';
        }

        $alias = new TTypeAlias($fq_classlike_name, $alias_name);
        $id = $fq_classlike_name . '::' . $alias_name;
        self::unfoldParts($codebase, [$alias], $id);

        // `A = array{x?: value-of<B>}` with `B = array<string, A>`
        return isset(self::$computed_from_themselves[$id]) ? 'it is computed from itself' : null;
    }

    /**
     * Whether the type of a class type alias, or of an alias it names, contains `static`
     *
     * @psalm-capabilities read-props
     */
    private static function namesStatic(Codebase $codebase, string $fq_classlike_name, string $alias_name): bool
    {
        $to_visit = [new TTypeAlias($fq_classlike_name, $alias_name)];
        $visited = [];

        while (($alias = array_pop($to_visit)) !== null) {
            $classlike = $codebase->classlikes->getUnAliasedName($alias->declaring_fq_classlike_name);
            $id = strtolower($classlike) . '::' . $alias->alias_name;

            if (isset($visited[$id])) {
                continue;
            }

            $visited[$id] = true;
            $storage = $codebase->classlikes->getStorageFor($classlike);
            $types = $storage->type_aliases[$alias->alias_name]->replacement_atomic_types ?? [];

            if ($types === []) {
                continue;
            }

            if ((new ContainsStaticVisitor(true, true))->isInAny($types)) {
                return true;
            }

            $to_visit = [...$to_visit, ...TypeAliasCollector::collect($types)];
        }

        return false;
    }

    /**
     * Whether a type alias is an alias of an int-mask type, before it is expanded to the literals of its bits.
     *
     * @psalm-pure
     */
    private static function isIntMaskAlias(ClassTypeAlias $type_alias): bool
    {
        // an int-mask of literals is parsed into its values, with its bits kept beside them
        if ($type_alias->int_mask_bits !== null) {
            return true;
        }

        $replacement_atomic_types = $type_alias->replacement_atomic_types;

        return $replacement_atomic_types !== [] && array_all(
            $replacement_atomic_types,
            static fn(Atomic $replacement): bool => $replacement instanceof TIntMask
                || $replacement instanceof TIntMaskOf,
        );
    }

    /**
     * @param-out Atomic $return_type
     * @return non-empty-list<Atomic>
     */
    private function expandPart(Atomic &$return_type): array
    {
        $from_docblock = $return_type->from_docblock;

        $expanded = $this->expandPartOfAnyOrigin($return_type);

        // what a docblock type expands to (constants, masks, key-of...) is declared by the docblock too
        if ($from_docblock) {
            foreach ($expanded as $part) {
                if (!$part->from_docblock) {
                    (new FromDocblockSetter(true))->traverseArray($expanded);

                    break;
                }
            }
        }

        return $expanded;
    }

    /**
     * @param-out Atomic $return_type
     * @return non-empty-list<Atomic>
     * @psalm-suppress ComplexMethod
     */
    private function expandPartOfAnyOrigin(Atomic &$return_type): array
    {
        if ($return_type instanceof TEnumCase) {
            return [$return_type];
        }

        // its id follows bounds that keep growing, so the types holding it are rebuilt to drop their cached ids
        if ($return_type instanceof TTypeVariable) {
            return [new TTypeVariable($return_type->name, $return_type->bounds, $return_type->from_docblock)];
        }

        if ($return_type instanceof TNamedObject) {
            $scalar = self::getScalarOfDocblockName($this->codebase, $return_type);

            if ($scalar !== null) {
                return [$scalar];
            }
        }

        if ($this->evaluate_class_constants && $return_type instanceof TNamedObject) {
            $constant = ConstFetchAnalyzer::getDocblockConstant($this->codebase, $return_type);

            // $return_type stays the class where only a class can be, e.g. in `class-string<Foo>`
            if ($constant !== null) {
                return self::expandGlobalConstant($this->codebase, $constant);
            }
        }

        if (($return_type instanceof TNamedObject
                || $return_type instanceof TTemplateParam
                || $return_type instanceof TIterable
                || $return_type instanceof TObjectWithProperties)
            && $return_type->extra_types
        ) {
            $new_intersection_types = [];

            $extra_types = [];
            foreach ($return_type->extra_types as $extra_type) {
                $this->expandPart($extra_type);

                if ($extra_type instanceof TNamedObject && $extra_type->extra_types) {
                    $new_intersection_types = [...$new_intersection_types, ...$extra_type->extra_types];
                    $extra_type = $extra_type->setIntersectionTypes([]);
                }
                $extra_types[TypeParser::extractIntersectionKey($extra_type)] = $extra_type;
            }

            /** @psalm-suppress ArgumentTypeCoercion */
            $return_type = $return_type->setIntersectionTypes(array_merge($extra_types, $new_intersection_types));
        }

        // the types of the arguments left out are not expanded with their own arguments
        $expand_generic = $this->expand_generic;

        if ($return_type instanceof TNamedObject) {
            // a static type is resolved to the called class, with its own type arguments
            if ($expand_generic && !($return_type->is_static && !$return_type->is_static_resolved)) {
                $generic_type = self::getTypeWithOmittedArguments($this->codebase, $return_type);

                if ($generic_type !== null) {
                    $return_type = $generic_type;
                    $expand_generic = false;
                }
            }

            $is_receiver = false;
            $return_type = $this->expandNamedObject($return_type, $is_receiver);

            // the receiver is expanded already, and expanding its type arguments with itself again never ends
            // when one of them is bound by `static`
            if ($is_receiver) {
                return [$return_type];
            }
        }

        if ($return_type instanceof TTemplateParamClass
            && $return_type->union_bound !== null
        ) {
            $new_union_bound = $this->expand($return_type->union_bound);

            if ($new_union_bound !== $return_type->union_bound) {
                $return_type = new TTemplateParamClass(
                    $return_type->param_name,
                    $return_type->as,
                    $return_type->as_type,
                    $return_type->defining_class,
                    $return_type->from_docblock,
                    $return_type->is_interface,
                    $return_type->is_enum,
                    $return_type->template_bound,
                    $return_type->narrowed_bounds,
                    $new_union_bound,
                );
            }
        } elseif ($return_type instanceof TClassString
            && $return_type->as_type
        ) {
            $new_as_type = $return_type->as_type;

            $this->expandPart($new_as_type);

            if ($new_as_type instanceof TNamedObject && $new_as_type !== $return_type->as_type) {
                $return_type = $return_type->setAs(
                    $new_as_type->value,
                    $new_as_type,
                );
            } elseif ($new_as_type instanceof TTemplateParam
                && !$return_type instanceof TTemplateParamClass
                && $new_as_type->as->isSingleAtomic()
            ) {
                // `static` of a receiver typed by a template is the template: the class-string is of the template
                $bound = $new_as_type->as->getSingleAtomic();

                if ($bound instanceof TNamedObject) {
                    $return_type = new TTemplateParamClass(
                        $new_as_type->param_name,
                        $bound->value,
                        $bound,
                        $new_as_type->defining_class,
                        $return_type->from_docblock,
                        $return_type->is_interface,
                        $return_type->is_enum,
                    );
                }
            }
        } elseif ($return_type instanceof TUnknownClassString
            && $return_type->as_unknown_type
        ) {
            $new_as_type = $return_type->as_unknown_type;

            $this->expandPart($new_as_type);

            if ($new_as_type instanceof TObject && $new_as_type !== $return_type->as_unknown_type) {
                $return_type = new TUnknownClassString(
                    $new_as_type,
                    $return_type->is_loaded,
                    $return_type->from_docblock,
                    $return_type->is_interface,
                    $return_type->is_enum,
                );
            }
        } elseif ($return_type instanceof TTemplateParam
            // a template a callable type declares is no type of its own until the callable is called
            && $return_type->defining_class !== CallableTemplates::OWNER
        ) {
            $new_as_type = $this->expand($return_type->as);

            if ($this->expand_templates) {
                return array_values($new_as_type->getAtomicTypes());
            }

            // `T as (T as X)`, from a `static` bound read on a receiver typed T, is `T as X`
            $bound = $new_as_type->getSingleAtomic();
            if ($new_as_type->isSingleAtomic()
                && $bound instanceof TTemplateParam
                && $bound->param_name === $return_type->param_name
                && $bound->defining_class === $return_type->defining_class
                && !$return_type->extra_types
            ) {
                return [$bound];
            }

            $super = $return_type->super ?? $this->codebase->type_template_lower_bounds->get(
                $return_type->defining_class,
                $return_type->param_name,
            );

            $return_type = $return_type->replaceAs($new_as_type)
                ->replaceSuper($super === null ? null : $this->expand($super));
        }

        if ($return_type instanceof TLiteralClassString) {
            if ($this->self_class !== null && strcasecmp($return_type->value, 'self') === 0) {
                return [$return_type->setValue($this->self_class)];
            }

            if ($this->parent_class !== null && strcasecmp($return_type->value, 'parent') === 0) {
                return [$return_type->setValue($this->parent_class)];
            }

            return [$return_type];
        }

        if ($return_type instanceof TClassConstant) {
            $return_type = $this->replaceSelfAndParent($return_type);
            $declared_type = $this->evaluate_class_constants ? $this->getLateStaticType($return_type) : null;

            if ($declared_type !== null) {
                return array_values($declared_type->getAtomicTypes());
            }

            $static_class = self::getStaticClass($this->self_class, $this->static_class_type);

            if ($static_class !== null) {
                $return_type = $return_type->replaceClassLike('static', $static_class);
            }

            if ($this->evaluate_class_constants
                && $this->codebase->classOrInterfaceOrEnumExists($return_type->fq_classlike_name)
            ) {
                if (strtolower($return_type->const_name) === 'class') {
                    return [new TLiteralClassString($return_type->fq_classlike_name)];
                }

                try {
                    $class_constant = $this->codebase->classlikes->getClassConstantType(
                        $return_type->fq_classlike_name,
                        $return_type->const_name,
                        ReflectionProperty::IS_PRIVATE,
                    );
                } catch (CircularReferenceException) {
                    $class_constant = null;
                }

                if ($class_constant) {
                    return array_values(self::expandClassConstantType(
                        $this->codebase,
                        $class_constant,
                        $return_type->fq_classlike_name,
                        $return_type->const_name,
                    )->getAtomicTypes());
                }
            }

            return [$return_type];
        }

        if ($return_type instanceof TGlobalConstant) {
            return $this->evaluate_class_constants
                ? self::expandGlobalConstant($this->codebase, $return_type)
                : [$return_type];
        }

        if ($return_type instanceof TPropertiesOf) {
            return $this->expandPropertiesOf($return_type);
        }

        if ($return_type instanceof TTypeAlias) {
            return $this->expandTypeAlias($return_type);
        }

        if ($return_type instanceof TKeyOf
            || $return_type instanceof TValueOf
        ) {
            return $this->expandKeyOfValueOf($return_type);
        }

        if ($return_type instanceof TIntMask) {
            if (!$this->evaluate_class_constants) {
                return [new TInt()];
            }

            $potential_ints = [];

            foreach ($return_type->values as $value_type) {
                $new_value_type = $this->expandPart($value_type);

                // a wildcard like `self::FLAG_*` expands to every constant it matches
                $is_wildcard = ($value_type instanceof TClassConstant || $value_type instanceof TGlobalConstant)
                    && str_contains($value_type->const_name, '*');

                if ($is_wildcard) {
                    $wildcard_ints = self::getIntsOfWildcardMatches($new_value_type);

                    if ($wildcard_ints === null || $wildcard_ints === []) {
                        // a global constant wildcard that matches no int stays in the type, for the checker to
                        // report it
                        return $value_type instanceof TGlobalConstant
                            && !array_any($new_value_type, static fn(Atomic $type): bool => $type instanceof TInt)
                            ? [$return_type]
                            : [new TInt()];
                    }

                    $potential_ints = [...$potential_ints, ...$wildcard_ints];

                    continue;
                }

                $new_value_type = reset($new_value_type);

                if (!$new_value_type instanceof TLiteralInt) {
                    // a global constant that is not defined or not an int stays in the type, for the checker to
                    // report it
                    return $value_type instanceof TGlobalConstant && !$new_value_type instanceof TInt
                        ? [$return_type]
                        : [new TInt()];
                }

                $potential_ints[] = $new_value_type->value;
            }

            return IntMask::getSets($potential_ints, $return_type->from_docblock);
        }

        if ($return_type instanceof TIntMaskOf) {
            if (!$this->evaluate_class_constants) {
                return [new TInt()];
            }

            $value_type = $return_type->value;

            $new_value_types = $this->expandPart($value_type);

            $potential_ints = self::getIntsOfWildcardMatches($new_value_types);

            if ($potential_ints === null || $potential_ints === []) {
                return [new TInt()];
            }

            return IntMask::getSets($potential_ints, $return_type->from_docblock);
        }

        if ($return_type instanceof TShapeWithConstantKeys) {
            return $this->expandShapeWithConstantKeys($return_type);
        }

        if ($return_type instanceof TIntersection) {
            return $this->expandIntersection($return_type);
        }

        if ($return_type instanceof TIndexedAccess) {
            return $this->expandIndexedAccess($return_type);
        }

        // the bound of key-of<T> and value-of<T> is that of T, a class constant or an alias in it included
        if ($return_type instanceof TTemplateKeyOf || $return_type instanceof TTemplateValueOf) {
            $as = $this->with($this->expand_generic, false)->expand($return_type->as);

            if ($as === $return_type->as) {
                return [$return_type];
            }

            return [$return_type instanceof TTemplateKeyOf
                ? new TTemplateKeyOf(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $as,
                    $return_type->from_docblock,
                )
                : new TTemplateValueOf(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $as,
                    $return_type->from_docblock,
                )];
        }

        if ($return_type instanceof TTemplateIndexedAccess) {
            $offset = $this->with($this->expand_generic, false)->expand($return_type->offset);

            return [$offset === $return_type->offset ? $return_type : new TTemplateIndexedAccess(
                $return_type->array_param_name,
                $offset,
                $return_type->defining_class,
                $return_type->from_docblock,
                $return_type->as,
            )];
        }

        if ($return_type instanceof TConditional) {
            return $this->expandConditional($return_type);
        }

        if ($return_type instanceof TArray
            || $return_type instanceof TGenericObject
            || $return_type instanceof TIterable
        ) {
            $type_params = $return_type->type_params;
            foreach ($type_params as &$type_param) {
                $type_param = $this->with(
                    // a bare `Bar` in `Foo<Bar>` holds any `Bar`, unlike `Bar<bound>` of a template that is not
                    // covariant
                    $expand_generic
                        && !($return_type instanceof TGenericObject
                            && self::hasBareInvariantClass($this->codebase, $type_param)),
                    $this->expand_templates,
                )->expand($type_param);
            }
            unset($type_param);

            if ($return_type instanceof TArray) {
                $type_params[0] = ArrayAnalyzer::castArrayKeyType($type_params[0]);
            }

            // `Foo<A>` leaving out trailing templates with a default, `Foo[pure]` for a class with type templates,
            // `Foo<*>` knowing the template's bound
            if ($return_type instanceof TGenericObject
                && $this->codebase->classlike_storage_provider->has($return_type->value)
            ) {
                $class_storage = $this->codebase->classlike_storage_provider->get($return_type->value);

                // the variance of the template's declaration written again (`Source<covariant X>` for
                // `@template-covariant T`) is the same type as without it
                if ($return_type->getProjections() !== []) {
                    $return_type = $return_type->setProjections(array_filter(
                        $return_type->getProjections(),
                        static fn(TypeArgumentProjection $projection, int $offset): bool => match ($projection) {
                            TypeArgumentProjection::Covariant
                                => $class_storage->getTemplateVariance($offset) !== TemplateVariance::Covariant,
                            TypeArgumentProjection::Contravariant
                                => $class_storage->getTemplateVariance($offset) !== TemplateVariance::Contravariant,
                            default => true,
                        },
                        ARRAY_FILTER_USE_BOTH,
                    ));
                }

                $type_params = StarProjection::boundStars(
                    $return_type,
                    PurityArguments::align(
                        TemplateDefaults::fillAndExpandTypeArguments(
                            $type_params,
                            $class_storage,
                            $this->codebase,
                            $return_type->from_docblock,
                        ),
                        $class_storage,
                    ),
                    $class_storage,
                    $this->codebase,
                );
            }

            /**
             * @psalm-suppress InvalidArgument Psalm bug
             * @psalm-suppress ArgumentTypeCoercion Psalm bug
             */
            $return_type = $return_type instanceof TGenericObject
                ? $return_type->setHeldTypes($type_params)
                : $return_type->setTypeParams($type_params);

            // the purity of an iterable may name a type alias (`iterable[Storage]`)
            if ($return_type instanceof TIterable) {
                $return_type = $return_type->setPurity($this->expand($return_type->purity));
            }
        } elseif ($return_type instanceof TKeyedArray && $return_type->hasDisjointMembers()) {
            $members = $return_type->getDisjointMembers();
            $shapes = [];
            foreach ($members as $shape) {
                $shapes = [...$shapes, ...$this->expandPart($shape)];
            }
            if ($shapes !== $members) {
                $types = TypeCombiner::combine($shapes, $this->codebase)->getAtomicTypes();
                if (($types['array'] ?? null) instanceof TKeyedArray) {
                    $types['array'] = $types['array']
                        ->setRefinesNativeArray($return_type->refines_native_array)
                        ->setFromDocblock($return_type->from_docblock);
                }

                return array_values($types);
            }
        } elseif ($return_type instanceof TKeyedArray) {
            if (isset($return_type->class_strings['self']) || isset($return_type->class_strings['parent'])) {
                $return_type = $this->replaceSelfAndParent($return_type);
            }

            $properties = $return_type->properties;
            foreach ($properties as $k => $property_type) {
                $expanded_type = $this->expand($property_type);
                // an array written to is copied
                if ($expanded_type !== $property_type) {
                    $properties[$k] = $expanded_type;
                }
            }
            $fallback_params = $return_type->fallback_params;
            if ($fallback_params) {
                foreach ($fallback_params as $k => $property_type) {
                    $expanded_type = $this->expand($property_type);
                    if ($k === 0) {
                        $expanded_type = ArrayAnalyzer::castArrayKeyType($expanded_type);
                    }
                    if ($expanded_type !== $property_type) {
                        $fallback_params[$k] = $expanded_type;
                    }
                }
            }
            $return_type = $return_type->withItems($properties, $fallback_params);
        }

        if ($return_type instanceof TObjectWithProperties) {
            $properties = $return_type->properties;
            foreach ($properties as &$property_type) {
                $property_type = $this->expand($property_type);
            }
            unset($property_type);
            $return_type = $return_type->setProperties($properties);
        }

        if ($return_type instanceof TCallableObject && $return_type->callable !== null) {
            $callable = $return_type->callable;
            $this->expandPart($callable);
            if ($callable !== $return_type->callable) {
                /** @var TCallable $callable */
                $return_type = (new TCallableObject($return_type->from_docblock, $callable))
                    ->setIntersectionTypes($return_type->extra_types);
            }
        }

        if ($return_type instanceof TCallable
            || $return_type instanceof TClosure
        ) {
            $params = $return_type->params;
            if ($params) {
                foreach ($params as &$param) {
                    if ($param->type) {
                        $param = $param->setType($this->expand($param->type));
                    }

                    if ($param->out_type) {
                        $param = $param->setOutType($this->expand($param->out_type));
                    }
                }
                unset($param);
            }
            $sub_return_type = $return_type->return_type;
            if ($sub_return_type) {
                $sub_return_type = $this->expand($sub_return_type);
            }

            $return_type = $return_type->replace(
                $params,
                $sub_return_type,
            );

            // the purity may name a type alias (`Closure[Storage]`)
            if (!Capabilities::isPurityType($return_type->purity) || $return_type->purity->hasTypeAlias()) {
                $return_type = $return_type->setPurity($this->expand($return_type->purity));
            }

            if ($return_type->templates !== null) {
                $templates = [];

                foreach ($return_type->templates as $template) {
                    $templates[] = $template->replace(
                        $this->expand($template->as),
                        $template->default === null ? null : $this->expand($template->default),
                    );
                }

                $return_type = $return_type->setTemplates($templates);
            }
        }

        return [$return_type];
    }

    /**
     * The scalar a name like `Boolean` written in a docblock is, if no class has the name
     */
    public static function getScalarOfDocblockName(Codebase $codebase, TNamedObject $type): ?Atomic
    {
        if ($type->scalar === null
            || $type::class !== TNamedObject::class
            || $type->is_static
            || $type->extra_types
            || $codebase->classOrInterfaceOrEnumExists($type->value)
            || ConstFetchAnalyzer::getDocblockConstant($codebase, $type) !== null
        ) {
            return null;
        }

        return Atomic::create($type->scalar, from_docblock: $type->from_docblock);
    }

    /**
     * Whether a class of the type is used without arguments for a bounded template that is not covariant
     */
    private static function hasBareInvariantClass(Codebase $codebase, Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                continue;
            }

            foreach ([$atomic_type, ...array_values($atomic_type->extra_types)] as $class_type) {
                if ($class_type::class !== TNamedObject::class
                    || !$codebase->classOrInterfaceExists($class_type->value)
                ) {
                    continue;
                }

                // null for a class that exists but is not scanned yet
                $storage = $codebase->classlikes->getStorageFor($class_type->value);

                if ($storage === null) {
                    continue;
                }

                foreach (array_values($storage->template_types ?? []) as $offset => $type_map) {
                    $bound = reset($type_map);

                    if (!$bound->hasMixed()
                        && !Capabilities::isPurityType($bound)
                        && $storage->getTemplateVariance($offset) !== TemplateVariance::Covariant
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private function expandNamedObject(TNamedObject $return_type, bool &$is_receiver): TNamedObject|TTemplateParam
    {
        $return_type_lc = strtolower($return_type->value);

        if ($this->static_class_type !== null && ($return_type_lc === 'static' || $return_type_lc === '$this')) {
            $is_static = $return_type->is_static;
            $is_static_resolved = null;
            if (!$this->final) {
                $is_static = true;
                $is_static_resolved = true;
            }
            if (is_string($this->static_class_type)) {
                $return_type = self::setStaticClass(
                    $this->codebase,
                    $return_type,
                    $this->static_class_type,
                    $this->self_class,
                    $is_static,
                    $is_static_resolved,
                );
            } else {
                $generic_receiver = $this->static_class_type instanceof TTemplateParam
                    ? self::getGenericBound($this->static_class_type)
                    : $this->static_class_type;

                // a template receiver is its bound with the other type arguments: `C` only stands for itself.
                // `static<U>` keeps its type arguments on a receiver written without any, if its class has templates
                if ($return_type instanceof TGenericObject
                    && $generic_receiver instanceof TNamedObject
                    && ($generic_receiver instanceof TGenericObject
                        ? $generic_receiver === $this->static_class_type
                            || !self::haveSameTypeParams($return_type, $generic_receiver)
                        : $this->codebase->classlike_storage_provider->has($generic_receiver->value)
                            && ($this->codebase->classlike_storage_provider->get($generic_receiver->value)
                                ->template_types ?? []) !== [])
                ) {
                    $receiver_storage = $this->codebase->classlike_storage_provider->has($generic_receiver->value)
                        ? $this->codebase->classlike_storage_provider->get($generic_receiver->value)
                        : null;

                    // a template bound by a final class can only be that class
                    if ($generic_receiver !== $this->static_class_type && $receiver_storage?->final) {
                        $is_static = $return_type->is_static;
                        $is_static_resolved = null;
                    }

                    $return_type = self::setStaticClass(
                        $this->codebase,
                        $return_type,
                        $generic_receiver->value,
                        $this->self_class,
                        $is_static,
                        $is_static_resolved,
                    );

                    if ($receiver_storage !== null && $return_type instanceof TGenericObject) {
                        $type_params = PurityArguments::trim(
                            $return_type->type_params,
                            $receiver_storage,
                        );

                        if ($type_params !== [] && count($type_params) !== count($return_type->type_params)) {
                            $return_type = $return_type->setTypeParams($type_params);
                        }
                    }

                    $return_type = $return_type->setIntersectionTypes(array_merge(
                        $return_type->extra_types,
                        $generic_receiver->extra_types,
                        $this->static_class_type->extra_types,
                    ));
                } else {
                    $receiver = $this->static_class_type instanceof TNamedObject
                        ? $this->static_class_type->setIsStatic($is_static, $is_static_resolved)
                        : $this->static_class_type;

                    $return_type = self::intersectReceiver($this->codebase, $receiver, $return_type->extra_types);
                    $is_receiver = true;
                }
            }
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $this->static_class_type instanceof TNamedObject
            && self::isOrExtends($this->codebase, $this->static_class_type->value, $return_type->value)
        ) {
            // The called class already includes the declaring class's constraints.
            $return_type = self::intersectReceiver($this->codebase, $this->static_class_type, $return_type->extra_types)
                ->setIsStatic(!$this->final, true);
            $is_receiver = true;
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $this->static_class_type instanceof TTemplateParam
            && self::templateExtends($this->codebase, $this->static_class_type, $return_type->value)
        ) {
            // the template is the called class, which already includes the declaring class's constraints
            $return_type = self::intersectReceiver(
                $this->codebase,
                $this->static_class_type,
                $return_type->extra_types,
            );
            $is_receiver = true;
        } elseif ($return_type->is_static && !$return_type->is_static_resolved
            && ($this->static_class_type instanceof TNamedObject
                || $this->static_class_type instanceof TTemplateParam)
        ) {
            $return_type_types = $return_type->getIntersectionTypes();
            $receiver = $this->static_class_type->setIntersectionTypes([]);
            $is_static = !$this->final;

            // `Marker&static` is the called class and a `Marker`: the called class is the late static one
            if ($receiver instanceof TNamedObject && $receiver->getKey(false) !== $return_type->getKey(false)) {
                $receiver = $receiver->setIsStatic($is_static || $receiver->is_static);
                $is_static = false;
            }

            foreach ([$receiver, ...$this->static_class_type->extra_types] as $added) {
                if ($added->getKey(false) === $return_type->getKey(false)) {
                    continue;
                }

                // the called class's `static` is bound here, a later call on another receiver must not rebind it
                if ($added instanceof TNamedObject && $added->is_static) {
                    $added = $added->setIsStatic(true, true);
                }

                $return_type_types[$added->getKey()] = $added;
            }
            $return_type = $return_type->setIntersectionTypes($return_type_types)
                ->setIsStatic($is_static, true);
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && is_string($this->static_class_type)
            && !$this->final
            && $this->codebase->classOrInterfaceExists($this->static_class_type)
            && (strtolower($this->static_class_type) === strtolower($return_type->value)
                || $this->codebase->classExtendsOrImplements($this->static_class_type, $return_type->value))
        ) {
            $return_type = $return_type->setValueIsStatic($this->static_class_type, true, true);
        } elseif ($return_type->is_static
            // a `static` resolved to another class, as the caller's, is not the called class's
            && (!$return_type->is_static_resolved
                || strtolower($return_type->value) === strtolower((string) $this->static_class_type))
            && is_string($this->static_class_type)
            && $this->final
            && (
                $return_type->value === $this->self_class
                || ($this->self_class !== null &&
                    ($this->codebase->classExtends($return_type->value, $this->self_class)
                        || $this->codebase->classExtends($this->self_class, $return_type->value)
                    )
                )
            )
        ) {
            $return_type = $return_type->setValueIsStatic(
                $this->static_class_type,
                false,
            );
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && is_string($this->static_class_type)
            && strtolower($return_type->value) !== strtolower($this->static_class_type)
            && $this->codebase->classOrInterfaceOrEnumExists($this->static_class_type)
        ) {
            // `Marker&static` is the class and a `Marker`, which the class may not implement or which may hold type
            // arguments, as `I<int>&static` does
            $return_type = $return_type
                ->setIsStatic(false)
                ->addIntersectionType(new TNamedObject(
                    $this->static_class_type,
                    !$this->final,
                    from_docblock: $return_type->from_docblock,
                ));
        } elseif ($this->self_class !== null && $return_type_lc === 'self') {
            $return_type = $return_type->setValue($this->self_class);
        } elseif ($this->parent_class !== null && $return_type_lc === 'parent') {
            $return_type = $return_type->setValue($this->parent_class);
        } else {
            $written_value = $return_type->value;
            $new_value = $this->codebase->classlikes->getUnAliasedName($written_value);
            $return_type = $return_type->setValue($new_value);

            if ($new_value !== $written_value && $return_type->text === null) {
                /** @psalm-suppress InaccessibleProperty setValue() just cloned the type */
                $return_type->text = '\\' . $written_value;
            }
        }

        return $return_type;
    }

    /**
     * A class named without the type arguments its templates have a bound for, with what they are left to
     */
    private static function getTypeWithOmittedArguments(Codebase $codebase, TNamedObject $return_type): ?TGenericObject
    {
        if ($return_type::class !== TNamedObject::class
            || $return_type->extra_types
            || !$codebase->classOrInterfaceExists($return_type->value)
        ) {
            return null;
        }

        // null for a class that exists but is not scanned yet
        $container_class_storage = $codebase->classlikes->getStorageFor($return_type->value);

        if ($container_class_storage !== null
            && $container_class_storage->template_types !== null
            && $container_class_storage->template_types !== []
            && array_any(
                $container_class_storage->template_types,
                static fn($type_map): bool => !reset($type_map)->hasMixed(),
            )
        ) {
            $omitted_arguments = [];

            foreach ($container_class_storage->template_types as $template_name => $type_map) {
                $omitted_arguments[$template_name][array_key_first($type_map)]
                    = PurityArguments::getOmittedArgument(reset($type_map));
            }

            $type_params = [];

            // a bound naming the other templates of the class (`TIterator as Iterator[TPurity]<TKey, TValue>`)
            // holds what they are left to
            foreach ($omitted_arguments as $template_name => $omitted_argument) {
                $other_arguments = $omitted_arguments;
                unset($other_arguments[$template_name]);

                $type_params[] = TemplateDefaults::resolve(
                    reset($omitted_argument),
                    new TemplateResult([], $other_arguments),
                    null,
                );
            }

            return (new TGenericObject(
                $return_type->value,
                $type_params,
            ))->setProjections(array_fill(
                0,
                PurityArguments::countTypeTemplates($container_class_storage),
                TypeArgumentProjection::Omitted,
            ))->setIsStatic($return_type->is_static, $return_type->is_static_resolved);
        }

        return null;
    }

    /**
     * The called class with the types a declared `static` is intersected with, as in `static&object{id: int}`
     *
     * @template T of TNamedObject|TTemplateParam
     * @param T $receiver
     * @param array<string, TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject> $types
     * @return T
     */
    private static function intersectReceiver(
        Codebase $codebase,
        TNamedObject|TTemplateParam $receiver,
        array $types,
    ): TNamedObject|TTemplateParam {
        $receiver_types = $receiver->extra_types;

        foreach ($types as $key => $type) {
            if ($type->getKey(false) === $receiver->getKey(false)) {
                unset($types[$key]);
            }

            $receiver_type = $receiver_types[$key] ?? null;

            // every object shape has the same key
            if ($type instanceof TObjectWithProperties && $receiver_type instanceof TObjectWithProperties) {
                try {
                    $receiver_types[$key] = TypeParser::mergeObjectShapes($codebase, $receiver_type, $type);
                } catch (TypeParseTreeException) {
                    // no value has both types of a property: the declared type is the one returned
                    $receiver_types[$key] = $type;
                }
            }
        }

        return $receiver->setIntersectionTypes([...$types, ...$receiver_types]);
    }

    /**
     * Whether $class_name is $possible_parent or extends or implements it, as an interface extending it does
     *
     * @psalm-pure
     */
    public static function isOrExtends(Codebase $codebase, string $class_name, string $possible_parent): bool
    {
        return strtolower($class_name) === strtolower($possible_parent)
            || $codebase->classExtendsOrImplements($class_name, $possible_parent)
            || $codebase->interfaceExtends($class_name, $possible_parent);
    }

    /**
     * Whether every class the template may be is $class_name or extends or implements it
     */
    private static function templateExtends(Codebase $codebase, TTemplateParam $template, string $class_name): bool
    {
        foreach ($template->as->getAtomicTypes() as $bound) {
            if (!$bound instanceof TNamedObject
                || ($bound::class !== TNamedObject::class && !$bound instanceof TGenericObject)
                || (strtolower($bound->value) !== strtolower($class_name)
                    && (!$codebase->classOrInterfaceExists($bound->value)
                        || !self::isOrExtends($codebase, $bound->value, $class_name)))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * `static` resolved to the called class. The type arguments of `static<...>` are those of the class declaring it
     * ($self_class): a subclass takes those its `@extends` passes straight to it, and is left without type arguments
     * when one of its templates isn't passed that way
     */
    private static function setStaticClass(
        Codebase $codebase,
        TNamedObject $static,
        string $called_class,
        ?string $self_class,
        bool $is_static,
        ?bool $is_static_resolved,
    ): TNamedObject {
        $static = $static->setValueIsStatic($called_class, $is_static, $is_static_resolved);

        if (!$static instanceof TGenericObject
            || $self_class === null
            || strtolower($self_class) === strtolower($called_class)
            || !$codebase->classlike_storage_provider->has($self_class)
            || !$codebase->classlike_storage_provider->has($called_class)
        ) {
            return $static;
        }

        return AssertionReconciler::inferTemplateParamsFromParent(
            $codebase,
            new TNamedObject($static->value, $static->is_static, false, $static->extra_types),
            (new TGenericObject(
                $codebase->classlike_storage_provider->get($self_class)->name,
                $static->type_params,
            ))->setProjections($static->getProjections()),
            check_bounds: false,
        )->setIsStatic($is_static, $is_static_resolved);
    }

    /**
     * @psalm-pure
     */
    private static function getGenericBound(TTemplateParam $template): ?TGenericObject
    {
        $bound_types = $template->as->getAtomicTypes();
        $bound = reset($bound_types);

        return count($bound_types) === 1 && $bound instanceof TGenericObject ? $bound : null;
    }

    /**
     * The ints that the constants matched by a wildcard like `self::FLAG_*` have, ignoring the constants
     * that are not flags. Null if a matched constant isn't known to be an int.
     *
     * @psalm-pure
     * @param array<Atomic> $matched_types
     * @return list<int>|null
     */
    private static function getIntsOfWildcardMatches(array $matched_types): ?array
    {
        $ints = [];

        foreach ($matched_types as $matched_type) {
            if ($matched_type instanceof TString
                || $matched_type instanceof TFloat
                || $matched_type instanceof TBool
                || $matched_type instanceof TNull
                || $matched_type instanceof TArray
                || $matched_type instanceof TKeyedArray
                || $matched_type instanceof TNamedObject
                || $matched_type instanceof TObject
            ) {
                continue;
            }

            if (!$matched_type instanceof TLiteralInt) {
                return null;
            }

            $ints[] = $matched_type->value;
        }

        return $ints;
    }

    /**
     * @psalm-pure
     */
    private static function haveSameTypeParams(TGenericObject $a, TGenericObject $b): bool
    {
        if (count($a->type_params) !== count($b->type_params)) {
            return false;
        }

        foreach ($a->type_params as $offset => $type_param) {
            if ($type_param->getId() !== $b->type_params[$offset]->getId()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The array or object shape whose keys are class constants, once they are known
     *
     * @return non-empty-list<Atomic>
     */
    private function expandShapeWithConstantKeys(TShapeWithConstantKeys $shape): array
    {
        if (!$this->evaluate_class_constants) {
            return [$shape];
        }

        $properties = [];

        foreach ($shape->properties as $key => $value) {
            if (isset($shape->constant_keys[$key])) {
                $constant = $shape->constant_keys[$key];
                $key = self::getShapeConstantKey($this->expandPart($constant));
            }

            // the checker reports a key that is not defined, not an int or string, or given twice
            if ($key === null || $key === false || isset($properties[$key])) {
                $properties = [];
                break;
            }

            $properties[$key] = $value;
        }

        if ($properties === []) {
            return $shape->type === 'object'
                ? [new TObject($shape->from_docblock)]
                : [new TArray(
                    [Type::getArrayKey($shape->from_docblock), Type::getMixed(false, $shape->from_docblock)],
                    $shape->from_docblock,
                )];
        }

        $expanded_shape = match ($shape->type) {
            'object' => new TObjectWithProperties($properties, [], [], $shape->from_docblock),
            'callable-array' => TKeyedArray::makeCallable(
                $properties,
                $shape->class_strings,
                false,
                $shape->from_docblock,
            ),
            'array' => TKeyedArray::make(
                $properties,
                $shape->class_strings,
                $shape->fallback_params,
                false,
                $shape->from_docblock,
            ),
        };

        if ($shape->non_empty && $expanded_shape instanceof TKeyedArray) {
            $expanded_shape = $expanded_shape->setNonEmpty();
        }

        return $this->expandPart($expanded_shape);
    }

    /**
     * The key a class constant gives to a shape, from what the constant expands to
     *
     * @param non-empty-list<Atomic> $constant_types
     * @return int|string|false|null null if the constant is not known, false if it is not a single int or string
     * @psalm-pure
     */
    public static function getShapeConstantKey(array $constant_types): int|string|false|null
    {
        $constant_type = $constant_types[0];

        return match (true) {
            $constant_type instanceof TClassConstant => null,
            count($constant_types) > 1 => false,
            $constant_type instanceof TLiteralString, $constant_type instanceof TLiteralInt => $constant_type->value,
            default => false,
        };
    }

    /**
     * Intersects the types of an intersection once the class constants and type aliases they refer to are known
     *
     * @return non-empty-list<Atomic>
     */
    private function expandIntersection(TIntersection $return_type): array
    {
        $types = [];

        foreach ($return_type->types as $type) {
            $types[] = $this->expand($type);
        }

        try {
            $atomic_types = TypeParser::intersectTypes(
                array_map(static fn(Union $type): array => array_values($type->getAtomicTypes()), $types),
                $this->codebase,
                $return_type->from_docblock,
            );
        } catch (TypeParseTreeException) {
            // intersected once the class constants and type aliases its types refer to are evaluated, and an offset
            // access once its templates are bound
            if (!$this->evaluate_class_constants || array_any($types, TypeParser::hasIndexedAccess(...))) {
                return [$return_type->setTypes($types)];
            }

            // Psalm has no type for the intersection: as a docblock type it can't parse, it's ignored (and reported
            // by TypeChecker)
            return [new TMixed(false, $return_type->from_docblock)];
        }

        // an intersection no value has all the types of, reported by TypeChecker when the declared type is one
        return $atomic_types === [] ? [new TNever($return_type->from_docblock)] : $atomic_types;
    }

    /**
     * What the type before the brackets gives at the offset, once the templates, class constants and type aliases
     * they refer to are known: mixed if it has nothing there
     *
     * @return non-empty-list<Atomic>
     */
    private function expandIndexedAccess(TIndexedAccess $return_type): array
    {
        // where the templates are not bound, as in the function declaring them, they stand for their bounds
        $at_bounds = $this->expand_templates || $this->evaluate_conditional_types;

        $expander = $this->with($this->expand_generic, $at_bounds);
        $array_type = $return_type->array_type;
        $offset = $return_type->offset;

        if ($at_bounds) {
            $array_type = self::getTemplateIndexedAccessesAsOffsetAccesses($array_type);
            $offset = self::getTemplateIndexedAccessesAsOffsetAccesses($offset);
        }

        $array_type = $expander->expand($array_type);
        $offset = $expander->expand($offset);

        if ($at_bounds) {
            $array_type = self::expandTemplateKeyOfAndValueOf($this->codebase, $array_type);
            $offset = self::expandTemplateKeyOfAndValueOf($this->codebase, $offset);
        }

        $type = self::getKnownIndexedAccessType($array_type, $offset, $this->codebase);

        if ($type === false) {
            return [$return_type->setTypes($array_type, $offset)];
        }

        // a `never` would end the code that reads the offset
        return $type === null || $type->isNever()
            ? [new TMixed(false, $return_type->from_docblock)]
            : array_values($type->getAtomicTypes());
    }

    /**
     * `T[K]` as `(T)[K]`, which reads the bound of `T` at the offset rather than every value of it
     *
     * @psalm-pure
     */
    private static function getTemplateIndexedAccessesAsOffsetAccesses(Union $type): Union
    {
        $builder = null;

        foreach ($type->getAtomicTypes() as $atomic_key => $atomic) {
            if ($atomic instanceof TTemplateIndexedAccess && $atomic->as !== null) {
                $builder ??= $type->getBuilder();
                $builder->removeType($atomic_key);
                $builder->addType(new TIndexedAccess($atomic->as, $atomic->offset, $atomic->from_docblock));
            }
        }

        return $builder ? $builder->freeze() : $type;
    }

    /**
     * What `$array_type` gives at the offset: false while either depends on a template, a class constant or a type
     * alias, and null if it has nothing there
     */
    public static function getKnownIndexedAccessType(
        Union $array_type,
        Union $offset,
        Codebase $codebase,
    ): Union|false|null {
        $template_collector = new TemplateTypeCollector(true);
        $template_collector->traverse($array_type);
        $template_collector->traverse($offset);

        if ($template_collector->getTemplateTypes() !== []
            || array_any($array_type->getAtomicTypes(), TypeParser::hasUnresolvedReference(...))
            || array_any($offset->getAtomicTypes(), TypeParser::hasUnresolvedReference(...))
        ) {
            return false;
        }

        // a type variable is read as what it holds so far
        return TemplateInferredTypeReplacer::getIndexedAccessType(
            TypeVariableResolver::resolveTopLevel($array_type, $codebase),
            TypeVariableResolver::resolveTopLevel($offset, $codebase),
            $codebase,
        );
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private function expandConditional(TConditional $return_type): array
    {
        if ($this->evaluate_class_constants
            && !$return_type->is_condition_widened
            && self::hasLateStaticConstant(
                $this->codebase,
                $return_type->conditional_type,
                $this->self_class,
                $this->static_class_type,
                $this->final,
            )
        ) {
            $return_type = $return_type->setIsConditionWidened();
        }

        if (!$this->evaluate_conditional_types) {
            return [$return_type->setTypes(
                $this->expand($return_type->as_type),
                $this->expand($return_type->conditional_type),
                $this->expand($return_type->if_type),
                $this->expand($return_type->else_type),
            )];
        }

        $assertion = null;

        if (!$return_type->is_condition_widened && $return_type->conditional_type->isSingleAtomic()) {
            $condition = $return_type->conditional_type->getSingleAtomic();
            $candidate = $this->expandPart($condition);

            if (count($candidate) === 1) {
                $assertion = new IsType($candidate[0]);
            }
        }

        return array_values(TypeCombiner::combine(
            [
                ...$this->expandBranch($return_type, $return_type->if_type, $assertion, false),
                ...$this->expandBranch($return_type, $return_type->else_type, $assertion, true),
            ],
            $this->codebase,
        )->getAtomicTypes());
    }

    /**
     * The types of a branch of the conditional, where its template is what the condition says, or isn't in the else
     * branch
     *
     * @return non-empty-list<Atomic>
     */
    private function expandBranch(
        TConditional $conditional,
        Union $branch,
        ?IsType $assertion,
        bool $is_else,
    ): array {
        $narrowed_branch = $branch;

        if ($conditional->subject_type === null) {
            (new TemplateBoundNarrower(
                $conditional->param_name,
                $conditional->defining_class,
                $conditional->conditional_type,
                $this->codebase,
                $is_else,
            ))->traverse($narrowed_branch);
        }

        $types = [];

        foreach ($narrowed_branch->getAtomicTypes() as $atomic_type) {
            $types = [...$types, ...$this->expandPart($atomic_type)];
        }

        if ($assertion === null
            || $conditional->subject_type !== null
            || !self::isTheConditionalTemplate($conditional, $branch)
        ) {
            return $types;
        }

        $type = TypeCombiner::combine($types, $this->codebase);

        return array_values(($is_else
            ? SimpleNegatedAssertionReconciler::reconcile($this->codebase, $assertion, $type)
            : SimpleAssertionReconciler::reconcile($assertion, $this->codebase, $type)
        )?->getAtomicTypes() ?? $types);
    }

    /**
     * Whether expanding $type widens a `static::NAME` it has to the declared type of the constant: what is of the
     * expanded type may then not be of $type
     */
    public static function hasLateStaticConstant(
        Codebase $codebase,
        Union $type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        bool $final,
    ): bool {
        $collector = new StaticConstantCollector();
        $collector->traverse($type);

        return array_any(
            $collector->getConstants(),
            static fn(TClassConstant $constant): bool => self::getLateStaticConstantType(
                $codebase,
                $constant,
                $self_class,
                $static_class_type,
                $final,
            ) !== null,
        );
    }

    /**
     * The type $type of the constant $const_name of $fq_class_name, with the constants it names where its docblock does
     * (`@var self::STATUS_*`, as a stub constant has for its value) expanded
     */
    public static function expandClassConstantType(
        Codebase $codebase,
        Union $type,
        string $fq_class_name,
        string $const_name,
    ): Union {
        $class_storage = $codebase->classlikes->getStorageFor($fq_class_name);
        $constant_id = strtolower($fq_class_name) . '::' . $const_name;

        // a constant whose docblock names itself
        if ($class_storage === null || isset(self::$expanding_constants[$constant_id])) {
            return $type;
        }

        self::$expanding_constants[$constant_id] = true;

        try {
            $expanded = ClassConstAnalyzer::expandDeclaredType($codebase, $type, $class_storage, $const_name);
        } finally {
            unset(self::$expanding_constants[$constant_id]);
        }

        // a constant that may be a float from an overflow stays one where it is fetched
        return $expanded->from_calculation === $type->from_calculation
            ? $expanded
            : $expanded->setProperties(['from_calculation' => $type->from_calculation]);
    }

    /**
     * The declared type of $constant if it is a `static::NAME` that a subclass of the class `static` stands for may
     * override, null otherwise
     */
    private static function getLateStaticConstantType(
        Codebase $codebase,
        TClassConstant $constant,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        bool $final,
    ): ?Union {
        if (strtolower($constant->fq_classlike_name) !== 'static') {
            return null;
        }

        $static_class = self::getStaticClass($self_class, $static_class_type);

        return $static_class === null || self::isExactClass($static_class_type, $final)
            ? null
            : ClassConstAnalyzer::getDeclaredTypeOfOverridableConstant($codebase, $static_class, $constant->const_name);
    }

    private function getLateStaticType(TClassConstant $constant): ?Union
    {
        return self::getLateStaticConstantType(
            $this->codebase,
            $constant,
            $this->self_class,
            $this->static_class_type,
            $this->final,
        );
    }

    /**
     * The class whose constants and properties `static` names
     *
     * @psalm-pure
     */
    private static function getStaticClass(
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
    ): ?string {
        return match (true) {
            $static_class_type instanceof TNamedObject => $static_class_type->value,
            is_string($static_class_type) => $static_class_type,
            default => $self_class,
        };
    }

    /**
     * Whether `static` is known to be that class, not one of its subclasses
     *
     * @psalm-pure
     */
    private static function isExactClass(
        string|TNamedObject|TTemplateParam|null $static_class_type,
        bool $final,
    ): bool {
        return $static_class_type instanceof TNamedObject
            // `new static()` is of a definite class too, but not of a known one
            ? $static_class_type->definite_class && !$static_class_type->is_static
            : $final && is_string($static_class_type);
    }

    /**
     * `static::NAME` with the class `static` stands for, if no subclass of it can give the constant another value
     */
    private function replaceStaticOfFinalConstant(TClassConstant $constant): TClassConstant
    {
        $static_class = self::getStaticClass($this->self_class, $this->static_class_type);

        if ($static_class === null || strtolower($constant->fq_classlike_name) !== 'static') {
            return $constant;
        }

        $storage = $this->codebase->classlikes->getStorageFor($static_class);

        return self::isExactClass($this->static_class_type, $this->final)
            || $storage?->final
            || ($storage?->constants[$constant->const_name]->final ?? false)
                ? $constant->replaceClassLike('static', $static_class)
                : $constant;
    }

    /**
     * @template T of TClassConstant|TKeyedArray|TPropertiesOf
     * @param T $type
     * @return T
     * @psalm-mutation-free
     */
    private function replaceSelfAndParent(
        TClassConstant|TKeyedArray|TPropertiesOf $type,
    ): TClassConstant|TKeyedArray|TPropertiesOf {
        if ($this->self_class !== null) {
            $type = $type->replaceClassLike('self', $this->self_class);
        }

        return $this->parent_class === null ? $type : $type->replaceClassLike('parent', $this->parent_class);
    }

    /**
     * The types of a class type alias: `mixed` for one that no class declares, which is reported where it is imported
     *
     * @return non-empty-list<Atomic>
     */
    private function expandTypeAlias(TTypeAlias $return_type): array
    {
        if (!$this->evaluate_class_constants) {
            return [$return_type];
        }

        $return_type = self::getDeclaredAlias($this->codebase, $return_type);
        $class_storage = self::getStorageOfAlias($this->codebase, $return_type);

        if ($class_storage === null) {
            return [new TMixed(false, $return_type->from_docblock)];
        }

        $type_alias_name = $return_type->alias_name;
        $type_alias = $class_storage->type_aliases[$type_alias_name] ?? null;
        $replacement_atomic_types = $type_alias === null
            ? []
            : self::getTypesOfAlias(
                $this->codebase,
                $type_alias,
                $class_storage->name,
                $type_alias_name,
                $return_type->type_params,
            );

        if ($replacement_atomic_types === []) {
            return [new TMixed(false, $return_type->from_docblock)];
        }

        $type_alias_id = $class_storage->name . '::' . $type_alias_name;

        // a template default can come back to an alias that is not circular, which ends (see TemplateDefaults)
        if (isset(self::$expanding_aliases[$type_alias_id])
            && self::isCircularTypeAlias($this->codebase, $class_storage->name, $type_alias_name)
        ) {
            // `A = A|int`, with no type around A, is reported
            return [new TMixed(false, $return_type->from_docblock)];
        }

        if (self::isRecursiveAlias($this->codebase, $return_type)) {
            // an alias names the same types wherever it is read
            if (self::$expanding_aliases !== [] || array_key_last(self::$unfolding) !== $type_alias_id) {
                return array_values(
                    self::unfoldParts($this->codebase, [$return_type], $type_alias_id)->getAtomicTypes(),
                );
            }

            // reported where it is declared or imported
            if (self::isCircularTypeAlias($this->codebase, $class_storage->name, $type_alias_name, true)) {
                return [new TMixed(false, $return_type->from_docblock)];
            }
        }

        self::$expanding_aliases[$type_alias_id] = true;

        try {
            $types = [];

            foreach ($replacement_atomic_types as $replacement_atomic_type) {
                $types = [...$this->expandPart($replacement_atomic_type), ...$types];
            }

            return $types;
        } finally {
            unset(self::$expanding_aliases[$type_alias_id]);
        }
    }

    /**
     * The types of a class type alias, with the type arguments of `Name<arg>` in place of its templates, and the bounds
     * of those it isn't given
     *
     * @param list<Union> $type_params
     * @return list<Atomic>
     */
    private static function getTypesOfAlias(
        Codebase $codebase,
        ClassTypeAlias $type_alias,
        string $fq_classlike_name,
        string $alias_name,
        array $type_params,
    ): array {
        if ($type_alias->template_params === [] || $type_alias->replacement_atomic_types === []) {
            return $type_alias->replacement_atomic_types;
        }

        $defining_class = ClassTypeAlias::getTemplateDefiningClass($fq_classlike_name, $alias_name);
        $lower_bounds = [];
        $i = 0;

        // a bound may use the templates before it
        foreach ($type_alias->template_params as $template_param => $bound) {
            $lower_bounds[$template_param] = [
                $defining_class => $type_params[$i++]
                    ?? TemplateInferredTypeReplacer::replace($bound, new TemplateResult([], $lower_bounds), $codebase),
            ];
        }

        return array_values(TemplateInferredTypeReplacer::replace(
            new Union($type_alias->replacement_atomic_types),
            new TemplateResult([], $lower_bounds),
            $codebase,
        )->getAtomicTypes());
    }

    /**
     * Whether a branch of the conditional is its template itself, as `T` in `(T is list ? T : null)`
     *
     * @psalm-pure
     */
    private static function isTheConditionalTemplate(TConditional $conditional, Union $branch): bool
    {
        if (!$branch->isSingleAtomic()) {
            return false;
        }

        $atomic = $branch->getSingleAtomic();

        return $atomic instanceof TTemplateParam
            && $atomic->param_name === $conditional->param_name
            && $atomic->defining_class === $conditional->defining_class;
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private function expandPropertiesOf(TPropertiesOf $return_type): array
    {
        $return_type = $this->replaceSelfAndParent($return_type);
        $is_static = strtolower($return_type->classlike_type->value) === 'static';

        if ($is_static) {
            $static_class_type = $this->static_class_type;

            // the object a method of a mixin is called on is not of the class of the method
            if ($static_class_type instanceof TNamedObject
                && $this->self_class !== null
                && $this->codebase->classlikes->getStorageFor($this->self_class)?->is_trait === false
                && !self::isOrExtends($this->codebase, $static_class_type->value, $this->self_class)
            ) {
                $static_class_type = null;
            }

            $static_class = self::getStaticClass($this->self_class, $static_class_type);

            if ($static_class_type instanceof TGenericObject) {
                $return_type = new TPropertiesOf(
                    $static_class_type,
                    $return_type->visibility_filter,
                    $return_type->from_docblock,
                );
            } elseif ($static_class !== null) {
                $return_type = $return_type->replaceClassLike('static', $static_class);
            }
        }

        $class_type = $return_type->classlike_type;
        $class_storage = null;

        foreach ([$class_type, ...$class_type->extra_types] as $type) {
            if ($type instanceof TNamedObject && $this->codebase->classExists($type->value)) {
                $class_type = $type;
                $class_storage = $this->codebase->classlikes->getStorageFor($type->value);
                break;
            }
        }

        // a class that exists but is not scanned (or populated) yet
        if (!$class_storage?->populated) {
            return [$return_type];
        }

        $class_id = strtolower($class_storage->name);

        // a property that holds the properties of its own class
        if (isset(self::$expanding_properties[$class_id])) {
            return [new TArray([Type::getString(), Type::getMixed()])];
        }

        if ($class_type instanceof TGenericObject) {
            $class_type = $class_type->setTypeParams(array_map($this->expand(...), $class_type->type_params));
            $object_type = $class_type;
        } elseif ($is_static && ($class_storage->template_types ?? []) !== []) {
            // the call binds the templates of the parents, the type arguments of the object being unknown here
            $object_type = null;
        } else {
            $object_type = ClassAnalyzer::getThisObjectType($class_storage, $class_storage->name);

            if (!$object_type instanceof TGenericObject) {
                // the argument of a class without templates is not read
                $object_type = new TGenericObject($class_storage->name, [Type::getMixed()]);
            }
        }

        self::$expanding_properties[$class_id] = true;

        try {
            return [$this->getPropertiesOf(
                $class_storage,
                $return_type->visibility_filter,
                $class_type instanceof TGenericObject ? $class_type : $class_storage->name,
                $object_type,
            )];
        } finally {
            unset(self::$expanding_properties[$class_id]);
        }
    }

    /**
     * @param TPropertiesOf::VISIBILITY_*|null $visibility_filter
     * @param ?TGenericObject $object_type the class whose type arguments its parents get, null to keep their templates
     */
    private function getPropertiesOf(
        ClassLikeStorage $class_storage,
        ?int $visibility_filter,
        string|TGenericObject $static_class_type,
        ?TGenericObject $object_type,
    ): Atomic {
        // only a subclass of this class could add properties
        $all_sealed = $class_storage->final;
        $properties = [];
        foreach ([$class_storage->name, ...array_values($class_storage->parent_classes)] as $class) {
            if (!$this->codebase->classExists($class)) {
                // the properties of a missing parent are unknown
                $all_sealed = false;
                continue;
            }
            $storage = $this->codebase->classlike_storage_provider->get($class);

            // the properties a class declares come before those of the traits it uses
            $property_sources = ClassAnalyzer::getWithUsedTraits($this->codebase, $storage);

            $expander = new self(
                $this->codebase,
                $storage->name,
                $static_class_type,
                $storage->parent_class,
                $this->evaluate_class_constants,
                $this->evaluate_conditional_types,
                $class_storage->final,
                $this->expand_generic,
                $this->expand_templates,
            );

            foreach ($property_sources as $property_source) {
                // the properties of a missing trait are unknown too
                if (array_diff_key($property_source->used_traits, $property_sources) !== []) {
                    $all_sealed = false;
                }

                foreach ($property_source->properties as $key => $property) {
                    if (isset($properties[$key])
                        || $property->is_static
                        || ($visibility_filter !== null && $property->visibility !== $visibility_filter)
                    ) {
                        continue;
                    }

                    // an untyped property exists and holds anything
                    $type = $property->type ?? Type::getMixed();

                    if ($object_type !== null && ($property_source->template_types ?? []) !== []) {
                        $type = AtomicPropertyFetchAnalyzer::localizePropertyType(
                            $this->codebase,
                            $type,
                            $object_type,
                            $class_storage,
                            $property_source,
                            false,
                        );
                    }

                    $properties[$key] = $expander->expand($type);
                }
            }
        }

        if ($properties === []) {
            // an empty `properties` is no shape: a sealed class without properties has none, another may have some
            return $all_sealed
                ? Type::getEmptyArrayAtomic()
                : new TArray([Type::getString(), Type::getMixed()]);
        }

        return TKeyedArray::make(
            $properties,
            null,
            $all_sealed ? null : [Type::getString(), Type::getMixed()],
        );
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function expandGlobalConstant(Codebase $codebase, TGlobalConstant $constant): array
    {
        $const_atomic_types = [];

        foreach (ConstFetchAnalyzer::getTypesOfGlobalConstant($codebase, $constant) as $const_type) {
            foreach ($const_type->getAtomicTypes() as $const_atomic_type) {
                $const_atomic_types[] = $const_atomic_type;
            }
        }

        return $const_atomic_types !== [] ? $const_atomic_types : [$constant];
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private function expandKeyOfValueOf(TKeyOf|TValueOf $return_type): array
    {
        // Expand class constants to their atomics
        $type_atomics = [];
        foreach ($return_type->type->getAtomicTypes() as $type_param) {
            if (!$this->evaluate_class_constants || !$type_param instanceof TClassConstant) {
                $type_param_expanded = $this->expandPart($type_param);
                $type_atomics = [...$type_atomics, ...$type_param_expanded];
                continue;
            }

            $type_param = $this->replaceSelfAndParent($type_param);
            $constant_type = $this->getLateStaticType($type_param);

            if ($constant_type === null) {
                $type_param = $this->replaceStaticOfFinalConstant($type_param);
            }

            if ($constant_type === null
                && $this->throw_on_unresolvable_constant
                && !$this->codebase->classOrInterfaceOrEnumExists($type_param->fq_classlike_name)
            ) {
                throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
            }

            try {
                $constant_type ??= $this->codebase->classlikes->getClassConstantType(
                    $type_param->fq_classlike_name,
                    $type_param->const_name,
                    ReflectionProperty::IS_PRIVATE,
                    null,
                    [],
                    false,
                    $return_type instanceof TValueOf,
                );
            } catch (CircularReferenceException) {
                return [$return_type];
            }

            if (!$constant_type
                || (
                    $return_type instanceof TKeyOf
                    && !TKeyOf::isViableTemplateType($constant_type)
                )
                || (
                    $return_type instanceof TValueOf
                    && !TValueOf::isViableTemplateType($constant_type)
                )
            ) {
                if ($this->throw_on_unresolvable_constant) {
                    throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
                }

                return [$return_type];
            }

            $type_atomics = array_merge(
                $type_atomics,
                array_values($constant_type->getAtomicTypes()),
            );
        }
        $type = new Union(TypeCombiner::combineSharingKey($type_atomics, $this->codebase));

        // the properties of a template are known once it is
        if (TemplateKeyOrValueOf::holdsPropertiesOfATemplate($type)) {
            return [$return_type];
        }

        if ($return_type instanceof TKeyOf) {
            $new_return_types = self::isOfUnknownAlias($this->codebase, $return_type->type->getAtomicTypes(), $type)
                ? Type::getMixed()
                : TKeyOf::getArrayKeyType($type);
        } else {
            $new_return_types = TValueOf::getValueType($type, $this->codebase);
        }

        if ($new_return_types === null) {
            return [$return_type];
        }

        return array_values($new_return_types->getAtomicTypes());
    }
}

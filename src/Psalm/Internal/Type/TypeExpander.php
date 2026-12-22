<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Exception\UnresolvableConstantException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\AtomicPropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Codebase\Methods;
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
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;
use ReflectionProperty;
use WeakMap;

use function array_all;
use function array_any;
use function array_fill;
use function array_filter;
use function array_key_first;
use function array_key_last;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_search;
use function array_shift;
use function array_values;
use function assert;
use function count;
use function is_string;
use function min;
use function reset;
use function str_contains;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class TypeExpander
{
    /**
     * The unions whose types combining leaves as they are
     *
     * @var ?WeakMap<Union, true>
     */
    private static ?WeakMap $combined = null;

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
        self::$recursive_aliases = [];
        self::$unfolded = [];
        self::$unfolded_by_union = null;
        self::$unfolded_not_from_docblock = null;
        self::$computed_from_themselves = [];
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
        // what the comparison reading the union assumes isn't true of the types kept here
        $comparisons = UnionTypeComparator::setComparisons([[], [], 0]);
        self::$unfolding[$id] = $position;
        self::$read_again = PHP_INT_MAX;
        self::$expanding_aliases = [];
        $types = [];

        try {
            foreach ($parts as $part) {
                $types = [
                    ...$types,
                    ...($part instanceof TTypeAlias ? self::expandAliasOfItsClass($codebase, $part) : [$part]),
                ];
            }

            $unfolded = TypeCombiner::combineKeepingNeverBoundVariables($types, $codebase);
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

                $alias = self::getClassTypeAlias($codebase, $part, null);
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
                // the same alias whatever the case or the class_alias() its class is named with
                $class = $codebase->classlikes->getUnAliasedName($atomic->declaring_fq_classlike_name);
                $parts[] = new TTypeAlias(
                    $codebase->classlikes->getStorageFor($class)->name ?? $class,
                    $atomic->alias_name,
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
     * @psalm-suppress InaccessibleProperty We just created the type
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
        // the aliases are expanded when it is unfolded, the types next to them here, like `static`
        if ($return_type instanceof RecursiveUnion) {
            $recursive_parts = $return_type->getRecursiveParts();
            $expanded_parts = [];

            foreach ($recursive_parts as $part) {
                $expanded_parts = [...$expanded_parts, ...($part instanceof TTypeAlias ? [$part] : self::expandAtomic(
                    $codebase,
                    $part,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                ))];
            }

            return $expanded_parts === $recursive_parts ? $return_type : Union::makeRecursive($expanded_parts, [
                'from_docblock' => $return_type->from_docblock,
                'possibly_undefined' => $return_type->possibly_undefined,
                'parent_nodes' => $return_type->parent_nodes,
            ]);
        }

        $recursive_type = $evaluate_class_constants && self::$expanding_aliases !== []
            ? self::keepRecursive($codebase, $return_type)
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
                ? self::getClassTypeAlias($codebase, $return_type_part, $self_class)
                : null;
            $is_int_mask = $return_type_part instanceof TIntMask
                || $return_type_part instanceof TIntMaskOf
                || ($type_alias !== null && self::isIntMaskAlias($type_alias));
            $original_part = $return_type_part;

            $parts = self::expandAtomic(
                $codebase,
                $return_type_part,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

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

        // combining can still simplify the parts, e.g. drop a subclass of another class of the union
        if (!$changed && count($new_return_type_parts) > 1) {
            $combined = self::$combined ??= new WeakMap();

            if (!isset($combined[$return_type])) {
                $fleshed_out_type = TypeCombiner::combineKeepingNeverBoundVariables($new_return_type_parts, $codebase);
                $changed = $fleshed_out_type->getAtomicTypes() !== $return_type->getAtomicTypes();

                if (!$changed) {
                    $combined[$return_type] = true;
                }
            }
        }

        // keeps the type, its cached ids and the types that hold it, with what a rebuilt type would reset
        if (!$changed) {
            // the usual case, where the type already has the values set below, without the dynamic reads of
            // setProperties(): keep both lists in sync
            if (!$return_type->from_calculation
                && $return_type->initialized_class === null
                && !$return_type->failed_reconciliation
                && !$return_type->ignore_isset
                && !$return_type->from_template_default
                && !$return_type->reference_free
                && !$return_type->closure_state
                && $return_type->allow_mutations
                && $return_type->has_mutations
                && !$return_type->propagate_parent_nodes
                && !$return_type->different
            ) {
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

        $fleshed_out_type ??= TypeCombiner::combineKeepingNeverBoundVariables(
            $new_return_type_parts,
            $codebase,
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
        $fleshed_out_type->had_template = $return_type->had_template;
        $fleshed_out_type->parent_nodes = $return_type->parent_nodes;
        $fleshed_out_type->int_mask_bits = $int_mask_bits !== null && IntMask::fits($fleshed_out_type, $int_mask_bits)
            ? $int_mask_bits
            : null;

        return $fleshed_out_type;
    }

    /**
     * The type with key-of<T> and value-of<T> replaced by their bound, the keys or values of T's `as`, also in the
     * `as` of a template param, for the operations that read a template param through its `as`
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

            if (!$atomic instanceof TTemplateKeyOf && !$atomic instanceof TTemplateValueOf) {
                continue;
            }

            $bound = $atomic instanceof TTemplateKeyOf
                ? TKeyOf::getArrayKeyType($atomic->as)
                : TValueOf::getValueType($atomic->as, $codebase);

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
     */
    public static function expandStatic(
        Codebase $codebase,
        Union $type,
        string|TNamedObject $static_class_type,
        bool $final,
    ): Union {
        return (new ContainsStaticVisitor(with_class_constants: $final))->isIn($type)
            ? self::expandUnion($codebase, $type, null, $static_class_type, null, true, false, $final)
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
    private static function getClassTypeAlias(
        Codebase $codebase,
        TTypeAlias $atomic,
        ?string $self_class,
    ): ?ClassTypeAlias {
        $declaring_fq_classlike_name = $codebase->classlikes->getUnAliasedName(
            $atomic->declaring_fq_classlike_name === 'self' && $self_class !== null
                ? $self_class
                : $atomic->declaring_fq_classlike_name,
        );

        if (!$codebase->classlikes->doesClassLikeExist(strtolower($declaring_fq_classlike_name))) {
            return null;
        }

        // null for a class that exists but is not scanned yet
        $type_aliases = $codebase->classlikes->getStorageFor($declaring_fq_classlike_name)?->type_aliases;

        return $type_aliases[$atomic->alias_name] ?? null;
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
    public static function expandAtomic(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        $from_docblock = $return_type->from_docblock;

        $expanded = self::expandAtomicOfAnyOrigin(
            $codebase,
            $return_type,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        );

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
    private static function expandAtomicOfAnyOrigin(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        if ($return_type instanceof TEnumCase) {
            return [$return_type];
        }

        // its id follows bounds that keep growing, so the types holding it are rebuilt to drop their cached ids
        if ($return_type instanceof TTypeVariable) {
            return [new TTypeVariable($return_type->name, $return_type->bounds, $return_type->from_docblock)];
        }

        if ($evaluate_class_constants && $return_type instanceof TNamedObject) {
            $constant = ConstFetchAnalyzer::getDocblockConstant($codebase, $return_type);

            // $return_type stays the class where only a class can be, e.g. in `class-string<Foo>`
            if ($constant !== null) {
                return self::expandGlobalConstant($codebase, $constant);
            }
        }

        if ($return_type instanceof TNamedObject
            || $return_type instanceof TTemplateParam
        ) {
            if ($return_type->extra_types) {
                $new_intersection_types = [];

                $extra_types = [];
                foreach ($return_type->extra_types as $extra_type) {
                    self::expandAtomic(
                        $codebase,
                        $extra_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );

                    if ($extra_type instanceof TNamedObject && $extra_type->extra_types) {
                        $new_intersection_types = [...$new_intersection_types, ...$extra_type->extra_types];
                        $extra_type = $extra_type->setIntersectionTypes([]);
                    }
                    $extra_types[$extra_type->getKey()] = $extra_type;
                }

                /** @psalm-suppress ArgumentTypeCoercion */
                $return_type = $return_type->setIntersectionTypes(array_merge($extra_types, $new_intersection_types));
            }

            if ($return_type instanceof TNamedObject) {
                $is_receiver = false;

                $return_type = self::expandNamedObject(
                    $codebase,
                    $return_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $final,
                    $expand_generic,
                    $is_receiver,
                );

                // the receiver is expanded already, and expanding its type arguments with itself again never ends
                // when one of them is bound by `static`
                if ($is_receiver) {
                    return [$return_type];
                }
            }
        }

        if ($return_type instanceof TClassString
            && $return_type->as_type
        ) {
            $new_as_type = $return_type->as_type;

            self::expandAtomic(
                $codebase,
                $new_as_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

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

            self::expandAtomic(
                $codebase,
                $new_as_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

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
            $new_as_type = self::expandUnion(
                $codebase,
                $return_type->as,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            if ($expand_templates) {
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

            $return_type = $return_type->replaceAs($new_as_type);
        }

        if ($return_type instanceof TClassConstant) {
            if ($self_class) {
                $return_type = $return_type->replaceClassLike(
                    'self',
                    $self_class,
                );
            }
            if ($parent_class !== null) {
                $return_type = $return_type->replaceClassLike(
                    'parent',
                    $parent_class,
                );
            }
            $static_class = $static_class_type instanceof TNamedObject
                ? $static_class_type->value
                : $static_class_type;
            $declared_type = $evaluate_class_constants
                ? self::getLateStaticConstantType($codebase, $return_type, $self_class, $static_class_type, $final)
                : null;

            if ($declared_type !== null) {
                return array_values($declared_type->getAtomicTypes());
            }

            if (is_string($static_class) || $self_class) {
                $return_type = $return_type->replaceClassLike(
                    'static',
                    is_string($static_class) ? $static_class : $self_class,
                );
            }

            if ($evaluate_class_constants && $codebase->classOrInterfaceOrEnumExists($return_type->fq_classlike_name)) {
                if (strtolower($return_type->const_name) === 'class') {
                    return [new TLiteralClassString($return_type->fq_classlike_name)];
                }

                try {
                    $class_constant = $codebase->classlikes->getClassConstantType(
                        $return_type->fq_classlike_name,
                        $return_type->const_name,
                        ReflectionProperty::IS_PRIVATE,
                    );
                } catch (CircularReferenceException) {
                    $class_constant = null;
                }

                if ($class_constant) {
                    return array_values(self::expandClassConstantType(
                        $codebase,
                        $class_constant,
                        $return_type->fq_classlike_name,
                        $return_type->const_name,
                    )->getAtomicTypes());
                }
            }

            return [$return_type];
        }

        if ($return_type instanceof TGlobalConstant) {
            return $evaluate_class_constants
                ? self::expandGlobalConstant($codebase, $return_type)
                : [$return_type];
        }

        if ($return_type instanceof TPropertiesOf) {
            return self::expandPropertiesOf(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
            );
        }

        if ($return_type instanceof TTypeAlias) {
            $declaring_fq_classlike_name = $return_type->declaring_fq_classlike_name === 'self' && $self_class
                ? $self_class
                : $codebase->classlikes->getUnAliasedName($return_type->declaring_fq_classlike_name);

            if (!($evaluate_class_constants
                && $codebase->classlikes->doesClassLikeExist(strtolower($declaring_fq_classlike_name))
            )) {
                return [$return_type];
            }

            $class_storage = $codebase->classlikes->getStorageFor($declaring_fq_classlike_name);

            // a class that exists but is not scanned yet
            if ($class_storage === null) {
                return [$return_type];
            }

            $type_alias_name = $return_type->alias_name;

            if (!isset($class_storage->type_aliases[$type_alias_name])) {
                return [$return_type];
            }

            $resolved_type_alias = $class_storage->type_aliases[$type_alias_name];
            $replacement_atomic_types = $resolved_type_alias->replacement_atomic_types;

            if (!$replacement_atomic_types) {
                return [$return_type];
            }

            $type_alias_id = $class_storage->name . '::' . $type_alias_name;

            // a template default can come back to an alias that is not circular, which ends (see TemplateDefaults)
            if (isset(self::$expanding_aliases[$type_alias_id])
                && self::isCircularTypeAlias($codebase, $declaring_fq_classlike_name, $type_alias_name)
            ) {
                // `A = A|int`, with no type around A, is reported
                return [new TMixed(false, $return_type->from_docblock)];
            }

            // an alias names the same types wherever it is read
            if ((self::$expanding_aliases !== [] || array_key_last(self::$unfolding) !== $type_alias_id)
                && self::isRecursiveAlias($codebase, $return_type)
            ) {
                return array_values(
                    self::unfoldParts($codebase, [$return_type], $type_alias_id)->getAtomicTypes(),
                );
            }

            // reported where it is declared or imported
            if (self::isRecursiveAlias($codebase, $return_type)
                && self::isCircularTypeAlias($codebase, $declaring_fq_classlike_name, $type_alias_name, true)
            ) {
                return [new TMixed(false, $return_type->from_docblock)];
            }

            self::$expanding_aliases[$type_alias_id] = true;

            try {
                $recursively_fleshed_out_types = [];
                foreach ($replacement_atomic_types as $replacement_atomic_type) {
                    $more_recursively_fleshed_out_types = self::expandAtomic(
                        $codebase,
                        $replacement_atomic_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );

                    $recursively_fleshed_out_types = [
                        ...$more_recursively_fleshed_out_types,
                        ...$recursively_fleshed_out_types,
                    ];
                }

                return $recursively_fleshed_out_types;
            } finally {
                unset(self::$expanding_aliases[$type_alias_id]);
            }
        }

        if ($return_type instanceof TKeyOf
            || $return_type instanceof TValueOf
        ) {
            return self::expandKeyOfValueOf(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TIntMask) {
            if (!$evaluate_class_constants) {
                return [new TInt()];
            }

            $potential_ints = [];

            foreach ($return_type->values as $value_type) {
                $new_value_type = self::expandAtomic(
                    $codebase,
                    $value_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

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
            if (!$evaluate_class_constants) {
                return [new TInt()];
            }

            $value_type = $return_type->value;

            $new_value_types = self::expandAtomic(
                $codebase,
                $value_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );

            $potential_ints = self::getIntsOfWildcardMatches($new_value_types);

            if ($potential_ints === null || $potential_ints === []) {
                return [new TInt()];
            }

            return IntMask::getSets($potential_ints, $return_type->from_docblock);
        }

        if ($return_type instanceof TShapeWithConstantKeys) {
            return self::expandShapeWithConstantKeys(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TIntersection) {
            return self::expandIntersection(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TIndexedAccess) {
            return self::expandIndexedAccess(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        if ($return_type instanceof TTemplateIndexedAccess) {
            return [new TTemplateIndexedAccess(
                $return_type->array_param_name,
                self::expandUnion(
                    $codebase,
                    $return_type->offset,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    false,
                    $throw_on_unresolvable_constant,
                ),
                $return_type->defining_class,
                $return_type->from_docblock,
                $return_type->as,
            )];
        }

        if ($return_type instanceof TConditional) {
            return self::expandConditional(
                $codebase,
                $return_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }


        if ($return_type instanceof TArray
            || $return_type instanceof TGenericObject
            || $return_type instanceof TIterable
        ) {
            $type_params = $return_type->type_params;
            foreach ($type_params as &$type_param) {
                $type_param = self::expandUnion(
                    $codebase,
                    $type_param,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    // a bare `Bar` in `Foo<Bar>` holds any `Bar`, unlike `Bar<bound>` of a template that is not
                    // covariant
                    $expand_generic
                        && !($return_type instanceof TGenericObject
                            && self::hasBareInvariantClass($codebase, $type_param)),
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }
            unset($type_param);

            if ($return_type instanceof TArray) {
                $type_params[0] = ArrayAnalyzer::castArrayKeyType($type_params[0]);
            }

            // `Foo<A>` leaving out trailing templates with a default, `Foo[pure]` for a class with type templates,
            // `Foo<*>` knowing the template's bound
            if ($return_type instanceof TGenericObject
                && $codebase->classlike_storage_provider->has($return_type->value)
            ) {
                $class_storage = $codebase->classlike_storage_provider->get($return_type->value);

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
                            $codebase,
                            $return_type->from_docblock,
                        ),
                        $class_storage,
                    ),
                    $class_storage,
                    $codebase,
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
                $return_type = $return_type->setPurity(self::expandUnion(
                    $codebase,
                    $return_type->purity,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                ));
            }
        } elseif ($return_type instanceof TKeyedArray && $return_type->hasDisjointMembers()) {
            $members = $return_type->getDisjointMembers();
            $shapes = [];
            foreach ($members as $shape) {
                $shapes = [...$shapes, ...self::expandAtomic(
                    $codebase,
                    $shape,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                )];
            }
            if ($shapes !== $members) {
                return array_values(TypeCombiner::combine($shapes, $codebase)->getAtomicTypes());
            }
        } elseif ($return_type instanceof TKeyedArray) {
            $properties = $return_type->properties;
            $changed = false;
            foreach ($properties as $k => $property_type) {
                $property_type = self::expandUnion(
                    $codebase,
                    $property_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
                if ($property_type !== $properties[$k]) {
                    $changed = true;
                    $properties[$k] = $property_type;
                }
            }
            unset($property_type);
            $fallback_params = $return_type->fallback_params;
            if ($fallback_params) {
                foreach ($fallback_params as $k => $property_type) {
                    $property_type = self::expandUnion(
                        $codebase,
                        $property_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );
                    if ($k === 0) {
                        $property_type = ArrayAnalyzer::castArrayKeyType($property_type);
                    }
                    if ($property_type !== $fallback_params[$k]) {
                        $changed = true;
                        $fallback_params[$k] = $property_type;
                    }
                }
                unset($property_type);
            }
            if ($changed) {
                $expanded = TKeyedArray::make(
                    $properties,
                    $return_type->class_strings,
                    $fallback_params,
                    $return_type->is_list,
                    $return_type->from_docblock,
                );
                $return_type = $expanded instanceof TKeyedArray
                    ? $expanded->keepFlagsOf($return_type)
                    : $expanded;
            }
        }

        if ($return_type instanceof TObjectWithProperties) {
            $properties = $return_type->properties;
            foreach ($properties as &$property_type) {
                $property_type = self::expandUnion(
                    $codebase,
                    $property_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }
            unset($property_type);
            $return_type = $return_type->setProperties($properties);
        }

        if ($return_type instanceof TCallableObject && $return_type->callable !== null) {
            $callable = $return_type->callable;
            self::expandAtomic(
                $codebase,
                $callable,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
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
                        $param = $param->setType(self::expandUnion(
                            $codebase,
                            $param->type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        ));
                    }

                    if ($param->out_type) {
                        $param = $param->setOutType(self::expandUnion(
                            $codebase,
                            $param->out_type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        ));
                    }
                }
                unset($param);
            }
            $sub_return_type = $return_type->return_type;
            if ($sub_return_type) {
                $sub_return_type = self::expandUnion(
                    $codebase,
                    $sub_return_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
            }

            $return_type = $return_type->replace(
                $params,
                $sub_return_type,
            );

            // the purity may name a type alias (`Closure[Storage]`)
            if (!Capabilities::isPurityType($return_type->purity) || $return_type->purity->hasTypeAlias()) {
                $return_type = $return_type->setPurity(self::expandUnion(
                    $codebase,
                    $return_type->purity,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                ));
            }

            if ($return_type->templates !== null) {
                $templates = [];

                foreach ($return_type->templates as $template) {
                    $expanded = ['as' => $template->as, 'default' => $template->default];

                    foreach ($expanded as $key => $type) {
                        $expanded[$key] = $type === null ? null : self::expandUnion(
                            $codebase,
                            $type,
                            $self_class,
                            $static_class_type,
                            $parent_class,
                            $evaluate_class_constants,
                            $evaluate_conditional_types,
                            $final,
                            $expand_generic,
                            $expand_templates,
                            $throw_on_unresolvable_constant,
                        );
                    }

                    $templates[] = $template->replace($expanded['as'] ?? $template->as, $expanded['default']);
                }

                $return_type = $return_type->setTemplates($templates);
            }
        }

        return [$return_type];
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

    /**
     * `static` (or `$this`) resolved to the class it is called on, or to the receiver itself
     *
     * @psalm-capabilities read-props|write-refs
     */
    private static function getStaticOfTheCalledClass(
        Codebase $codebase,
        TNamedObject $return_type,
        string|TNamedObject|TTemplateParam $static_class_type,
        ?string $self_class,
        bool $is_static,
        ?bool $is_static_resolved,
        bool &$is_receiver,
    ): TNamedObject|TTemplateParam {
        if (is_string($static_class_type)) {
            return self::setStaticClass(
                $codebase,
                $return_type,
                $static_class_type,
                $self_class,
                $is_static,
                $is_static_resolved,
            );
        }

        $generic_receiver = $static_class_type instanceof TTemplateParam
            ? self::getGenericBound($static_class_type)
            : $static_class_type;

        // a template receiver is its bound with the other type arguments: `C` only stands for itself.
        // `static<U>` keeps its type arguments on a receiver written without any, if its class has templates
        if ($return_type instanceof TGenericObject
            && $generic_receiver instanceof TNamedObject
            && ($generic_receiver instanceof TGenericObject
                ? $generic_receiver === $static_class_type
                    || !self::haveSameTypeParams($return_type, $generic_receiver)
                : $codebase->classlike_storage_provider->has($generic_receiver->value)
                    && ($codebase->classlike_storage_provider->get($generic_receiver->value)
                        ->template_types ?? []) !== [])
        ) {
            return self::getStaticWithTypeArguments(
                $codebase,
                $return_type,
                $generic_receiver,
                $static_class_type,
                $self_class,
                $is_static,
                $is_static_resolved,
            );
        }

        $is_receiver = true;

        return $static_class_type instanceof TNamedObject
            ? $static_class_type->setIsStatic($is_static, $is_static_resolved)
            : $static_class_type;
    }

    /**
     * `static<...>` of a receiver with type arguments, or of a class with templates written without any
     *
     * @psalm-capabilities read-props
     */
    private static function getStaticWithTypeArguments(
        Codebase $codebase,
        TGenericObject $return_type,
        TNamedObject $generic_receiver,
        TNamedObject|TTemplateParam $static_class_type,
        ?string $self_class,
        bool $is_static,
        ?bool $is_static_resolved,
    ): TNamedObject {
        $receiver_storage = $codebase->classlike_storage_provider->has($generic_receiver->value)
            ? $codebase->classlike_storage_provider->get($generic_receiver->value)
            : null;

        // a template bound by a final class can only be that class
        if ($generic_receiver !== $static_class_type && $receiver_storage?->final) {
            $is_static = $return_type->is_static;
            $is_static_resolved = null;
        }

        $static = self::setStaticClass(
            $codebase,
            $return_type,
            $generic_receiver->value,
            $self_class,
            $is_static,
            $is_static_resolved,
        );

        if ($receiver_storage !== null && $static instanceof TGenericObject) {
            $type_params = PurityArguments::trim($static->type_params, $receiver_storage);

            if ($type_params !== [] && count($type_params) !== count($static->type_params)) {
                $static = $static->setTypeParams($type_params);
            }
        }

        return $static->setIntersectionTypes(array_merge(
            $static->extra_types,
            $generic_receiver->extra_types,
            $static_class_type->extra_types,
        ));
    }

    /**
     * `static` resolved to the called class. The type arguments of `static<...>` are those of the class declaring it
     * ($self_class): a subclass takes those its `@extends` passes straight to it, and is left without type arguments
     * when one of its templates isn't passed that way
     *
     * @psalm-capabilities read-props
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

        $self_storage = $codebase->classlike_storage_provider->get($self_class);
        $called_storage = $codebase->classlike_storage_provider->get($called_class);
        $all_extended_params = $called_storage->template_extended_params ?? [];
        $extended_params = $all_extended_params[$self_storage->name] ?? [];
        $self_template_names = array_keys($self_storage->template_types ?? []);
        $raw = new TNamedObject($static->value, $static->is_static, false, $static->extra_types);
        $type_params = [];

        foreach ($called_storage->template_types ?? [] as $template_name => $_) {
            $type_param = null;

            foreach ($extended_params as $self_template_name => $extended_type) {
                $offset = array_search($self_template_name, $self_template_names, true);

                if ($offset === false || !isset($static->type_params[$offset]) || !$extended_type->isSingleAtomic()) {
                    continue;
                }

                $extended_atomic = $extended_type->getSingleAtomic();

                // a grandparent's arguments are those of the class in between
                if ($extended_atomic instanceof TTemplateParam) {
                    $called_atomics = Methods::getExtendedTemplatedTypes($extended_atomic, $all_extended_params);
                    $extended_atomic = count($called_atomics) === 1 ? $called_atomics[0] : $extended_atomic;
                }

                if ($extended_atomic instanceof TTemplateParam
                    && $extended_atomic->param_name === $template_name
                    && $extended_atomic->defining_class === $called_storage->name
                ) {
                    $type_param = $static->type_params[$offset];
                    break;
                }
            }

            if ($type_param === null) {
                return $raw->setIsStatic($is_static, $is_static_resolved);
            }

            $type_params[] = $type_param;
        }

        return ($type_params === []
            ? $raw
            : new TGenericObject($static->value, $type_params, false, false, $static->extra_types)
        )->setIsStatic($is_static, $is_static_resolved);
    }

    /**
     * @param-out TNamedObject|TTemplateParam $return_type
     */
    private static function expandNamedObject(
        Codebase $codebase,
        TNamedObject &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $final = false,
        bool &$expand_generic = false,
        bool &$is_receiver = false,
    ): TNamedObject|TTemplateParam {
        // a static type is resolved to the called class below, with its own type arguments
        if ($expand_generic
            && $return_type::class === TNamedObject::class
            && !$return_type->extra_types
            && !($return_type->is_static && !$return_type->is_static_resolved)
            && $codebase->classOrInterfaceExists($return_type->value)
        ) {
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

                $return_type = (new TGenericObject(
                    $return_type->value,
                    $type_params,
                ))->setProjections(array_fill(
                    0,
                    PurityArguments::countTypeTemplates($container_class_storage),
                    TypeArgumentProjection::Omitted,
                ))->setIsStatic($return_type->is_static, $return_type->is_static_resolved);

                // we don't want to expand generic types recursively
                $expand_generic = false;
            }
        }

        $return_type_lc = strtolower($return_type->value);

        if ($static_class_type && ($return_type_lc === 'static' || $return_type_lc === '$this')) {
            $is_static = $return_type->is_static;
            $is_static_resolved = null;
            if (!$final) {
                $is_static = true;
                $is_static_resolved = true;
            }
            $return_type = self::getStaticOfTheCalledClass(
                $codebase,
                $return_type,
                $static_class_type,
                $self_class,
                $is_static,
                $is_static_resolved,
                $is_receiver,
            );
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $static_class_type instanceof TNamedObject
            && self::isOrExtends($codebase, $static_class_type->value, $return_type->value)
        ) {
            // The called class already includes the declaring class's constraints.
            $return_type = $static_class_type->setIntersectionTypes(
                array_merge($return_type->extra_types, $static_class_type->extra_types),
            )->setIsStatic(!$final, true);
            $is_receiver = true;
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && $static_class_type instanceof TTemplateParam
            && self::templateExtends($codebase, $static_class_type, $return_type->value)
        ) {
            // the template is the called class, which already includes the declaring class's constraints
            $return_type = $static_class_type->setIntersectionTypes(
                array_merge($return_type->extra_types, $static_class_type->extra_types),
            );
            $is_receiver = true;
        } elseif ($return_type->is_static && !$return_type->is_static_resolved
            && ($static_class_type instanceof TNamedObject
                || $static_class_type instanceof TTemplateParam)
        ) {
            $return_type_types = $return_type->getIntersectionTypes();

            foreach ([$static_class_type->setIntersectionTypes([]), ...$static_class_type->extra_types] as $added) {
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
                ->setIsStatic(!$final, true);
        } elseif ($return_type->is_static
            && !$return_type->is_static_resolved
            && $return_type::class === TNamedObject::class
            && is_string($static_class_type)
            && !$final
            && $codebase->classOrInterfaceExists($static_class_type)
            && (strtolower($static_class_type) === strtolower($return_type->value)
                || $codebase->classExtendsOrImplements($static_class_type, $return_type->value))
        ) {
            $return_type = $return_type->setValueIsStatic($static_class_type, true, true);
        } elseif ($return_type->is_static
            // a `static` resolved to another class, as the caller's, is not the called class's
            && (!$return_type->is_static_resolved
                || strtolower($return_type->value) === strtolower((string) $static_class_type))
            && is_string($static_class_type)
            && $final
            && (
                $return_type->value === $self_class
                || ($self_class !== null &&
                    ($codebase->classExtends($return_type->value, $self_class)
                        || $codebase->classExtends($self_class, $return_type->value)
                    )
                )
            )
        ) {
            $return_type = $return_type->setValueIsStatic(
                $static_class_type,
                false,
            );
        } elseif ($return_type->is_static
            && (!$return_type->is_static_resolved
                || strtolower($return_type->value) === strtolower((string) $static_class_type))
            && is_string($static_class_type)
            && $final
            && $self_class !== null
            && $codebase->classImplements($self_class, $return_type->value)
        ) {
            // the interface stays next to the class, it holds the type arguments of `I<int>&static`
            $return_type = $return_type
                ->setIsStatic(false)
                ->addIntersectionType(new TNamedObject($static_class_type));
        } elseif ($self_class && $return_type_lc === 'self') {
            $return_type = $return_type->setValue($self_class);
        } elseif ($parent_class && $return_type_lc === 'parent') {
            $return_type = $return_type->setValue($parent_class);
        } else {
            $written_value = $return_type->value;
            $new_value = $codebase->classlikes->getUnAliasedName($written_value);
            $return_type = $return_type->setValue($new_value);

            if ($new_value !== $written_value && $return_type->text === null) {
                /** @psalm-suppress InaccessibleProperty setValue() just cloned the type */
                $return_type->text = '\\' . $written_value;
            }
        }

        return $return_type;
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
    private static function expandShapeWithConstantKeys(
        Codebase $codebase,
        TShapeWithConstantKeys $shape,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        if (!$evaluate_class_constants) {
            return [$shape];
        }

        $properties = [];

        foreach ($shape->properties as $key => $value) {
            if (isset($shape->constant_keys[$key])) {
                $constant = $shape->constant_keys[$key];
                $key = self::getShapeConstantKey(self::expandAtomic(
                    $codebase,
                    $constant,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    true,
                    false,
                    $final,
                ));
            }

            // the checker reports a key that is not defined, not an int or string, or given twice
            if ($key === null || $key === false || isset($properties[$key])) {
                $properties = [];
                break;
            }

            $properties[$key] = $value;
        }

        if (!$properties) {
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

        return self::expandAtomic(
            $codebase,
            $expanded_shape,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        );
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
    private static function expandIntersection(
        Codebase $codebase,
        TIntersection $return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        $types = [];

        foreach ($return_type->types as $type) {
            $types[] = self::expandUnion(
                $codebase,
                $type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            );
        }

        try {
            $atomic_types = TypeParser::intersectTypes(
                array_map(static fn(Union $type): array => array_values($type->getAtomicTypes()), $types),
                $codebase,
                $return_type->from_docblock,
            );
        } catch (TypeParseTreeException) {
            // intersected once the class constants and type aliases its types refer to are evaluated, and an offset
            // access once its templates are bound
            if (!$evaluate_class_constants || array_any($types, TypeParser::hasIndexedAccess(...))) {
                return [new TIntersection($types, $return_type->from_docblock)];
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
    private static function expandIndexedAccess(
        Codebase $codebase,
        TIndexedAccess $return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants,
        bool $evaluate_conditional_types,
        bool $final,
        bool $expand_generic,
        bool $expand_templates,
        bool $throw_on_unresolvable_constant,
    ): array {
        // where the templates are not bound, as in the function declaring them, they stand for their bounds
        $at_bounds = $expand_templates || $evaluate_conditional_types;

        $expand = static fn(Union $type): Union => self::expandUnion(
            $codebase,
            $at_bounds ? self::getTemplateIndexedAccessesAsOffsetAccesses($type) : $type,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $at_bounds,
            $throw_on_unresolvable_constant,
        );

        $array_type = $expand($return_type->array_type);
        $offset = $expand($return_type->offset);

        if ($at_bounds) {
            $array_type = self::expandTemplateKeyOfAndValueOf($codebase, $array_type);
            $offset = self::expandTemplateKeyOfAndValueOf($codebase, $offset);
        }

        $type = self::getKnownIndexedAccessType($array_type, $offset, $codebase);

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
    private static function expandConditional(
        Codebase $codebase,
        TConditional &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        $new_as_type = self::expandUnion(
            $codebase,
            $return_type->as_type,
            $self_class,
            $static_class_type,
            $parent_class,
            $evaluate_class_constants,
            $evaluate_conditional_types,
            $final,
            $expand_generic,
            $expand_templates,
            $throw_on_unresolvable_constant,
        );

        if ($evaluate_class_constants
            && self::hasLateStaticConstant(
                $codebase,
                $return_type->conditional_type,
                $self_class,
                $static_class_type,
                $final,
            )
        ) {
            $return_type = $return_type->setIsConditionWidened();
        }

        if ($evaluate_conditional_types) {
            $assertion = null;

            if (!$return_type->is_condition_widened && $return_type->conditional_type->isSingleAtomic()) {
                foreach ($return_type->conditional_type->getAtomicTypes() as $condition_atomic_type) {
                    $candidate = self::expandAtomic(
                        $codebase,
                        $condition_atomic_type,
                        $self_class,
                        $static_class_type,
                        $parent_class,
                        $evaluate_class_constants,
                        $evaluate_conditional_types,
                        $final,
                        $expand_generic,
                        $expand_templates,
                        $throw_on_unresolvable_constant,
                    );

                    if (count($candidate) === 1) {
                        $assertion = new IsType($candidate[0]);
                    }
                }
            }

            $if_type = $return_type->if_type;

            // in the true branch the template is what the condition says
            if ($return_type->subject_type === null) {
                (new TemplateBoundNarrower(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $return_type->conditional_type,
                    $codebase,
                ))->traverse($if_type);
            }

            $if_conditional_return_types = [];

            foreach ($if_type->getAtomicTypes() as $if_atomic_type) {
                $candidate_types = self::expandAtomic(
                    $codebase,
                    $if_atomic_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $if_conditional_return_types = [...$if_conditional_return_types, ...$candidate_types];
            }

            $else_type = $return_type->else_type;

            if ($return_type->subject_type === null) {
                (new TemplateBoundNarrower(
                    $return_type->param_name,
                    $return_type->defining_class,
                    $return_type->conditional_type,
                    $codebase,
                    true,
                ))->traverse($else_type);
            }

            $else_conditional_return_types = [];

            foreach ($else_type->getAtomicTypes() as $else_atomic_type) {
                $candidate_types = self::expandAtomic(
                    $codebase,
                    $else_atomic_type,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );

                $else_conditional_return_types = [...$else_conditional_return_types, ...$candidate_types];
            }

            if ($assertion
                && $return_type->subject_type === null
                && self::isTheConditionalTemplate($return_type, $return_type->if_type)
            ) {
                $if_conditional_return_type = TypeCombiner::combine(
                    $if_conditional_return_types,
                    $codebase,
                );

                $if_conditional_return_type = SimpleAssertionReconciler::reconcile(
                    $assertion,
                    $codebase,
                    $if_conditional_return_type,
                );


                if ($if_conditional_return_type) {
                    $if_conditional_return_types = array_values($if_conditional_return_type->getAtomicTypes());
                }
            }

            if ($assertion
                && $return_type->subject_type === null
                && self::isTheConditionalTemplate($return_type, $return_type->else_type)
            ) {
                $else_conditional_return_type = TypeCombiner::combine(
                    $else_conditional_return_types,
                    $codebase,
                );

                $else_conditional_return_type = SimpleNegatedAssertionReconciler::reconcile(
                    $codebase,
                    $assertion,
                    $else_conditional_return_type,
                );

                if ($else_conditional_return_type) {
                    $else_conditional_return_types = array_values($else_conditional_return_type->getAtomicTypes());
                }
            }

            $all_conditional_return_types = [...$if_conditional_return_types, ...$else_conditional_return_types];

            $number_of_types = count($all_conditional_return_types);
            // we filter TNever that have no bearing on the return type
            if ($number_of_types > 1) {
                $all_conditional_return_types = array_filter(
                    $all_conditional_return_types,
                    static fn(Atomic $atomic_type): bool => !$atomic_type instanceof TNever,
                );
            }

            // if we still have more than one type, we remove TVoid and replace it by TNull
            $number_of_types = count($all_conditional_return_types);
            if ($number_of_types > 1) {
                $all_conditional_return_types = array_filter(
                    $all_conditional_return_types,
                    static fn(Atomic $atomic_type): bool => !$atomic_type instanceof TVoid,
                );

                if (count($all_conditional_return_types) !== $number_of_types) {
                    $all_conditional_return_types[] = new TNull(true);
                }
            }

            if ($all_conditional_return_types) {
                $combined = TypeCombiner::combine(
                    array_values($all_conditional_return_types),
                    $codebase,
                );

                $return_type = $return_type->setTypes($new_as_type);

                return array_values($combined->getAtomicTypes());
            }
        }

        $return_type = $return_type->setTypes(
            $new_as_type,
            self::expandUnion(
                $codebase,
                $return_type->conditional_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
            self::expandUnion(
                $codebase,
                $return_type->if_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
            self::expandUnion(
                $codebase,
                $return_type->else_type,
                $self_class,
                $static_class_type,
                $parent_class,
                $evaluate_class_constants,
                $evaluate_conditional_types,
                $final,
                $expand_generic,
                $expand_templates,
                $throw_on_unresolvable_constant,
            ),
        );
        return [$return_type];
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

        $is_exact_class = $static_class_type instanceof TNamedObject
            // `new static()` is of a definite class too, but not of a known one
            ? $static_class_type->definite_class && !$static_class_type->is_static
            : $final && is_string($static_class_type);

        $static_class = match (true) {
            $static_class_type instanceof TNamedObject => $static_class_type->value,
            is_string($static_class_type) => $static_class_type,
            default => $self_class,
        };

        return $is_exact_class || $static_class === null
            ? null
            : ClassConstAnalyzer::getDeclaredTypeOfOverridableConstant($codebase, $static_class, $constant->const_name);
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
     * @param array<lowercase-string, true> $expanding the classes whose properties are being listed around this one
     * @return non-empty-list<Atomic>
     */
    private static function expandPropertiesOf(
        Codebase $codebase,
        TPropertiesOf &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        array $expanding = [],
    ): array {
        if ($self_class) {
            $return_type = $return_type->replaceClassLike(
                'self',
                $self_class,
            );
            $return_type = $return_type->replaceClassLike(
                'static',
                is_string($static_class_type) ? $static_class_type : $self_class,
            );
        }

        $class_storage = null;
        if ($codebase->classExists($return_type->classlike_type->value)) {
            $class_storage = $codebase->classlikes->getStorageFor($return_type->classlike_type->value);
        } else {
            foreach ($return_type->classlike_type->extra_types as $type) {
                if ($type instanceof TNamedObject && $codebase->classExists($type->value)) {
                    $class_storage = $codebase->classlikes->getStorageFor($type->value);
                    break;
                }
            }
        }

        // a class that exists but is not scanned (or populated) yet
        if (!$class_storage?->populated || isset($expanding[strtolower($class_storage->name)])) {
            return [$return_type];
        }

        $expanding[strtolower($class_storage->name)] = true;

        // only a subclass of this class could add properties
        $all_sealed = $class_storage->final;
        $properties = [];
        foreach ([$class_storage->name, ...array_values($class_storage->parent_classes)] as $class) {
            if (!$codebase->classExists($class)) {
                // the properties of a missing parent are unknown
                $all_sealed = false;
                continue;
            }
            $storage = $codebase->classlike_storage_provider->get($class);

            // the properties a class declares come before those of the traits it uses
            $property_sources = [$storage];
            $traits_to_visit = array_keys($storage->used_traits);
            $visited_traits = [];
            while ($traits_to_visit) {
                $used_trait = array_shift($traits_to_visit);
                if (isset($visited_traits[$used_trait])) {
                    continue;
                }

                $visited_traits[$used_trait] = true;
                if (!$codebase->classlike_storage_provider->has($used_trait)) {
                    // the properties of a missing trait are unknown too
                    $all_sealed = false;
                    continue;
                }

                $trait_storage = $codebase->classlike_storage_provider->get($used_trait);
                $property_sources[] = $trait_storage;
                $traits_to_visit = [...$traits_to_visit, ...array_keys($trait_storage->used_traits)];
            }

            $source_properties = [];
            foreach ($property_sources as $property_source) {
                $source_properties += $property_source->properties;
            }

            foreach ($source_properties as $key => $property) {
                if (isset($properties[$key])) {
                    continue;
                }
                if ($return_type->visibility_filter !== null
                    && $property->visibility !== $return_type->visibility_filter
                ) {
                    continue;
                }
                if ($property->is_static) {
                    continue;
                }
                // an untyped property exists and holds anything
                $property_type = $property->type ?? Type::getMixed();
                $type = $return_type->classlike_type instanceof TGenericObject
                    ? AtomicPropertyFetchAnalyzer::localizePropertyType(
                        $codebase,
                        $property_type,
                        $return_type->classlike_type,
                        $storage,
                        $storage,
                        false,
                    )
                    : $property_type
                ;

                // a property that is itself a `properties-of<...>` holds the shape of that class
                $type_parts = [];
                $has_properties_of = false;
                foreach ($type->getAtomicTypes() as $type_part) {
                    if ($type_part instanceof TPropertiesOf) {
                        $has_properties_of = true;
                        $type_parts = [
                            ...$type_parts,
                            ...self::expandPropertiesOf(
                                $codebase,
                                $type_part,
                                $storage->name,
                                $storage->name,
                                $expanding,
                            ),
                        ];
                    } else {
                        $type_parts[] = $type_part;
                    }
                }

                if ($has_properties_of) {
                    $type = TypeCombiner::combine($type_parts, $codebase);
                }

                $properties[$key] = $type;
            }
        }

        if ($properties === []) {
            // an empty `properties` is no shape: a sealed class without properties has none, another may have some
            return [
                $all_sealed
                    ? Type::getEmptyArrayAtomic()
                    : new TArray([Type::getString(), Type::getMixed()]),
            ];
        }
        return [TKeyedArray::make(
            $properties,
            null,
            $all_sealed ? null : [Type::getString(), Type::getMixed()],
        )];
    }

    /**
     * @return non-empty-list<Atomic>
     */
    private static function expandGlobalConstant(Codebase $codebase, TGlobalConstant $constant): array
    {
        $const_types = ConstFetchAnalyzer::getGlobalConstTypesByWildcard($codebase, $constant->const_name);

        if ($const_types === [] && $constant->fallback_const_name !== null) {
            $const_types = ConstFetchAnalyzer::getGlobalConstTypesByWildcard(
                $codebase,
                $constant->fallback_const_name,
            );
        }

        $const_atomic_types = [];

        foreach ($const_types as $const_type) {
            foreach ($const_type->getAtomicTypes() as $const_atomic_type) {
                $const_atomic_types[] = $const_atomic_type;
            }
        }

        return $const_atomic_types !== [] ? $const_atomic_types : [$constant];
    }

    /**
     * @param TKeyOf|TValueOf $return_type
     * @return non-empty-list<Atomic>
     */
    private static function expandKeyOfValueOf(
        Codebase $codebase,
        Atomic &$return_type,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $evaluate_class_constants = true,
        bool $evaluate_conditional_types = false,
        bool $final = false,
        bool $expand_generic = false,
        bool $expand_templates = false,
        bool $throw_on_unresolvable_constant = false,
    ): array {
        // Expand class constants to their atomics
        $type_atomics = [];
        foreach ($return_type->type->getAtomicTypes() as $type_param) {
            if (!$evaluate_class_constants || !$type_param instanceof TClassConstant) {
                $type_param_expanded = self::expandAtomic(
                    $codebase,
                    $type_param,
                    $self_class,
                    $static_class_type,
                    $parent_class,
                    $evaluate_class_constants,
                    $evaluate_conditional_types,
                    $final,
                    $expand_generic,
                    $expand_templates,
                    $throw_on_unresolvable_constant,
                );
                $type_atomics = [...$type_atomics, ...$type_param_expanded];
                continue;
            }

            if ($self_class) {
                $type_param = $type_param->replaceClassLike('self', $self_class);
            }

            if ($parent_class !== null) {
                $type_param = $type_param->replaceClassLike('parent', $parent_class);
            }

            if ($throw_on_unresolvable_constant
                && !$codebase->classOrInterfaceOrEnumExists($type_param->fq_classlike_name)
            ) {
                throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
            }

            try {
                $constant_type = $codebase->classlikes->getClassConstantType(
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
                if ($throw_on_unresolvable_constant) {
                    throw new UnresolvableConstantException($type_param->fq_classlike_name, $type_param->const_name);
                }

                return [$return_type];
            }

            $type_atomics = array_merge(
                $type_atomics,
                array_values($constant_type->getAtomicTypes()),
            );
        }
        if ($return_type instanceof TKeyOf) {
            $new_return_types = TKeyOf::getArrayKeyType(new Union($type_atomics));
        } else {
            $new_return_types = TValueOf::getValueType(new Union($type_atomics), $codebase);
        }

        if ($new_return_types === null) {
            return [$return_type];
        }

        return array_values($new_return_types->getAtomicTypes());
    }
}

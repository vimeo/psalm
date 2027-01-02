<?php

declare(strict_types=1);

namespace Psalm;

use InvalidArgumentException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AtomicKind;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\IntMask;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TemplateKeyOrValueOf;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Plugin\EventHandler\Event\StringInterpreterEvent;
use Psalm\Storage\Capabilities;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallableObject;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyLowercaseString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNonspecificLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TSingleLetter;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\MutableUnion;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_key_exists;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_replace;
use function array_shift;
use function array_values;
use function count;
use function explode;
use function implode;
use function is_int;
use function ksort;
use function preg_quote;
use function preg_replace;
use function range;
use function str_contains;
use function strcasecmp;
use function stripos;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

/**
 * @api
 */
abstract class Type
{
    /**
     * The recursive types being intersected (false), or intersected during the outermost intersection
     *
     * @var array<string, Union|false|null>
     */
    private static array $intersecting = [];

    /**
     * Parses a string type representation
     *
     * @param  array<string, array<string, Union>> $template_type_map
     */
    public static function parseString(
        string $type_string,
        ?int $analysis_php_version_id = null,
        array $template_type_map = [],
    ): Union {
        return TypeParser::parseTokens(
            TypeTokenizer::tokenize(
                $type_string,
            ),
            $analysis_php_version_id,
            $template_type_map,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public static function getFQCLNFromString(
        string $class,
        Aliases $aliases,
    ): string {
        if ($class === '') {
            throw new InvalidArgumentException('$class cannot be empty');
        }

        if ($class[0] === '\\') {
            return substr($class, 1);
        }

        $imported_namespaces = $aliases->uses;

        // `namespace\Foo` is relative to the current namespace, and imports don't apply to it
        if (stripos($class, 'namespace\\') === 0 && strlen($class) > 10) {
            $class = substr($class, 10);
        } elseif (str_contains($class, '\\')) {
            $class_parts = explode('\\', $class);
            $first_namespace = array_shift($class_parts);

            $first_namespace_lc = strtolower($first_namespace);

            if (isset($imported_namespaces[$first_namespace_lc])) {
                return $imported_namespaces[$first_namespace_lc] . '\\' . implode('\\', $class_parts);
            }
        } else {
            $class_lc = strtolower($class);

            if (isset($imported_namespaces[$class_lc])) {
                return $imported_namespaces[$class_lc];
            }
        }

        $namespace = $aliases->namespace;

        return ($namespace ? $namespace . '\\' : '') . $class;
    }

    /**
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    public static function getStringFromFQCLN(
        string $value,
        ?string $namespace,
        array $aliased_classes,
        ?string $this_class,
        bool $allow_self = false,
        bool $is_static = false,
    ): string {
        if ($allow_self && $value === $this_class) {
            if ($is_static) {
                return 'static';
            }
            return 'self';
        }

        if (isset($aliased_classes[strtolower($value)])) {
            return $aliased_classes[strtolower($value)];
        }

        if ($namespace && stripos($value, $namespace . '\\') === 0) {
            $candidate = (string) preg_replace(
                '/^' . preg_quote($namespace . '\\') . '/i',
                '',
                $value,
            );

            $candidate_parts = explode('\\', $candidate);

            if (!isset($aliased_classes[strtolower($candidate_parts[0])])
                && !self::isAnAlias($candidate_parts[0], $aliased_classes)
            ) {
                return $candidate;
            }
        } elseif (!$namespace && !str_contains($value, '\\') && !self::isAnAlias($value, $aliased_classes)) {
            return $value;
        }

        if (strpos($value, '\\')) {
            $parts = explode('\\', $value);

            $suffix = array_pop($parts);

            while ($parts) {
                $left = implode('\\', $parts);

                if (isset($aliased_classes[strtolower($left)])) {
                    return $aliased_classes[strtolower($left)] . '\\' . $suffix;
                }

                $suffix = array_pop($parts) . '\\' . $suffix;
            }
        }

        return '\\' . $value;
    }

    /**
     * Whether an import gives $name to a class
     *
     * @param array<lowercase-string, string> $aliased_classes
     * @psalm-pure
     */
    private static function isAnAlias(string $name, array $aliased_classes): bool
    {
        return array_any($aliased_classes, static fn(string $alias): bool => strcasecmp($alias, $name) === 0);
    }

    /**
     * @psalm-pure
     */
    public static function getInt(bool $from_calculation = false, ?int $value = null): Union
    {
        if ($value !== null) {
            return new Union([new TLiteralInt($value)], [
                'from_calculation' => $from_calculation,
            ]);
        }
        return new Union([new TInt()], [
            'from_calculation' => $from_calculation,
        ]);
    }

    /**
     * @psalm-pure
     */
    public static function getIntRange(?int $min, ?int $max): Union
    {
        if ($min === null && $max === null) {
            return self::getInt();
        }

        return new Union([new TIntRange($min, $max)]);
    }

    /**
     * @psalm-pure
     */
    public static function getLowercaseString(): Union
    {
        $type = new TLowercaseString();

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNonEmptyLowercaseString(): Union
    {
        $type = new TNonEmptyLowercaseString();

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNonEmptyString(): Union
    {
        $type = new TNonEmptyString();

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNonFalsyString(): Union
    {
        $type = new TNonFalsyString();

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNumeric(): Union
    {
        $type = new TNumeric;

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNumericString(): Union
    {
        $type = new TNumericString;

        return new Union([$type]);
    }

    /**
     * @return TLiteralString|TLiteralInt
     * @psalm-pure
     */
    public static function getLiteral(int|string $value): Atomic
    {
        if (is_int($value)) {
            return new TLiteralInt($value);
        }

        return TLiteralString::make($value);
    }

    /**
     * @psalm-taint-specialize
     */
    public static function getString(?string $value = null): Union
    {
        return new Union([$value === null ? new TString() : self::getAtomicStringFromLiteral($value)]);
    }

    /**
     * @return TLiteralString|TNonEmptyString|TNonFalsyString
     * @psalm-taint-specialize
     */
    public static function getAtomicStringFromLiteral(string $value, bool $from_docblock = false): TString
    {
        $config = Config::getInstance();

        $type = $config->eventDispatcher->string_interpreters !== []
            ? $config->eventDispatcher->dispatchStringInterpreter(
                new StringInterpreterEvent($value, ProjectAnalyzer::getInstance()->getCodebase()),
            )
            : null;

        if (!$type) {
            if ($value === '' || strlen($value) < $config->max_string_length) {
                $type = new TLiteralString($value, $from_docblock);
            } elseif ($value === '0') {
                $type = new TNonEmptyString($from_docblock);
            } else {
                Perf\Collector::cap('literal_string.length');
                $type = new TNonFalsyString($from_docblock);
            }
        }

        return $type;
    }

    /**
     * @psalm-pure
     */
    public static function getSingleLetter(): Union
    {
        $type = new TSingleLetter;

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getClassString(string $extends = 'object'): Union
    {
        return new Union([
            new TClassString(
                $extends,
                $extends === 'object'
                    ? null
                    : new TNamedObject($extends),
            ),
        ]);
    }

    /**
     * @psalm-pure
     */
    public static function getLiteralClassString(string $class_type, bool $definite_class = false): Union
    {
        $type = new TLiteralClassString($class_type, $definite_class);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNull(bool $from_docblock = false): Union
    {
        $type = new TNull($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getMixed(bool $from_loop_isset = false, bool $from_docblock = false): Union
    {
        $type = new TMixed($from_loop_isset, $from_docblock);

        return new Union([$type]);
    }

    /**
     * The empty capability set, as a purity (`iterable[pure]`).
     *
     * @psalm-pure
     */
    public static function getPure(bool $from_docblock = false): Union
    {
        return new Union([new TCapabilities(Capabilities::NONE, $from_docblock)]);
    }

    /**
     * The set of all capabilities, as a purity (`iterable[impure]`).
     *
     * @psalm-pure
     */
    public static function getImpure(bool $from_docblock = false): Union
    {
        return new Union([new TCapabilities(Capabilities::ALL, $from_docblock)]);
    }

    /**
     * @psalm-pure
     */
    public static function getScalar(bool $from_docblock = false): Union
    {
        $type = new TScalar($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getNever(bool $from_docblock = false): Union
    {
        $type = new TNever($from_docblock);
        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getBool(bool $from_docblock = false): Union
    {
        $type = new TBool($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getFloat(?float $value = null, bool $from_docblock = false): Union
    {
        if ($value !== null) {
            $type = new TLiteralFloat($value, $from_docblock);
        } else {
            $type = new TFloat($from_docblock);
        }

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getObject(): Union
    {
        $type = new TObject;

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getClosure(): Union
    {
        $type = new TClosure();

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getArrayKey(bool $from_docblock = false): Union
    {
        $type = new TArrayKey($from_docblock);

        return new Union([$type]);
    }

    private static ?Union $array = null;
    /**
     * @psalm-pure
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function getArray(): Union
    {
        return self::$array ??= new Union([self::getArrayAtomic()]);
    }

    private static ?TArray $arrayAtomic = null;
    /**
     * @psalm-pure
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function getArrayAtomic(): TArray
    {
        return self::$arrayAtomic ??= new TArray(
            [
                self::getArrayKey(),
                self::getMixed(),
            ],
        );
    }

    private static ?Union $emptyArray = null;
    /**
     * @psalm-pure
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function getEmptyArray(): Union
    {
        return self::$emptyArray ??= new Union([self::getEmptyArrayAtomic()]);
    }

    private static ?TArray $emptyArrayAtomic = null;
    /**
     * @psalm-pure
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function getEmptyArrayAtomic(): TArray
    {
        return self::$emptyArrayAtomic ??= new TArray(
            [
                new Union([new TNever()]),
                new Union([new TNever()]),
            ],
        );
    }

    /**
     * @psalm-pure
     */
    public static function getList(?Union $of = null, bool $from_docblock = false): Union
    {
        return new Union([self::getListAtomic($of ?? self::getMixed(false, $from_docblock), $from_docblock)]);
    }

    /**
     * @psalm-pure
     */
    public static function getNonEmptyList(?Union $of = null, bool $from_docblock = false): Union
    {
        return new Union([self::getNonEmptyListAtomic($of ?? self::getMixed(false, $from_docblock), $from_docblock)]);
    }

    /**
     * @psalm-pure
     */
    public static function getListAtomic(Union $of, bool $from_docblock = false): TKeyedArray|TArray
    {
        return TKeyedArray::make(
            [$of->setPossiblyUndefined(true)],
            null,
            [self::getListKey(), $of],
            true,
            $from_docblock,
        );
    }

    /**
     * @psalm-pure
     */
    public static function getNonEmptyListAtomic(Union $of, bool $from_docblock = false): TKeyedArray|TArray
    {
        return TKeyedArray::make(
            [$of->setPossiblyUndefined(false)],
            null,
            [self::getListKey(), $of],
            true,
            $from_docblock,
        );
    }

    private static ?Union $listKey = null;
    private static ?Union $listKeyFromDocblock = null;

    /**
     * @psalm-pure
     * @psalm-suppress ImpureStaticProperty Used for caching
     */
    public static function getListKey(bool $from_docblock = false): Union
    {
        if ($from_docblock) {
            return self::$listKeyFromDocblock ??= new Union([new TIntRange(0, null, true)]);
        }
        return self::$listKey ??= self::getIntRange(0, null);
    }

    /**
     * @psalm-pure
     */
    public static function getVoid(bool $from_docblock = false): Union
    {
        $type = new TVoid($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getFalse(bool $from_docblock = false): Union
    {
        $type = new TFalse($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getTrue(bool $from_docblock = false): Union
    {
        $type = new TTrue($from_docblock);

        return new Union([$type]);
    }

    /**
     * @psalm-pure
     */
    public static function getResource(bool $from_docblock = false): Union
    {
        return new Union([new TResource($from_docblock)]);
    }

    /**
     * @psalm-external-mutation-free
     * @param non-empty-list<Union> $union_types
     */
    public static function combineUnionTypeArray(array $union_types, ?Codebase $codebase): Union
    {
        $first_type = array_pop($union_types);

        foreach ($union_types as $type) {
            $first_type = self::combineUnionTypes($first_type, $type, $codebase);
        }

        return $first_type;
    }

    /**
     * Combines two union types into one
     *
     * @param  int    $literal_limit any greater number of literal types than this
     *                               will be merged to a scalar
     * @psalm-external-mutation-free
     */
    public static function combineUnionTypes(
        ?Union $type_1,
        ?Union $type_2,
        ?Codebase $codebase = null,
        bool $overwrite_empty_array = false,
        bool $allow_mixed_union = true,
        int $literal_limit = TypeCombiner::LITERAL_LIMIT,
        ?bool $possibly_undefined = null,
    ): Union {
        return self::combineUnions(
            $type_1,
            $type_2,
            $codebase,
            $overwrite_empty_array,
            $allow_mixed_union,
            $literal_limit,
            $possibly_undefined,
            true,
        );
    }

    /**
     * Combines an array with the array a write into it makes, which holds the written value
     *
     * @internal
     * @param  bool   $overwrite_array_values whether the written value overwrites the values of the other keys too
     * @psalm-external-mutation-free
     */
    public static function combineArrayWithWrite(
        Union $array_type,
        Union $written_array_type,
        ?Codebase $codebase,
        bool $overwrite_array_values,
    ): Union {
        return self::combineUnions(
            $array_type,
            $written_array_type,
            $codebase,
            true,
            true,
            TypeCombiner::LITERAL_LIMIT,
            null,
            $overwrite_array_values,
        );
    }

    /**
     * @psalm-external-mutation-free
     * @psalm-suppress ImpurePropertyAssignment We're not mutating external instances
     * @psalm-suppress InaccessibleProperty We're not mutating external instances
     */
    private static function combineUnions(
        ?Union $type_1,
        ?Union $type_2,
        ?Codebase $codebase,
        bool $overwrite_empty_array,
        bool $allow_mixed_union,
        int $literal_limit,
        ?bool $possibly_undefined,
        bool $overwrite_array_values,
    ): Union {
        Perf\Collector::work('type.union_combinations');

        if ($type_1 === null || $type_2 === null || $type_1 === $type_2) {
            $type = $type_1 ?? $type_2;

            if ($type === null) {
                throw new UnexpectedValueException('At least one type must be provided to combine');
            }

            return $possibly_undefined === null ? $type : $type->setPossiblyUndefined($possibly_undefined);
        }

        $both_mixed = $type_1->isVanillaMixed() && $type_2->isVanillaMixed();

        if ($both_mixed) {
            $combined_type = $type_1->isMixedNumber() && $type_2->isMixedNumber()
                ? new Union([TMixed::number()])
                : self::getMixed();
        } elseif ($type_1->failed_reconciliation !== $type_2->failed_reconciliation) {
            [$type, $failed_type] = $type_1->failed_reconciliation ? [$type_2, $type_1] : [$type_1, $type_2];

            if ($failed_type->isFromTypeVariable()) {
                $type = $type->setFromTypeVariable(true);
            }

            return $type->setProperties([
                'parent_nodes' => [...$type->parent_nodes, ...$failed_type->parent_nodes],
                'possibly_undefined' => $possibly_undefined ?? $type->possibly_undefined,
            ]);
        } elseif (($type_1 instanceof RecursiveUnion || $type_2 instanceof RecursiveUnion)
            && !($overwrite_empty_array && $overwrite_array_values)
            && ($recursive_union = TypeCombiner::combineRecursive($type_1, $type_2, $codebase)) !== null
        ) {
            $combined_type = $recursive_union;
        } elseif (self::holdsLiteral($type_1, $type_2, $literal_limit)
            || (!$overwrite_empty_array
                && self::haveSameTypes($type_1, $type_2, $allow_mixed_union, $literal_limit))
        ) {
            // combining keeps the last of equal literals, in the place of the first
            $combined_type = new Union(array_replace($type_1->getAtomicTypes(), $type_2->getAtomicTypes()));
        } else {
            $combined_type = TypeCombiner::combine(
                array_merge(
                    array_values($type_1->getAtomicTypes()),
                    array_values($type_2->getAtomicTypes()),
                ),
                $codebase,
                $overwrite_empty_array,
                $allow_mixed_union,
                $literal_limit,
                $overwrite_array_values,
            );
        }

        if (!$type_1->initialized || !$type_2->initialized) {
            $combined_type->initialized = false;
        }

        // mixed says nothing that could contradict its docblock
        if (!$both_mixed && ($type_1->from_docblock || $type_2->from_docblock)) {
            $combined_type->from_docblock = true;
        }

        // that a docblock leaves no value to one type says nothing of the values of the other one
        if (($type_1->kind_from_docblock && (!$type_1->isNever() || $type_2->isNever()))
            || ($type_2->kind_from_docblock && (!$type_2->isNever() || $type_1->isNever()))
        ) {
            $combined_type->kind_from_docblock = true;
        }

        if ($type_1->from_calculation || $type_2->from_calculation) {
            $combined_type->from_calculation = true;
        }

        if ($type_1->from_array_key || $type_2->from_array_key) {
            $combined_type->from_array_key = true;
        }

        // a null or false that only one of the types ignores is still reported
        if ($type_1->ignore_nullable_issues
            ? $type_2->ignore_nullable_issues || !$type_2->isNullable()
            : $type_2->ignore_nullable_issues && !$type_1->isNullable()
        ) {
            $combined_type->ignore_nullable_issues = true;
        }

        if ($type_1->ignore_falsable_issues
            ? $type_2->ignore_falsable_issues || !$type_2->isFalsable()
            : $type_2->ignore_falsable_issues && !$type_1->isFalsable()
        ) {
            $combined_type->ignore_falsable_issues = true;
        }

        if ($type_1->explicit_never || $type_2->explicit_never) {
            $combined_type->explicit_never = true;
        }

        if ($type_1->from_global_state || $type_2->from_global_state) {
            $combined_type->from_global_state = true;
        }

        if ($type_1->possibly_filled_by_include || $type_2->possibly_filled_by_include) {
            $combined_type->possibly_filled_by_include = true;
        }

        if ($type_1->possibly_missing_offset || $type_2->possibly_missing_offset) {
            $combined_type->possibly_missing_offset = true;
        }

        if ($type_1->offset_asserted_set && $type_2->offset_asserted_set) {
            $combined_type->offset_asserted_set = true;
        }

        if ($type_1->had_template && $type_2->had_template) {
            $combined_type->had_template = true;
        }

        // a value holding no object, like the `null` of `$c ? new A() : null`, leaves the other one fresh
        if ($type_1->reference_free
            ? $type_2->reference_free || $type_2->holdsNoObject()
            : $type_2->reference_free && $type_1->holdsNoObject()
        ) {
            $combined_type->reference_free = true;
        }

        if ($type_1->closure_state && $type_2->closure_state) {
            $combined_type->closure_state = true;
        }

        // `$this` of a mutation-free method stays immutable in every branch
        if (!$type_1->allow_mutations || !$type_2->allow_mutations) {
            $combined_type->allow_mutations = false;
        }

        $combined_type->int_mask_bits = IntMask::combineBits($type_1, $type_2);

        if ($type_1->failed_reconciliation && $type_2->failed_reconciliation) {
            $combined_type->failed_reconciliation = true;
        }

        if ($possibly_undefined !== null) {
            $combined_type->possibly_undefined = $possibly_undefined;
        } elseif ($type_1->possibly_undefined || $type_2->possibly_undefined) {
            $combined_type->possibly_undefined = true;
        }

        if ($type_1->possibly_undefined_from_try || $type_2->possibly_undefined_from_try) {
            $combined_type->possibly_undefined_from_try = true;
        }

        if ($type_1->parent_nodes || $type_2->parent_nodes) {
            $combined_type->parent_nodes = DataFlowNode::combineParentNodes(
                $type_1->parent_nodes,
                $type_2->parent_nodes,
            );
        }

        if ($type_1->by_ref || $type_2->by_ref) {
            $combined_type->by_ref = true;
        }

        return $combined_type;
    }

    /**
     * Whether $type_2 is a literal string or int that $type_1, a union of such literals, already holds, so that
     * combining them gives the types of $type_1: combining many literals one at a time would otherwise recombine
     * every literal held
     *
     * @psalm-mutation-free
     */
    private static function holdsLiteral(Union $type_1, Union $type_2, int $literal_limit): bool
    {
        if (count($type_2->getAtomicTypes()) !== 1) {
            return false;
        }

        $literal = $type_2->getSingleAtomic();
        if (($literal::class !== TLiteralString::class && $literal::class !== TLiteralInt::class)
            || $literal->from_type_variable
        ) {
            return false;
        }

        $types = $type_1->getAtomicTypes();
        $held = $types[$literal->getKey()] ?? null;

        if ($held === null
            || $held::class !== $literal::class
            || $held->from_docblock !== $literal->from_docblock
            || count($types) >= $literal_limit
        ) {
            return false;
        }

        // other types may absorb a literal combined after them, and combining puts the strings before the ints
        $has_int = false;
        foreach ($types as $type) {
            if ($type->from_type_variable) {
                return false;
            }

            if ($type::class === TLiteralInt::class) {
                $has_int = true;
            } elseif ($type::class !== TLiteralString::class || $has_int) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether combining the two types gives the types of either. A combined type is a new union, so each array that
     * holds it is a new one too: an array a loop writes to would otherwise be combined again with all it holds at each
     * pass.
     *
     * @psalm-pure
     */
    private static function haveSameTypes(
        Union $type_1,
        Union $type_2,
        bool $allow_mixed_union,
        int $literal_limit,
    ): bool {
        // other unions cost little to combine, which merges those made without the combiner (`''|string`)
        return (array_key_first($type_1->getAtomicTypes()) === 'array' || $type_1->isSingleAtomic())
            && $type_1->hasSameTypesAs($type_2)
            // the combiner widens the literals that reach the limit
            && count($type_1->getAtomicTypes()) < $literal_limit
            && ($allow_mixed_union || !$type_1->hasMixed())
            && !$type_1->isFromTypeVariable();
    }

    /**
     * Combines two union types into one via an intersection
     */
    public static function intersectUnionTypes(
        ?Union $type_1,
        ?Union $type_2,
        Codebase $codebase,
        bool $allow_interface_equality = false,
        bool $allow_float_int_equality = true,
    ): ?Union {
        if ($type_2 === null && $type_1 === null) {
            throw new UnexpectedValueException('At least one type must be provided to combine');
        }

        if ($type_1 === null) {
            return $type_2;
        }

        if ($type_2 === null) {
            return $type_1;
        }

        $pair = null;
        $is_outermost = false;
        $intersection = null;

        if ($type_1 instanceof RecursiveUnion || $type_2 instanceof RecursiveUnion) {
            $pair = $type_1->getId() . '&' . $type_2->getId();

            // the same types around these ones: type_1 holds at least the values of both
            if (array_key_exists($pair, self::$intersecting)) {
                $known = self::$intersecting[$pair];

                return $known === false ? $type_1 : $known;
            }

            $is_outermost = self::$intersecting === [];
            self::$intersecting[$pair] = false;
        }

        try {
            $intersection = self::intersectUnions(
                $type_1,
                $type_2,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );
        } finally {
            if ($is_outermost) {
                self::$intersecting = [];
            } elseif ($pair !== null) {
                self::$intersecting[$pair] = $intersection;
            }
        }

        return $type_1->isFromTypeVariable() || $type_2->isFromTypeVariable()
            ? $intersection?->setFromTypeVariable(true)
            : $intersection;
    }

    private static function intersectUnions(
        Union $type_1,
        Union $type_2,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?Union {
        if ($type_1 === $type_2) {
            return $type_1;
        }

        $type_1_mixed = $type_1->isMixed();
        $type_2_mixed = $type_2->isMixed();

        $possibly_undefined = $type_1->possibly_undefined && $type_2->possibly_undefined;

        if ($type_1_mixed && $type_2_mixed) {
            $mixed_1 = $type_1->getSingleAtomic();
            $mixed_2 = $type_2->getSingleAtomic();

            if ($mixed_1::class === TMixed::class) {
                $narrowest_mixed = $mixed_2::class === TMixed::class ? new TMixed() : $mixed_2;
            } elseif ($mixed_2::class === TMixed::class || $mixed_1::class === $mixed_2::class) {
                $narrowest_mixed = $mixed_1;
            } else {
                // non-empty-mixed and empty-mixed
                return null;
            }

            return new Union([$narrowest_mixed], ['possibly_undefined' => $possibly_undefined]);
        }

        if ($type_1->failed_reconciliation !== $type_2->failed_reconciliation) {
            return $type_1->failed_reconciliation ? $type_2 : $type_1;
        }

        if ($type_1_mixed || $type_2_mixed) {
            return ($type_1_mixed ? $type_2 : $type_1)->setPossiblyUndefined($possibly_undefined);
        }

        if (($template_of_intersection = self::intersectTemplateKeyOrValueOf(
            $type_1,
            $type_2,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        )) !== null) {
            $combined_type = new MutableUnion([$template_of_intersection]);
        } else {
            $combined_type = null;
            $intersection_performed = false;

            // a literal only intersects the same literal and the types that aren't literals
            $type_2_atomics = array_values($type_2->getAtomicTypes());
            $type_2_non_literals = [];
            $type_2_literal_offsets = [];

            foreach ($type_2_atomics as $offset => $type_2_atomic) {
                if (self::isExactLiteral($type_2_atomic)) {
                    $type_2_literal_offsets[$type_2_atomic->getKey()] = $offset;
                } else {
                    $type_2_non_literals[$offset] = $type_2_atomic;
                }
            }

            foreach ($type_1->getAtomicTypes() as $type_1_atomic) {
                if (!self::isExactLiteral($type_1_atomic)) {
                    $type_2_candidates = $type_2_atomics;
                } else {
                    $type_2_candidates = $type_2_non_literals;
                    $same_literal_offset = $type_2_literal_offsets[$type_1_atomic->getKey()] ?? null;

                    if ($same_literal_offset !== null) {
                        $type_2_candidates[$same_literal_offset] = $type_2_atomics[$same_literal_offset];
                        ksort($type_2_candidates);
                    }
                }

                foreach ($type_2_candidates as $type_2_atomic) {
                    foreach (self::intersectAtomicTypesOrParts(
                        $type_1_atomic,
                        $type_2_atomic,
                        $codebase,
                        $intersection_performed,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    ) as $intersection_atomic) {
                        if (null === $combined_type) {
                            $combined_type = new MutableUnion([$intersection_atomic]);
                        } else {
                            $combined_type->addType($intersection_atomic);
                        }
                    }
                }
            }

            //if a type is contained by the other, the intersection is the narrowest type
            if (!$intersection_performed) {
                $comparison_result_1_in_2 = new TypeComparisonResult();
                $comparison_result_2_in_1 = new TypeComparisonResult();

                if (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type_1,
                    $type_2,
                    false,
                    false,
                    $comparison_result_1_in_2,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ) && !$comparison_result_1_in_2->to_string_cast) {
                    $combined_type = $type_1->getBuilder();
                } elseif (UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type_2,
                    $type_1,
                    false,
                    false,
                    $comparison_result_2_in_1,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ) && !$comparison_result_2_in_1->to_string_cast) {
                    $combined_type = $type_2->getBuilder();
                }
            }
        }

        if ($combined_type === null) {
            return null;
        }

        if (!$type_1->initialized && !$type_2->initialized) {
            $combined_type->initialized = false;
        }

        if ($type_1->possibly_undefined_from_try && $type_2->possibly_undefined_from_try) {
            $combined_type->possibly_undefined_from_try = true;
        }

        if ($type_1->from_docblock && $type_2->from_docblock) {
            $combined_type->from_docblock = true;
        }

        if ($type_1->from_calculation && $type_2->from_calculation) {
            $combined_type->from_calculation = true;
        }

        if ($type_1->from_array_key && $type_2->from_array_key) {
            $combined_type->from_array_key = true;
        }

        if ($type_1->ignore_nullable_issues && $type_2->ignore_nullable_issues) {
            $combined_type->ignore_nullable_issues = true;
        }

        if ($type_1->ignore_falsable_issues && $type_2->ignore_falsable_issues) {
            $combined_type->ignore_falsable_issues = true;
        }

        if ($type_1->failed_reconciliation && $type_2->failed_reconciliation) {
            $combined_type->failed_reconciliation = true;
        }

        $combined_type->possibly_undefined = $possibly_undefined;

        return $combined_type->freeze();
    }

    /**
     * A literal int, float or string, which has no value in common with another literal
     *
     * @psalm-assert-if-true TLiteralInt|TLiteralFloat|TLiteralString $type
     * @psalm-pure
     */
    private static function isExactLiteral(Atomic $type): bool
    {
        return $type::class === TLiteralInt::class
            || $type::class === TLiteralFloat::class
            || $type::class === TLiteralString::class;
    }

    /**
     * e.g. iterable<string, int> and iterable[pure]<mixed, mixed> are iterable[pure]<string, int>
     */
    private static function intersectIterables(
        TIterable $type_1_atomic,
        TIterable $type_2_atomic,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?TIterable {
        if (UnionTypeComparator::isContainedBy($codebase, $type_1_atomic->purity, $type_2_atomic->purity)) {
            $purity = $type_1_atomic->purity;
        } elseif (UnionTypeComparator::isContainedBy($codebase, $type_2_atomic->purity, $type_1_atomic->purity)) {
            $purity = $type_2_atomic->purity;
        } else {
            return null;
        }

        $type_params = self::intersectKeyAndValue(
            $type_1_atomic,
            $type_2_atomic,
            false,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if ($type_params === null) {
            return null;
        }

        return $type_1_atomic
            ->setTypeParams($type_params)
            ->setPurity($purity)
            ->setIntersectionTypes(array_merge($type_1_atomic->extra_types, $type_2_atomic->extra_types));
    }

    /**
     * e.g. array and iterable<int, Foo> are array<int, Foo>
     */
    private static function intersectArrayWithIterable(
        Codebase $codebase,
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?TArray {
        if ($type_1_atomic instanceof TArray && $type_2_atomic instanceof TIterable) {
            $array_atomic = $type_1_atomic;
            $iterable_atomic = $type_2_atomic;
        } elseif ($type_1_atomic instanceof TIterable && $type_2_atomic instanceof TArray) {
            $array_atomic = $type_2_atomic;
            $iterable_atomic = $type_1_atomic;
        } else {
            return null;
        }

        $type_params = self::intersectKeyAndValue(
            $array_atomic,
            $iterable_atomic,
            false,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        return $type_params === null ? null : $array_atomic->setTypeParams($type_params);
    }

    /**
     * The intersections of the keys and of the values, or null when one of them has no value
     *
     * @param bool $allow_never whether the intersection can be an empty array, which has no key and no value
     * @return array{Union, Union}|null
     */
    private static function intersectKeyAndValue(
        TArray|TIterable $type_1_atomic,
        TArray|TIterable $type_2_atomic,
        bool $allow_never,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?array {
        $key_intersection = self::intersectUnionTypes(
            $type_1_atomic->type_params[0],
            $type_2_atomic->type_params[0],
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );
        $value_intersection = self::intersectUnionTypes(
            $type_1_atomic->type_params[1],
            $type_2_atomic->type_params[1],
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if ($key_intersection === null
            || $value_intersection === null
            || (!$allow_never && ($key_intersection->isNever() || $value_intersection->isNever()))
        ) {
            return null;
        }

        return [$key_intersection, $value_intersection];
    }

    /**
     * e.g. int|string and value-of<T> (T of array) are value-of<T>, T narrowed to array<array-key, int|string>
     */
    private static function intersectTemplateKeyOrValueOf(
        Union $type_1,
        Union $type_2,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): TTemplateKeyOf|TTemplateValueOf|TKeyOf|TValueOf|null {
        if ($type_1->isSingleAtomic() && !UnionTypeComparator::hasTemplateKeyOrValueOf($type_2)) {
            $template_of = $type_1->getSingleAtomic();
            $other_type = $type_2;
        } elseif ($type_2->isSingleAtomic() && !UnionTypeComparator::hasTemplateKeyOrValueOf($type_1)) {
            $template_of = $type_2->getSingleAtomic();
            $other_type = $type_1;
        } else {
            return null;
        }

        // key-of<properties-of<T>> and value-of<properties-of<T>> keep standing for T, with a narrower bound
        if (TemplateKeyOrValueOf::isOfPropertiesOfATemplate($template_of)) {
            $bound = TemplateKeyOrValueOf::getBound($template_of, $codebase);

            $narrowed_type = $bound === null ? null : self::intersectUnionTypes(
                $bound,
                $other_type,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );

            if ($bound === null || $narrowed_type === null || $narrowed_type->isNever()) {
                return null;
            }

            return $narrowed_type->getId() === $bound->getId()
                ? $template_of
                : TemplateKeyOrValueOf::withBound($template_of, $narrowed_type);
        }

        if (!$template_of instanceof TTemplateKeyOf && !$template_of instanceof TTemplateValueOf) {
            return null;
        }

        $template = $template_of->as->isSingleAtomic() ? $template_of->as->getSingleAtomic() : null;

        if (!$template instanceof TTemplateParam) {
            return null;
        }

        $key_type = TKeyOf::getArrayKeyType($template->as);
        $value_type = TValueOf::getValueType($template->as, $codebase);

        if ($key_type === null || $value_type === null) {
            return null;
        }

        $own_type = $template_of instanceof TTemplateKeyOf ? $key_type : $value_type;
        $narrowed_type = self::intersectUnionTypes(
            $own_type,
            $other_type,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if ($narrowed_type === null || $narrowed_type->isNever()) {
            return null;
        }

        if ($narrowed_type->getId() === $own_type->getId()) {
            return $template_of;
        }

        return TemplateKeyOrValueOf::narrow($template_of, $template, $narrowed_type, $key_type, $value_type);
    }

    /**
     * The intersection of two atomic types, or of their parts when neither contains the other: e.g. callable and
     * string are a callable-string
     *
     * @return list<Atomic>
     */
    private static function intersectAtomicTypesOrParts(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$intersection_performed,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): array {
        $intersection_atomic = self::intersectAtomicTypes(
            $type_1_atomic,
            $type_2_atomic,
            $codebase,
            $intersection_performed,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        if ($intersection_atomic !== null) {
            $intersection_performed = true;

            return [$intersection_atomic];
        }

        $type_1_parts = AtomicParts::split($type_1_atomic, $type_2_atomic, $codebase);
        $type_2_parts = $type_1_parts === null ? AtomicParts::split($type_2_atomic, $type_1_atomic, $codebase) : null;

        if ($type_1_parts === null && $type_2_parts === null) {
            return [];
        }

        $intersection_atomics = [];

        foreach ($type_1_parts ?? [$type_1_atomic] as $type_1_part) {
            foreach ($type_2_parts ?? [$type_2_atomic] as $type_2_part) {
                $intersection_atomics = [
                    ...$intersection_atomics,
                    ...self::intersectAtomicTypesOrParts(
                        $type_1_part,
                        $type_2_part,
                        $codebase,
                        $intersection_performed,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    ),
                ];
            }
        }

        return $intersection_atomics;
    }

    /**
     * $target with the intersection of the keys and of the values of two arrays; a non-empty array of never is no
     * array
     */
    private static function intersectArrayParams(
        TArray $target,
        TArray $type_1_atomic,
        TArray $type_2_atomic,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?TArray {
        $type_params = self::intersectKeyAndValue(
            $type_1_atomic,
            $type_2_atomic,
            !$target instanceof TNonEmptyArray,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        return $type_params === null ? null : $target->setTypeParams($type_params);
    }

    /**
     * A list whose keys another type has too, with the intersection of their values, e.g. non-empty-list and
     * list<T> are non-empty-list<T>
     */
    private static function intersectListValues(
        TKeyedArray $list,
        ?Atomic $wider_type,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): TKeyedArray|TArray|null {
        if (!$list->isGenericList()) {
            return $list;
        }

        if ($wider_type instanceof TArray || $wider_type instanceof TIterable) {
            $wider_value_type = $wider_type->type_params[1];
        } elseif ($wider_type instanceof TKeyedArray && $wider_type->isGenericList()) {
            $wider_value_type = $wider_type->fallback_params[1];
        } else {
            return $list;
        }

        $value_intersection = $wider_type instanceof TKeyedArray
            ? self::intersectValuesOfLists(
                $list->fallback_params[1],
                $wider_value_type,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            )
            : null;
        $value_intersection ??= self::intersectUnionTypes(
            $list->fallback_params[1],
            $wider_value_type,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        );

        $is_non_empty = $list->isNonEmpty() || $wider_type instanceof TNonEmptyArray;

        return $value_intersection === null
            ? null
            : self::getListOfCommonValues($value_intersection, $is_non_empty, $list->from_docblock);
    }

    /**
     * A shape whose keys another array has, with the intersection of their values, e.g. list{mixed} and array<int>
     * are list{int}. An optional key whose value is of no type of the other array is left out, and in a list the keys
     * after it too. With $other_is_list, the other array is a list of its values.
     */
    private static function intersectShapeValues(
        TKeyedArray $shape,
        TArray|TIterable $other,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
        bool $other_is_list = false,
    ): TKeyedArray|TArray|null {
        if ($shape->disjoint_shapes !== null || $shape->disjoint_shapes_beside_empty !== null) {
            $members = [];

            foreach ($shape->getDisjointMembers() as $member) {
                $member_intersection = $member instanceof TKeyedArray
                    ? self::intersectShapeValues(
                        $member,
                        $other,
                        $codebase,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                        $other_is_list,
                    )
                    : self::intersectUnionTypes(
                        new Union([$member]),
                        new Union([$other]),
                        $codebase,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    )?->getSingleAtomic();

                if ($member_intersection !== null) {
                    $members[] = $member_intersection;
                }
            }

            $combined = $members === [] ? null : TypeCombiner::combine($members, $codebase);

            $single = $combined !== null && $combined->isSingleAtomic() ? $combined->getSingleAtomic() : null;

            return $single instanceof TKeyedArray || $single instanceof TArray ? $single : null;
        }

        // a list has its keys in order from 0
        if ($other_is_list
            && !$shape->is_list
            && ($shape->fallback_params !== null
                || array_keys($shape->properties) !== range(0, count($shape->properties) - 1)
                || array_any($shape->properties, static fn(Union $value): bool => $value->possibly_undefined))
        ) {
            return null;
        }

        [$other_key_type, $other_value_type] = $other->type_params;
        $properties = [];
        $left_out_a_list_item = false;

        foreach ($shape->properties as $key => $value) {
            if ($left_out_a_list_item) {
                continue;
            }

            $key_type = new Union([match (true) {
                is_int($key) => new TLiteralInt($key),
                isset($shape->class_strings[$key]) => new TLiteralClassString($key),
                default => TLiteralString::make($key),
            }]);
            $value_intersection = UnionTypeComparator::isContainedBy($codebase, $key_type, $other_key_type)
                ? self::intersectUnionTypes(
                    $value,
                    $other_value_type,
                    $codebase,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )
                : null;

            if ($value_intersection === null || $value_intersection->isNever()) {
                if (!$value->possibly_undefined) {
                    return null;
                }

                $left_out_a_list_item = $shape->is_list || $other_is_list;

                continue;
            }

            $properties[$key] = $value_intersection->setPossiblyUndefined($value->possibly_undefined);
        }

        $fallback_params = null;

        if ($shape->fallback_params !== null) {
            $fallback_key = self::intersectUnionTypes(
                $shape->fallback_params[0],
                $other_key_type,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );
            $fallback_value = self::intersectUnionTypes(
                $shape->fallback_params[1],
                $other_value_type,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );
            $fallback_params = $fallback_key !== null && $fallback_value !== null
                ? [$fallback_key, $fallback_value]
                : null;
        }

        $other_is_non_empty = $other instanceof TNonEmptyArray;

        if ($properties === []) {
            if ($fallback_params !== null) {
                return $other_is_non_empty ? new TNonEmptyArray($fallback_params) : new TArray($fallback_params);
            }

            return $other_is_non_empty ? null : self::getEmptyArrayAtomic();
        }

        $intersection = $shape->withItems($properties, $left_out_a_list_item ? null : $fallback_params);

        if ($other_is_list && $intersection instanceof TKeyedArray && !$intersection->is_list) {
            $intersection = TKeyedArray::make(
                $intersection->properties,
                null,
                $intersection->fallback_params,
                true,
                $intersection->from_docblock,
            );
        }

        if (!$other_is_non_empty || !$intersection instanceof TKeyedArray || $intersection->isNonEmpty()) {
            return $intersection;
        }

        // the only key that is left is the one a non-empty array has
        if ($fallback_params === null && count($properties) === 1) {
            return $intersection->withItems(
                array_map(static fn(Union $value): Union => $value->setPossiblyUndefined(false), $properties),
                null,
            );
        }

        return new TNonEmptyArray($intersection->getGenericArrayType()->type_params);
    }

    /**
     * The intersection of two atomic types neither of which contains the other
     */
    private static function intersectOverlappingAtomics(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?Atomic {
        if ($type_1_atomic::class === TClassString::class
            && $type_2_atomic::class === TClassString::class
            && $type_1_atomic->as_type
            && $type_2_atomic->as_type
        ) {
            if (!ClassLikeStringComparator::canBeOfTheSameKind($codebase, $type_1_atomic, $type_2_atomic)) {
                return null;
            }

            // class-string<User> and class-string<HasId> are class-string<User&HasId>
            $as_type = self::intersectUnionTypes(
                new Union([$type_1_atomic->as_type]),
                new Union([$type_2_atomic->as_type]),
                $codebase,
                $allow_interface_equality,
            )?->getSingleAtomic();

            return $as_type instanceof TNamedObject
                ? $type_1_atomic->setAs($as_type->value, $as_type)->setKind(
                    $type_1_atomic->is_interface || $type_2_atomic->is_interface,
                    $type_1_atomic->is_enum || $type_2_atomic->is_enum,
                )
                : null;
        }

        if ($type_1_atomic instanceof TString && $type_2_atomic instanceof TString) {
            return self::intersectOverlappingStrings($type_1_atomic, $type_2_atomic);
        }

        if ($type_1_atomic instanceof TArray && $type_2_atomic instanceof TArray) {
            // e.g. array<string, int> and non-empty-array are non-empty-array<string, int>
            return self::intersectArrayParams(
                $type_2_atomic instanceof TNonEmptyArray && !$type_1_atomic instanceof TNonEmptyArray
                    ? $type_2_atomic
                    : $type_1_atomic,
                $type_1_atomic,
                $type_2_atomic,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );
        }

        if ($type_1_atomic instanceof TKeyedArray
            && $type_2_atomic instanceof TKeyedArray
            && $type_1_atomic->isGenericList()
            && $type_2_atomic->isGenericList()
        ) {
            // e.g. non-empty-list<string> and list<non-empty-string> are non-empty-list<non-empty-string>
            $value_intersection = self::intersectValuesOfLists(
                $type_1_atomic->fallback_params[1],
                $type_2_atomic->fallback_params[1],
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            );

            if ($value_intersection !== null) {
                return self::getListOfCommonValues(
                    $value_intersection,
                    $type_1_atomic->isNonEmpty() || $type_2_atomic->isNonEmpty(),
                    $type_1_atomic->from_docblock && $type_2_atomic->from_docblock,
                );
            }
        }

        [$array, $other] = $type_1_atomic instanceof TKeyedArray || $type_2_atomic instanceof TIterable
            ? [$type_1_atomic, $type_2_atomic]
            : [$type_2_atomic, $type_1_atomic];

        // no array is e.g. Countable
        if ($other instanceof TIterable && array_any($other->extra_types, self::isObject(...))) {
            return null;
        }

        // a shape and a list, e.g. list{mixed} and list<int> are list{int}
        if ($type_1_atomic instanceof TKeyedArray
            && $type_2_atomic instanceof TKeyedArray
            && $type_1_atomic->isGenericList() !== $type_2_atomic->isGenericList()
        ) {
            [$shape, $list] = $type_1_atomic->isGenericList()
                ? [$type_2_atomic, $type_1_atomic]
                : [$type_1_atomic, $type_2_atomic];
            $list_params = [self::getListKey(), $list->fallback_params[1] ?? self::getMixed()];

            return self::intersectShapeValues(
                $shape,
                $list->isNonEmpty() ? new TNonEmptyArray($list_params) : new TArray($list_params),
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
                true,
            );
        }

        if ($array instanceof TKeyedArray && ($other instanceof TArray || $other instanceof TIterable)) {
            // e.g. list<int|string> and iterable<int, string|bool> are list<string>; a list with fewer keys, e.g. of
            // array<0, string>, is no generic list
            if (!$array->isGenericList()) {
                return self::intersectShapeValues(
                    $array,
                    $other,
                    $codebase,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                );
            }

            return UnionTypeComparator::isContainedBy($codebase, self::getListKey(), $other->type_params[0])
                ? self::intersectListValues(
                    $array,
                    $other,
                    $codebase,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                )
                : null;
        }

        return self::intersectArrayWithIterable(
            $codebase,
            $type_1_atomic,
            $type_2_atomic,
            $allow_interface_equality,
            $allow_float_int_equality,
        );
    }

    /**
     * @psalm-pure
     */
    private static function isObject(Atomic $type): bool
    {
        return $type instanceof TNamedObject
            || $type instanceof TObjectWithProperties
            || $type instanceof TCallableObject;
    }

    /**
     * Where Psalm has no type for both, the one of them that says more, e.g. lowercase-string and literal-string are
     * literal-string
     *
     * @psalm-pure
     */
    private static function intersectOverlappingStrings(TString $type_1, TString $type_2): ?TString
    {
        return ($type_2 instanceof TNonspecificLiteralString
                ? StringRefinement::intersectAsserted($type_2, $type_1)
                : StringRefinement::intersectAsserted($type_1, $type_2))
            ?? StringRefinement::intersectDecimalIntString($type_1, $type_2)
            ?? StringRefinement::intersectSingleLetter($type_1, $type_2)
            ?? StringRefinement::intersectSingleLetter($type_2, $type_1);
    }

    /**
     * The values two lists have in common: never if there are none, null if some of them can't be computed, as
     * intersectUnionTypes() leaves out the pairs of types it can't intersect
     */
    private static function intersectValuesOfLists(
        Union $type_1,
        Union $type_2,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?Union {
        if (!self::canIntersectEachPair(
            $type_1,
            $type_2,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        )) {
            return null;
        }

        return self::intersectUnionTypes(
            $type_1,
            $type_2,
            $codebase,
            $allow_interface_equality,
            $allow_float_int_equality,
        ) ?? self::getNever();
    }

    /**
     * Whether each type of one union can be intersected with each type of the other or has no value in common with
     * it, down to the keys and values of arrays and iterables
     */
    private static function canIntersectEachPair(
        Union $type_1,
        Union $type_2,
        Codebase $codebase,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): bool {
        if ($type_1 instanceof RecursiveUnion || $type_2 instanceof RecursiveUnion) {
            return false;
        }

        foreach ($type_1->getAtomicTypes() as $type_1_atomic) {
            foreach ($type_2->getAtomicTypes() as $type_2_atomic) {
                if (self::areKnownDisjoint($codebase, $type_1_atomic, $type_2_atomic, $allow_interface_equality)) {
                    continue;
                }

                $type_1_params = self::getKeyAndValue($type_1_atomic);
                $type_2_params = self::getKeyAndValue($type_2_atomic);

                if ($type_1_params !== null && $type_2_params !== null) {
                    foreach ($type_1_params as $i => $type_1_param) {
                        if (!self::canIntersectEachPair(
                            $type_1_param,
                            $type_2_params[$i],
                            $codebase,
                            $allow_interface_equality,
                            $allow_float_int_equality,
                        )) {
                            return false;
                        }
                    }
                }

                if (self::intersectUnionTypes(
                    new Union([$type_1_atomic]),
                    new Union([$type_2_atomic]),
                    $codebase,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                ) === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * @return array{Union, Union}|null
     * @psalm-capabilities read-props
     */
    private static function getKeyAndValue(Atomic $type): ?array
    {
        if ($type instanceof TArray || $type instanceof TIterable) {
            return $type->type_params;
        }

        return $type instanceof TKeyedArray && $type->isGenericList() ? $type->fallback_params : null;
    }

    /**
     * Whether two types have no value in common. canExpressionTypesBeIdentical() says false of some types that
     * overlap without one containing the other, so it is only asked about scalars but class-strings, and about named
     * objects but closures, generic ones and intersections.
     */
    private static function areKnownDisjoint(
        Codebase $codebase,
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        bool $allow_interface_equality,
    ): bool {
        if (AtomicKind::areDisjoint($type_1_atomic, $type_2_atomic)) {
            return true;
        }

        foreach ([$type_1_atomic, $type_2_atomic] as $atomic) {
            $is_comparable = match (true) {
                $atomic instanceof Scalar => !$atomic instanceof TClassString,
                $atomic instanceof TNamedObject => !$atomic instanceof TClosure
                    && !$atomic instanceof TGenericObject
                    && $atomic->extra_types === [],
                default => false,
            };

            if (!$is_comparable) {
                return false;
            }
        }

        return !UnionTypeComparator::canExpressionTypesBeIdentical(
            $codebase,
            new Union([$type_1_atomic]),
            new Union([$type_2_atomic]),
            $allow_interface_equality,
        );
    }

    /**
     * The list of the values two lists have in common, non-empty if one of them is; the empty list when they have
     * no value in common and both can be empty
     *
     * @psalm-pure
     */
    private static function getListOfCommonValues(
        Union $value_intersection,
        bool $is_non_empty,
        bool $from_docblock,
    ): TKeyedArray|TArray|null {
        if ($value_intersection->isNever()) {
            return $is_non_empty ? null : self::getEmptyArrayAtomic();
        }

        return $is_non_empty
            ? self::getNonEmptyListAtomic($value_intersection, $from_docblock)
            : self::getListAtomic($value_intersection, $from_docblock);
    }

    private static function intersectAtomicTypes(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        Codebase $codebase,
        bool &$intersection_performed,
        bool $allow_interface_equality,
        bool $allow_float_int_equality,
    ): ?Atomic {
        $intersection_atomic = null;
        $wider_type = null;
        if ($type_1_atomic instanceof TNamedObject
            && $type_2_atomic instanceof TNamedObject
        ) {
            $is_plain_1 = $type_1_atomic::class === TNamedObject::class;

            // the other one is the narrower type, e.g. a generic object
            if ($type_1_atomic->value === $type_2_atomic->value
                && $is_plain_1 !== ($type_2_atomic::class === TNamedObject::class)
            ) {
                [$intersection_atomic, $wider_type] = $is_plain_1
                    ? [$type_2_atomic, $type_1_atomic]
                    : [$type_1_atomic, $type_2_atomic];
                $intersection_performed = true;
            }
        }
        if ($type_1_atomic instanceof TInt && $type_2_atomic instanceof TInt) {
            $int_intersection = TIntRange::intersectIntRanges(
                TIntRange::convertToIntRange($type_1_atomic),
                TIntRange::convertToIntRange($type_2_atomic),
            );
            if ($int_intersection
                && ($int_intersection->min_bound !== null || $int_intersection->max_bound !== null)
            ) {
                if ($int_intersection->min_bound !== null
                    && $int_intersection->min_bound === $int_intersection->max_bound
                ) {
                    return new TLiteralInt($int_intersection->min_bound);
                }
                return $int_intersection;
            }
        }

        if ($type_1_atomic instanceof TIterable
            && $type_2_atomic instanceof TIterable
            && ($iterable_intersection = self::intersectIterables(
                $type_1_atomic,
                $type_2_atomic,
                $codebase,
                $allow_interface_equality,
                $allow_float_int_equality,
            )) !== null
        ) {
            return $iterable_intersection;
        }

        if (null === $intersection_atomic) {
            try {
                $comparison_result_2_in_1 = new TypeComparisonResult();
                $comparison_result_1_in_2 = new TypeComparisonResult();

                // an object that is only castable to string is not contained by string
                if (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $type_2_atomic,
                    $type_1_atomic,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $comparison_result_2_in_1,
                ) && !$comparison_result_2_in_1->to_string_cast) {
                    $intersection_atomic = $type_2_atomic;
                    $wider_type = $type_1_atomic;
                    $intersection_performed = true;
                } elseif (AtomicTypeComparator::isContainedBy(
                    $codebase,
                    $type_1_atomic,
                    $type_2_atomic,
                    $allow_interface_equality,
                    $allow_float_int_equality,
                    $comparison_result_1_in_2,
                ) && !$comparison_result_1_in_2->to_string_cast) {
                    $intersection_atomic = $type_1_atomic;
                    $wider_type = $type_2_atomic;
                    $intersection_performed = true;
                } else {
                    $intersection_atomic = self::intersectOverlappingAtomics(
                        $type_1_atomic,
                        $type_2_atomic,
                        $codebase,
                        $allow_interface_equality,
                        $allow_float_int_equality,
                    );
                }

                if ($intersection_atomic
                    && !self::hasIntersection($type_1_atomic)
                    && !self::hasIntersection($type_2_atomic)
                ) {
                    if ($intersection_atomic instanceof TArray && $wider_type instanceof TArray) {
                        // containment can leave wider generic params
                        return self::intersectArrayParams(
                            $intersection_atomic,
                            $intersection_atomic,
                            $wider_type,
                            $codebase,
                            $allow_interface_equality,
                            $allow_float_int_equality,
                        );
                    }
                    if ($intersection_atomic instanceof TKeyedArray) {
                        return self::intersectListValues(
                            $intersection_atomic,
                            $wider_type,
                            $codebase,
                            $allow_interface_equality,
                            $allow_float_int_equality,
                        );
                    }
                    return $intersection_atomic;
                }
            } catch (InvalidArgumentException) {
                // Ignore non-existing classes during initial scan
            }
        }

        if (self::mayIntersect($type_1_atomic, $type_2_atomic, $codebase)) {
            return self::intersectIntersectionTypes(
                $type_1_atomic,
                $type_2_atomic,
                $intersection_atomic,
                $codebase,
            );
        }

        return $intersection_atomic;
    }

    /**
     * The intersection of two types that support intersection, $narrower_atomic being the one the other holds, if any
     *
     * @param TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $type_1_atomic
     * @param TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $type_2_atomic
     */
    private static function intersectIntersectionTypes(
        Atomic $type_1_atomic,
        Atomic $type_2_atomic,
        ?Atomic $narrower_atomic,
        Codebase $codebase,
    ): ?Atomic {
        if ($type_1_atomic instanceof TNamedObject && $type_2_atomic instanceof TNamedObject) {
            try {
                $first = $codebase->classlike_storage_provider->get($type_1_atomic->value);
                $second = $codebase->classlike_storage_provider->get($type_2_atomic->value);
                $first_is_class = !$first->is_interface && !$first->is_trait;
                $second_is_class = !$second->is_interface && !$second->is_trait;
                if ($first_is_class
                    && $second_is_class
                    && !self::areSameClassWithObjectShapes($type_1_atomic, $type_2_atomic)
                ) {
                    return $narrower_atomic;
                }
            } catch (InvalidArgumentException) {
                // Ignore non-existing classes during initial scan
            }
        }

        return $narrower_atomic === $type_2_atomic
            ? self::intersectWithWiderType($codebase, $type_2_atomic, $type_1_atomic)
            : self::intersectWithWiderType($codebase, $type_1_atomic, $type_2_atomic);
    }

    /**
     * $intersection_atomic with the parts of $wider_type added, or null when no value has both
     *
     * @param TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $intersection_atomic
     * @param TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $wider_type
     */
    private static function intersectWithWiderType(
        Codebase $codebase,
        Atomic $intersection_atomic,
        Atomic $wider_type,
    ): ?Atomic {
        $wider_type_clone = $wider_type->setIntersectionTypes([]);

        $final_intersection = [$wider_type_clone->getKey() => $wider_type_clone];

        try {
            foreach ([
                ...array_values($intersection_atomic->getIntersectionTypes()),
                ...array_values($wider_type->getIntersectionTypes()),
            ] as $intersection_part) {
                $part_key = $intersection_part->getKey();
                $same_key_part = $final_intersection[$part_key] ?? null;

                // every object shape has the key `object`: their properties are those of all of them
                $final_intersection[$part_key] = $intersection_part instanceof TObjectWithProperties
                    && $same_key_part instanceof TObjectWithProperties
                        ? TypeParser::mergeObjectShapes($codebase, $same_key_part, $intersection_part)
                        : $intersection_part;
            }

            $own_key = $intersection_atomic->getKey();
            $same_key_part = $final_intersection[$own_key] ?? null;

            if ($intersection_atomic instanceof TObjectWithProperties
                && $same_key_part instanceof TObjectWithProperties
            ) {
                $intersection_atomic = TypeParser::mergeObjectShapes($codebase, $intersection_atomic, $same_key_part);
                unset($final_intersection[$own_key]);
            }
        } catch (TypeParseTreeException) {
            return null;
        }

        // the class is already the intersection's own type
        if ($intersection_atomic instanceof TNamedObject
            && $wider_type instanceof TNamedObject
            && self::isSameNamedObject($intersection_atomic, $wider_type)
        ) {
            unset($final_intersection[$wider_type_clone->getKey()]);
        }

        return $intersection_atomic->setIntersectionTypes($final_intersection);
    }

    /**
     * Whether both are the same class with the same type arguments, whatever they are intersected with
     *
     * @psalm-pure
     */
    private static function isSameNamedObject(TNamedObject $type_1, TNamedObject $type_2): bool
    {
        // class names are case-insensitive, type arguments are not
        return $type_1::class === $type_2::class
            && strtolower($type_1->value) === strtolower($type_2->value)
            && substr($type_1->getKey(false), strlen($type_1->value))
                === substr($type_2->getKey(false), strlen($type_2->value));
    }

    /**
     * @psalm-pure
     */
    private static function areSameClassWithObjectShapes(TNamedObject $type_1, TNamedObject $type_2): bool
    {
        return self::isSameNamedObject($type_1, $type_2)
            && ($type_1->extra_types['object'] ?? null) instanceof TObjectWithProperties
            && ($type_2->extra_types['object'] ?? null) instanceof TObjectWithProperties;
    }

    /**
     * Both types support intersection, and a template whose bound no object can satisfy (e.g. `string`)
     * isn't intersected with a class
     *
     * @psalm-assert-if-true TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $type_1
     * @psalm-assert-if-true TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $type_2
     */
    private static function mayIntersect(Atomic $type_1, Atomic $type_2, Codebase $codebase): bool
    {
        if (!self::mayHaveIntersection($type_1, $codebase) || !self::mayHaveIntersection($type_2, $codebase)) {
            return false;
        }

        [$template, $other] = $type_2 instanceof TTemplateParam ? [$type_2, $type_1] : [$type_1, $type_2];

        return !($template instanceof TTemplateParam
            && $other instanceof TNamedObject
            && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $template->as, new Union([$other])));
    }

    /**
     * @psalm-assert-if-true TIterable|TNamedObject|TTemplateParam|TObjectWithProperties $type
     * @psalm-mutation-free
     */
    private static function mayHaveIntersection(Atomic $type, Codebase $codebase): bool
    {
        if ($type instanceof TIterable
            || $type instanceof TTemplateParam
            || $type instanceof TObjectWithProperties
        ) {
            return true;
        }
        if (!$type instanceof TNamedObject) {
            return false;
        }
        try {
            $storage = $codebase->classlike_storage_provider->get($type->value);
        } catch (InvalidArgumentException) {
            // Ignore non-existing classes during initial scan
            return true;
        }
        return !$storage->final;
    }

    /**
     * @psalm-pure
     */
    private static function hasIntersection(Atomic $type): bool
    {
        return self::isIntersectionType($type) && $type->extra_types;
    }

    /**
     * @psalm-assert-if-true TNamedObject|TTemplateParam|TIterable|TObjectWithProperties|TCallableObject $type
     * @psalm-pure
     */
    public static function isIntersectionType(Atomic $type): bool
    {
        return $type instanceof TNamedObject
            || $type instanceof TTemplateParam
            || $type instanceof TIterable
            || $type instanceof TObjectWithProperties
            || $type instanceof TCallableObject;
    }
}

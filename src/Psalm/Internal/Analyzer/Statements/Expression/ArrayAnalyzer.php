<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\InterpreterArguments;
use Psalm\Internal\Codebase\NosqlEqualityOperand;
use Psalm\Internal\Codebase\ShellCommandTaints;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\PropertyWrites;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\DuplicateArrayKey;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\MixedArrayOffset;
use Psalm\Issue\PossiblyInvalidArrayOffset;
use Psalm\Issue\PossiblyInvalidOperand;
use Psalm\Issue\PossiblyNullArrayOffset;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TCallableString;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNonDecimalIntString;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTraitString;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_map;
use function array_push;
use function array_shift;
use function array_unshift;
use function array_values;
use function count;
use function ctype_digit;
use function filter_var;
use function is_int;
use function is_string;
use function preg_match;
use function substr;

use const FILTER_VALIDATE_INT;
use const PHP_INT_MAX;

/**
 * @internal
 */
final class ArrayAnalyzer
{
    /**
     * How many arrays are built at most, one for each shape kept apart in the arrays unpacked
     */
    public const MAX_SHAPE_COMBINATIONS = 64;

    public const READ_ONLY_REF_ARRAY_ATTRIBUTE = 'psalm_read_only_ref_array';

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Array_ $stmt,
        Context $context,
    ): bool {
        // if the array is empty, this special type allows us to match any other array type against it
        if (count($stmt->items) === 0) {
            $statements_analyzer->node_data->setType($stmt, Type::getEmptyArray());

            return true;
        }

        $codebase = $statements_analyzer->codebase;

        $array_creation_info = new ArrayCreationInfo();
        $array_creation_info->is_command = $stmt->hasAttribute(ShellCommandTaints::COMMAND_ATTRIBUTE);
        $array_creation_info->is_read_only_ref_array =
            $stmt->getAttribute(self::READ_ONLY_REF_ARRAY_ATTRIBUTE) === true;

        // the array built with each shape kept apart in the arrays unpacked, once one has such shapes
        $shape_creation_infos = null;

        foreach ($stmt->items as $offset => $item) {
            if ($item->unpack) {
                if ($offset > 1 && isset($stmt->items[1]) && !$array_creation_info->is_command) {
                    $array_creation_info->is_command = self::runsScript(
                        $statements_analyzer,
                        $array_creation_info,
                        $stmt->items[0],
                        $stmt->items[1],
                    );
                }

                $shape_creation_infos = self::analyzeUnpackedArrayItem(
                    $statements_analyzer,
                    $context,
                    $array_creation_info,
                    $shape_creation_infos,
                    $item,
                    $codebase,
                );
            } else {
                self::analyzeArrayItem(
                    $statements_analyzer,
                    $context,
                    $array_creation_info,
                    $shape_creation_infos,
                    $item,
                    $codebase,
                );
            }
        }

        $array_type = self::getAtomicArrayType($statements_analyzer, $array_creation_info, $stmt, $codebase);

        if ($shape_creation_infos !== null) {
            $array_type = self::getShapeArrayType($statements_analyzer, $shape_creation_infos, $stmt, $codebase)
                ?? $array_type;
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            $array_type instanceof TArray && $array_type->isEmptyArray()
                ? Type::getEmptyArray()
                : self::getArrayType($statements_analyzer, $array_creation_info, $array_type),
        );

        return true;
    }

    /**
     * Whether the array is the command of an interpreter running a script, given to a call or not: its next arguments
     * aren't run
     *
     * @psalm-capabilities read-props
     */
    private static function runsScript(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $program,
        PhpParser\Node\ArrayItem $script,
    ): bool {
        $items = $array_creation_info->property_types;

        if (!$statements_analyzer->getTaintFlowGraphWithSuppressed()
            || $program->unpack
            || $program->key
            || $script->unpack
            || $script->key
            || !isset($items[0], $items[1])
            || array_any(
                ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $script->value),
                static fn(string $prefix): bool => preg_match('/^[-+]/', $prefix) === 1,
            )
        ) {
            return false;
        }

        $list = TKeyedArray::make($items, null, [Type::getInt(), Type::getMixed()]);

        return $list instanceof TKeyedArray && InterpreterArguments::runsScript($list);
    }

    /**
     * The type once for each of the shapes kept apart in it, the empty array included, with the other types it has
     *
     * @return non-empty-list<Union>
     * @psalm-pure
     */
    public static function getTypePerDisjointShape(Union $type): array
    {
        $atomic_types = $type->getAtomicTypes();
        $array_type = $atomic_types['array'] ?? null;

        if (!$array_type instanceof TKeyedArray || !$array_type->hasDisjointMembers()) {
            return [$type];
        }

        $types = [];
        foreach ($array_type->getDisjointMembers() as $shape) {
            $types[] = $type->setTypes([...$atomic_types, 'array' => $shape]);
        }

        return $types;
    }

    /**
     * The arrays built with each shape kept apart in the arrays unpacked, combined
     *
     * @param non-empty-list<ArrayCreationInfo> $shape_creation_infos
     */
    private static function getShapeArrayType(
        StatementsAnalyzer $statements_analyzer,
        array $shape_creation_infos,
        PhpParser\Node\Expr\Array_ $stmt,
        Codebase $codebase,
    ): TArray|TKeyedArray|null {
        $edits_before = IssueBuffer::startDiscardedRecording();
        $shape_array_types = array_map(
            static fn(ArrayCreationInfo $shape_creation_info): TArray|TKeyedArray => self::getAtomicArrayType(
                $statements_analyzer,
                $shape_creation_info,
                $stmt,
                $codebase,
            ),
            $shape_creation_infos,
        );
        IssueBuffer::stopDiscardedRecording($edits_before);

        $shape_array_type = TypeCombiner::combine($shape_array_types, $codebase);
        if (!$shape_array_type->isSingleAtomic()) {
            return null;
        }

        $shape_array_atomic_type = $shape_array_type->getSingleAtomic();

        return $shape_array_atomic_type instanceof TArray || $shape_array_atomic_type instanceof TKeyedArray
            ? $shape_array_atomic_type
            : null;
    }

    private static function getAtomicArrayType(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\Expr\Array_ $stmt,
        Codebase $codebase,
    ): TArray|TKeyedArray {
        // the items of a shape are all at keys of known value, and its implicit keys are valid
        if ($array_creation_info->can_create_objectlike && count($array_creation_info->property_types) !== 0) {
            return $array_creation_info->getKeyedArrayType($array_creation_info->property_types, null);
        }

        if ($array_creation_info->item_key_atomic_types === []
            || $array_creation_info->item_value_atomic_types === []
        ) {
            return Type::getEmptyArrayAtomic();
        }

        self::reportInvalidKeys($statements_analyzer, $array_creation_info, $stmt, $codebase);

        $item_key_type = self::castItemKeyType(
            $statements_analyzer,
            TypeCombiner::combine($array_creation_info->item_key_atomic_types, $codebase),
            $stmt,
            $codebase,
        );
        $item_value_type = TypeCombiner::combine($array_creation_info->item_value_atomic_types, $codebase);

        // if this array looks like an object-like array, let's return that instead
        if (count($array_creation_info->property_types) !== 0) {
            return $array_creation_info->getKeyedArrayType(
                $array_creation_info->property_types,
                [$item_key_type, $item_value_type],
            );
        }

        if ($array_creation_info->all_list) {
            return $array_creation_info->can_be_empty
                ? Type::getListAtomic($item_value_type)
                : Type::getNonEmptyListAtomic($item_value_type);
        }

        $array_args = [$item_key_type, $item_value_type];
        return $array_creation_info->can_be_empty ? new TArray($array_args) : new TNonEmptyArray($array_args);
    }

    /**
     * Reports the keys written that can't be array keys. A key that is valid in a part of its type is reported as a
     * possible mistake, as in a write to an offset; the key of an item with no valid part is an error, whatever the
     * other items have.
     */
    private static function reportInvalidKeys(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\Expr\Array_ $stmt,
        Codebase $codebase,
    ): void {
        foreach ($array_creation_info->written_item_key_types as $written_key_type) {
            // a template is written as each type of its bound may be
            $key_types = ArrayFetchAnalyzer::replaceTemplatesWithBounds($written_key_type)->getAtomicTypes();

            foreach ($key_types as $atomic_key_type) {
                if ($atomic_key_type instanceof TMixed
                    || $atomic_key_type instanceof TTypeVariable
                    || self::isArrayKey($atomic_key_type, $codebase)
                ) {
                    continue;
                }

                if ($atomic_key_type instanceof TNever) {
                    ExpressionAnalyzer::reportNoValue($statements_analyzer, $written_key_type, $stmt, 'offset');
                    continue;
                }

                $message = 'Cannot create offset of type ' . $written_key_type->getId() . ', expecting array-key';
                $location = new CodeLocation($statements_analyzer, $stmt);

                IssueBuffer::maybeAdd(
                    !ArrayFetchAnalyzer::canBeAnArrayKey($key_types, $codebase)
                        ? new InvalidArrayOffset($message, $location)
                        : ($atomic_key_type instanceof TNull
                            ? new PossiblyNullArrayOffset($message, $location)
                            : new PossiblyInvalidArrayOffset($message, $location)),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * Whether a key of this type is used as it is, unlike a numeric, which may be a float
     */
    private static function isArrayKey(Atomic $atomic_key_type, Codebase $codebase): bool
    {
        return !$atomic_key_type instanceof TNumeric
            && !ArrayFetchAnalyzer::isScalarOffsetType($atomic_key_type, $codebase)
            && ArrayFetchAnalyzer::canBeAnArrayKey([$atomic_key_type], $codebase);
    }

    /**
     * The type of the keys PHP makes of those written, the invalid ones included
     */
    private static function castItemKeyType(
        StatementsAnalyzer $statements_analyzer,
        Union $item_key_type,
        PhpParser\Node\Expr\Array_ $stmt,
        Codebase $codebase,
    ): Union {
        $has_bad_types = false;
        $good_types = [];

        foreach ($item_key_type->getAtomicTypes() as $atomic_key_type) {
            if ($atomic_key_type instanceof TMixed) {
                IssueBuffer::maybeAdd(
                    new MixedArrayOffset(
                        'Cannot create mixed offset – expecting array-key',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                $has_bad_types = true;
                $good_types[] = new TArrayKey;
            } elseif ($atomic_key_type instanceof TTypeVariable) {
                // a type variable is a key, constrained from above to array-key
                $statements_analyzer->type_variable_tracker->addBounds(
                    [],
                    [[$atomic_key_type->name, new TemplateBound(Type::getArrayKey())]],
                    new CodeLocation($statements_analyzer, $stmt),
                );

                $good_types[] = $atomic_key_type;
            } elseif (self::isArrayKey($atomic_key_type, $codebase)) {
                $good_types[] = $atomic_key_type;
            } else {
                $has_bad_types = true;

                if ($atomic_key_type instanceof TNull) {
                    $good_types[] = Type::getAtomicStringFromLiteral('');
                } else {
                    array_push($good_types, ...ArrayFetchAnalyzer::getOffsetCastTypes($atomic_key_type));
                }
            }
        }

        return $has_bad_types ? TypeCombiner::combine($good_types, $codebase) : $item_key_type;
    }

    /**
     * The int PHP casts an array key to, or false if it stays a string
     *
     * @psalm-pure
     */
    public static function getLiteralArrayKeyInt(
        string|int $literal_array_key,
    ): false|int {
        if (is_int($literal_array_key)) {
            return $literal_array_key;
        }

        // most keys are names
        if ($literal_array_key === '' || ($literal_array_key[0] !== '-' && !ctype_digit($literal_array_key[0]))) {
            return false;
        }

        // only an int in its canonical decimal form is cast to an int, e.g. not '015', '+5', '5 ' or '-0'
        // (int) warns on PHP 8.5.0 and 8.5.1 for strings like '6e5212ed-...' that parse as an out-of-range float
        $int_array_key = filter_var($literal_array_key, FILTER_VALIDATE_INT);

        return $int_array_key !== false && (string) $int_array_key === $literal_array_key ? $int_array_key : false;
    }

    /**
     * The type of an array key after PHP casts decimal int strings to ints, e.g. `'5'` to `5`,
     * `decimal-int-string` to `int` and `numeric-string` to `int|numeric-string`
     *
     * @psalm-pure
     */
    public static function castArrayKeyType(Union $key_type): Union
    {
        $may_change = false;
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                || $atomic_type instanceof TNumericString
                || self::isIntArrayKeyString($atomic_type)
            ) {
                $may_change = true;
                break;
            }
        }

        if (!$may_change) {
            return $key_type;
        }

        $input_types = [];
        $changed = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                // each value of `T of decimal-int-string` is cast too, so such keys are ints rather than T, and
                // those of `T of numeric-string` are T|int
                [$cast_types, $template] = self::splitTemplateArrayKey($atomic_type);

                if ($cast_types !== []) {
                    $changed = true;
                    $input_types = [...$input_types, ...$cast_types];

                    if ($template !== null) {
                        $input_types[] = $template;
                    }

                    continue;
                }
            }

            $input_types[] = $atomic_type;
        }

        $atomic_types = [];

        foreach ($input_types as $atomic_type) {
            if ($atomic_type instanceof TDecimalIntString) {
                $atomic_type = new TInt($atomic_type->from_docblock);
                $changed = true;
            } elseif ($atomic_type instanceof TNumericString) {
                // e.g. '12' is cast to an int, but '1.5', '012' or ' 12' stay strings
                $atomic_types['int'] ??= new TInt($atomic_type->from_docblock);
                $changed = true;
            } elseif (self::isIntArrayKeyString($atomic_type)) {
                $atomic_type = new TLiteralInt((int) $atomic_type->value, $atomic_type->from_docblock);
                $changed = true;
            }

            $atomic_types[$atomic_type->getKey()] ??= $atomic_type;
        }

        // an int contains every literal int
        if ($changed && isset($atomic_types['int'])) {
            foreach ($atomic_types as $key => $atomic_type) {
                if ($atomic_type instanceof TInt && $key !== 'int') {
                    unset($atomic_types[$key]);
                }
            }
        }

        return $changed && $atomic_types !== [] ? $key_type->setTypes($atomic_types) : $key_type;
    }

    /**
     * The type of a key read from an array: a string may be an int there, unless its type or an int beside it says so.
     * With $cast_strings (reportUnsafeArrayStringKeyCasting), such a string is read as `int|non-decimal-int-string`.
     *
     * @psalm-pure
     */
    public static function getReadKeyType(Union $key_type, bool $cast_strings = false): Union
    {
        if ($cast_strings) {
            $cast_type = self::castReadStringKeys($key_type);

            if ($cast_type !== null) {
                return $cast_type;
            }
        }

        return !$key_type->from_array_key && self::mayHideIntKey($key_type)
            ? $key_type->setProperties(['from_array_key' => true])
            : $key_type;
    }

    /**
     * With reportUnsafeArrayStringKeyCasting, the keys an array of the key type holds: the key type and what a key read
     * from it is, as `int|non-decimal-int-string` for a string
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getHeldKeyType(Codebase $codebase, Union $key_type): Union
    {
        if (!$codebase->config->report_unsafe_array_string_key_casting) {
            return $key_type;
        }

        $cast_type = self::castReadStringKeys($key_type);

        return $cast_type === null ? $key_type : Type::combineUnionTypes($key_type, $cast_type);
    }

    /**
     * The key type with each string that may be a decimal int string split into `int` and the strings PHP keeps, or
     * null if it has none. A template keeps its link to the type it stands for, and a refined string, which has no
     * variant without decimal int strings, stays as it is beside the `int`.
     *
     * @psalm-pure
     */
    private static function castReadStringKeys(Union $key_type): ?Union
    {
        $cast_type = self::castArrayKeyType($key_type);
        $atomic_types = [];
        // e.g. the keys of an array<'5', T>, which it holds as 5
        $changed = $cast_type !== $key_type;

        foreach ($cast_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                if (self::mayHideIntKey($atomic_type->as)) {
                    $atomic_types['int'] ??= new TInt($atomic_type->from_docblock);
                    $changed = true;
                }
            } elseif ($atomic_type instanceof TString
                && !$atomic_type instanceof TLiteralString
                && !$atomic_type instanceof TNonDecimalIntString
                && !$atomic_type instanceof TClassString
                && !$atomic_type instanceof TTraitString
                && !$atomic_type instanceof TCallableString
            ) {
                $atomic_types['int'] ??= new TInt($atomic_type->from_docblock);

                if ($atomic_type::class === TString::class) {
                    $atomic_type = new TNonDecimalIntString($atomic_type->from_docblock);
                }

                $changed = true;
            }

            $atomic_types[$atomic_type->getKey()] ??= $atomic_type;
        }

        if (!$changed) {
            return null;
        }

        // an int contains every literal int
        if (isset($atomic_types['int'])) {
            foreach ($atomic_types as $key => $atomic_type) {
                if ($atomic_type instanceof TInt && $key !== 'int') {
                    unset($atomic_types[$key]);
                }
            }
        }

        return $atomic_types === []
            ? null
            : $key_type->setTypes($atomic_types)->setProperties(['from_array_key' => false]);
    }

    /**
     * The type with the int a string key read from an array may be, for a check that tells them apart
     *
     * @psalm-pure
     */
    public static function addHiddenIntKey(Union $type): Union
    {
        return $type->from_array_key && !$type->hasInt()
            ? $type->getBuilder()->addType(new TInt())->freeze()->setProperties(['from_array_key' => false])
            : $type;
    }

    /**
     * The type to compare with another one: the int a string key may be only matters to a value that is no string
     *
     * @psalm-pure
     */
    public static function addHiddenIntKeyComparedWith(Union $type, ?Union $other_type): Union
    {
        return $other_type?->hasInt() && !$other_type->hasString() ? self::addHiddenIntKey($type) : $type;
    }

    /**
     * Whether a string of the key type may be an int in the array, as PHP casts `'5'`, with no int in the type
     *
     * @psalm-pure
     */
    public static function mayHideIntKey(Union $key_type): bool
    {
        $may_hide_int = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt
                || $atomic_type instanceof TArrayKey
                || $atomic_type instanceof TScalar
                || $atomic_type instanceof TMixed
            ) {
                return false;
            }

            if ($atomic_type instanceof TTemplateParam) {
                $may_hide_int = $may_hide_int || self::mayHideIntKey($atomic_type->as);
            } elseif (self::isIntArrayKeyString($atomic_type)) {
                $may_hide_int = true;
            } elseif ($atomic_type instanceof TString
                && !$atomic_type instanceof TLiteralString
                && !$atomic_type instanceof TNonDecimalIntString
                && !$atomic_type instanceof TClassString
                && !$atomic_type instanceof TTraitString
                && !$atomic_type instanceof TCallableString
            ) {
                $may_hide_int = true;
            }
        }

        return $may_hide_int;
    }

    /**
     * @psalm-pure
     * @psalm-assert-if-true TLiteralString $atomic_type
     */
    private static function isIntArrayKeyString(Atomic $atomic_type): bool
    {
        return $atomic_type instanceof TLiteralString
            && !$atomic_type instanceof TLiteralClassString
            && self::getLiteralArrayKeyInt($atomic_type->value) !== false;
    }

    /**
     * Splits the bound of a template used as an array key into the types PHP casts to ints and the template
     * narrowed to the rest, or null if every value of the template is cast
     *
     * @return array{list<TDecimalIntString|TLiteralString>, ?TTemplateParam}
     * @psalm-pure
     */
    private static function splitTemplateArrayKey(TTemplateParam $template): array
    {
        $cast_types = [];
        $kept_types = [];

        foreach ($template->as->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TDecimalIntString || self::isIntArrayKeyString($atomic_type)) {
                $cast_types[] = $atomic_type;
            } elseif ($atomic_type instanceof TNumericString) {
                $cast_types[] = new TDecimalIntString($atomic_type->from_docblock);
                $kept_types[] = $atomic_type;
            } elseif ($atomic_type instanceof TTemplateParam) {
                [$nested_cast_types, $nested_template] = self::splitTemplateArrayKey($atomic_type);
                $cast_types = [...$cast_types, ...$nested_cast_types];

                if ($nested_template !== null) {
                    $kept_types[] = $nested_template;
                }
            } else {
                $kept_types[] = $atomic_type;
            }
        }

        if ($cast_types === []) {
            return [[], $template];
        }

        return [$cast_types, $kept_types === [] ? null : $template->replaceAs(new Union($kept_types))];
    }

    /**
     * @param non-empty-list<ArrayCreationInfo>|null $shape_creation_infos
     * @return non-empty-list<ArrayCreationInfo>|null
     */
    private static function analyzeUnpackedArrayItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ArrayCreationInfo $array_creation_info,
        ?array $shape_creation_infos,
        PhpParser\Node\ArrayItem $item,
        Codebase $codebase,
    ): ?array {
        if (ExpressionAnalyzer::analyze($statements_analyzer, $item->value, $context) === false) {
            return $shape_creation_infos;
        }

        $unpacked_array_type = $statements_analyzer->node_data->getType($item->value);

        if (!$unpacked_array_type) {
            return $shape_creation_infos;
        }

        $unpacked_array_type = self::getUnpackedType($codebase, $unpacked_array_type);

        $next_shape_creation_infos = self::addUnpackedArrayToShapes(
            $statements_analyzer,
            $array_creation_info,
            $shape_creation_infos,
            $item,
            $unpacked_array_type,
            $codebase,
        );

        // a command is run with its values in order, so those unpacked come after the items before them
        $min_int_key = $array_creation_info->is_command
            && $array_creation_info->int_offset_bounded
            && $array_creation_info->int_key_seen
            && $array_creation_info->int_offset < PHP_INT_MAX
            ? $array_creation_info->int_offset + 1
            : null;
        $has_items_at_unknown_keys = self::handleUnpackedArray(
            $statements_analyzer,
            $array_creation_info,
            $item,
            $unpacked_array_type,
            $codebase,
        );

        if ($statements_analyzer->data_flow_graph) {
            $array_creation_info->unpacked_nodes[] = [
                DataFlowNode::getForAssignment(
                    // a literal analyzed more than once, as in a `finally`, has a node for each lowest key
                    $min_int_key !== null ? 'array[' . DataFlowGraph::getIntKeyFrom($min_int_key) . ']' : 'array',
                    new CodeLocation($statements_analyzer, $item->value),
                ),
                $unpacked_array_type->parent_nodes,
                $has_items_at_unknown_keys,
                $min_int_key,
            ];
        }

        return $next_shape_creation_infos;
    }

    /**
     * Taking a reference to a variable creates it as null where it isn't defined
     */
    private static function defineReferencedVariable(Context $context, string $var_id): void
    {
        $type = $context->vars_in_scope[$var_id] ?? null;

        if ($type === null) {
            $context->vars_in_scope[$var_id] = isset($context->vars_possibly_in_scope[$var_id])
                ? Type::getMixed()
                : Type::getNull();
        } elseif ($type->possibly_undefined || $type->possibly_undefined_from_try) {
            $context->vars_in_scope[$var_id] = $context->check_variables
                ? Type::combineUnionTypes($type->setPossiblyUndefined(false, false), Type::getNull())
                // extract() or the including scope may have defined it
                : Type::getMixed()->setParentNodes($type->parent_nodes);
        }
    }

    /**
     * @param non-empty-list<ArrayCreationInfo>|null $shape_creation_infos
     */
    private static function analyzeArrayItem(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ArrayCreationInfo $array_creation_info,
        ?array $shape_creation_infos,
        PhpParser\Node\ArrayItem $item,
        Codebase $codebase,
    ): void {
        $item_key_info = self::analyzeItemKey($statements_analyzer, $context, $array_creation_info, $item);

        if ($item_key_info === null) {
            return;
        }

        [$item_key_type, $key_type, $item_key_value, $key_is_class_string] = $item_key_info;

        $explicit_key_type = $key_type;
        $explicit_key_value = $item_key_value;

        $item_key = self::addItemKey(
            $statements_analyzer,
            $array_creation_info,
            $item,
            $key_type,
            $item_key_value,
            $key_is_class_string,
            $codebase,
        );

        if ($item_key === null) {
            return;
        }

        [$item_key_value, $key_type, $item_is_list_item] = $item_key;

        if ($item->byRef && $item->value instanceof PhpParser\Node\Expr\PropertyFetch) {
            $item->value->setAttribute(InstancePropertyFetchAnalyzer::REFERENCE_TO_NULL_ATTRIBUTE, true);
        }

        if (ExpressionAnalyzer::analyze($statements_analyzer, $item->value, $context) === false) {
            return;
        }

        if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            if ($item_value_type = $statements_analyzer->node_data->getType($item->value)) {
                if ($item_value_type->parent_nodes) {
                    $key_path_suffix = $item_key_value !== null && $item_key_type?->isFromTypeVariable() !== true
                        ? '-\'' . $item_key_value . '\''
                        : ArrayFetchAnalyzer::getKeyPrefixPathSuffix($statements_analyzer, $item->key) ?? '';

                    // without an explicit key, a ranged key comes from the offset after an unpack
                    if ($key_path_suffix === ''
                        && $item->key === null
                        && $array_creation_info->is_command
                        && $key_type->isSingleAtomic()
                        && ($single_key_type = $key_type->getSingleAtomic()) instanceof TIntRange
                        && $single_key_type->min_bound !== null
                    ) {
                        $key_path_suffix = '-' . DataFlowGraph::getIntKeyFrom($single_key_type->min_bound);
                    }

                    self::addItemPaths(
                        $statements_analyzer,
                        $context,
                        $array_creation_info,
                        $graph,
                        $item,
                        $item_value_type,
                        'array' . ($key_path_suffix !== '' ? '[' . substr($key_path_suffix, 1) . ']' : ''),
                        'arrayvalue-assignment' . $key_path_suffix,
                        NosqlEqualityOperand::getRemovedTaints($statements_analyzer, $item),
                    );
                }

                if ($item_key_type
                    && $item_key_type->parent_nodes
                    && ($item_key_value === null || $item_key_type->isFromTypeVariable())
                ) {
                    self::addItemPaths(
                        $statements_analyzer,
                        $context,
                        $array_creation_info,
                        $graph,
                        $item,
                        $item_key_type,
                        'array',
                        'arraykey-assignment',
                    );
                }
            }
        }

        if ($item->byRef) {
            AssignmentAnalyzer::checkConstantObjectWrite($statements_analyzer, $item->value);
            AssignmentAnalyzer::checkGlobalsWrite($statements_analyzer, $item->value);
            PropertyWrites::record($statements_analyzer, $context, $item->value);

            if ($item->value instanceof PhpParser\Node\Expr\PropertyFetch) {
                ArgumentsAnalyzer::handleByRefPropertyFetch($statements_analyzer, $context, $item->value);
            }

            $var_id = ExpressionIdentifier::getExtendedVarId(
                $item->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($var_id) {
                if ($array_creation_info->is_read_only_ref_array) {
                    if ($item->value instanceof PhpParser\Node\Expr\Variable) {
                        self::defineReferencedVariable($context, $var_id);
                    }
                } else {
                    if (isset($context->vars_in_scope[$var_id])) {
                        $context->removeDescendents(
                            $var_id,
                            $context->vars_in_scope[$var_id],
                            null,
                            $statements_analyzer,
                        );
                    }

                    $context->vars_in_scope[$var_id] = Type::getMixed();

                    if ($item->value instanceof PhpParser\Node\Expr\Variable) {
                        AssignmentAnalyzer::markReadThroughReference($statements_analyzer, $context, $var_id);
                    }
                }
            }
        }

        $item_value_type = $statements_analyzer->node_data->getType($item->value) ?? Type::getMixed();

        self::addItemValue(
            $statements_analyzer,
            $array_creation_info,
            $item,
            $item_key_value,
            $key_type,
            $item_is_list_item,
            $item_value_type,
            $codebase,
        );

        if ($shape_creation_infos !== null) {
            self::addItemToShapes(
                $statements_analyzer,
                $shape_creation_infos,
                $item,
                $explicit_key_type,
                $explicit_key_value,
                $key_is_class_string,
                $item_value_type,
                $codebase,
            );
        }
    }

    /**
     * Makes the value or the key of an item, of type $type, flow into the array
     *
     * @param int $removed_input_taints the taints the item loses, whatever its type
     */
    private static function addItemPaths(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ArrayCreationInfo $array_creation_info,
        DataFlowGraph $graph,
        PhpParser\Node\ArrayItem $item,
        Union $type,
        string $label,
        string $path_type,
        int $removed_input_taints = 0,
    ): void {
        $item_node = DataFlowNode::getForAssignment($label, new CodeLocation($statements_analyzer, $item));
        $graph->addNode($item_node);

        $added_taints = 0;
        $removed_taints = 0;
        if ($type->allSpecificLiterals() && !$type->isFromTypeVariable()) {
            // literals carry no taint
            $removed_taints = TaintKind::ALL;
        } elseif ($taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($item, $context);

            $taints = $added_taints & ~$removed_taints;
            if ($taints !== 0) {
                $taint_flow_graph->addSource($item_node->setTaints($taints));
            }

            // what an item holds can't carry the taints its type can't (see Union::getTaintsToRemove())
            $removed_taints |= $removed_input_taints
                | $type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints());
        }

        foreach ($type->parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $item_node, $path_type, $added_taints, $removed_taints);
        }

        // `+=` would copy the nodes of all the items before this one
        $array_creation_info->parent_taint_nodes[$item_node->id] ??= $item_node;
    }

    /**
     * Analyses the key of an item that isn't unpacked
     *
     * @return array{?Union, ?Union, int|string|null, bool}|null the type of the key expression, the type of
     *     the key once cast (null when the item has no key), its literal value, whether it is a class-string literal;
     *     null when the key can't be analysed
     */
    private static function analyzeItemKey(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $item,
    ): ?array {
        $item_key_value = null;
        $item_key_type = null;
        $key_type = null;
        $key_is_class_string = false;

        if ($item->key) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;
            if (ExpressionAnalyzer::analyze($statements_analyzer, $item->key, $context) === false) {
                $context->inside_general_use = $was_inside_general_use;

                return null;
            }
            $context->inside_general_use = $was_inside_general_use;

            if ($item_key_type = $statements_analyzer->node_data->getType($item->key)) {
                $key_type = $item_key_type;

                if ($item_key_type->isFromTypeVariable()) {
                    $array_creation_info->has_key_from_type_variable = true;
                }

                // null is what a nullable type that is asked to be ignored (e.g. a return type) doesn't have
                if ($key_type->ignore_nullable_issues && $key_type->isNullable() && !$key_type->isNull()) {
                    $key_type_without_null = $key_type->getBuilder();
                    $key_type_without_null->removeType('null');
                    $key_type = $key_type_without_null->freeze();
                }

                // likewise for the false of file_get_contents()
                if ($key_type->ignore_falsable_issues && $key_type->isFalsable() && !$key_type->isFalse()) {
                    $key_type_without_false = $key_type->getBuilder();
                    $key_type_without_false->removeType('false');
                    $key_type = $key_type_without_false->freeze();
                }

                if ($key_type->isNull()) {
                    $key_type = Type::getString('');
                }

                $key_type = self::castArrayKeyType($key_type);

                if ($item->key instanceof PhpParser\Node\Scalar\String_
                    && self::getLiteralArrayKeyInt($item->key->value) !== false
                ) {
                    $key_type = Type::getInt(false, (int) $item->key->value);
                }

                if ($key_type->isSingleStringLiteral()) {
                    $item_key_literal_type = $key_type->getSingleStringLiteral();
                    $item_key_value = $item_key_literal_type->value;
                    $key_is_class_string = $item_key_literal_type instanceof TLiteralClassString;
                } elseif ($key_type->isSingleIntLiteral()) {
                    $item_key_value = $key_type->getSingleIntLiteral()->value;
                }
            } else {
                $key_type = Type::getArrayKey();
            }
        }

        return [$item_key_type, $key_type, $item_key_value, $key_is_class_string];
    }

    /**
     * The type `...` unpacks: a template is as iterable as its bound
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getUnpackedType(Codebase $codebase, Union $type): Union
    {
        if (!$type->hasTemplate()) {
            return $type;
        }

        $unpacked_types = [];
        $atomic_types = $type->getAtomicTypes();

        while ($atomic_type = array_shift($atomic_types)) {
            if ($atomic_type instanceof TTemplateParam) {
                array_unshift($atomic_types, ...CastAnalyzer::getTemplateBoundAtomics($atomic_type));
            } else {
                $unpacked_types[] = $atomic_type;
            }
        }

        return $unpacked_types === []
            ? $type
            : $type->setTypes(TypeCombiner::combine($unpacked_types, $codebase)->getAtomicTypes());
    }

    /**
     * Adds an unpacked array to the arrays built with each shape kept apart in the arrays unpacked, once it or an
     * array unpacked before has such shapes
     *
     * @param non-empty-list<ArrayCreationInfo>|null $shape_creation_infos
     * @return non-empty-list<ArrayCreationInfo>|null
     */
    private static function addUnpackedArrayToShapes(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        ?array $shape_creation_infos,
        PhpParser\Node\ArrayItem $item,
        Union $unpacked_array_type,
        Codebase $codebase,
    ): ?array {
        $unpacked_shape_types = self::getTypePerDisjointShape($unpacked_array_type);
        if (count($unpacked_shape_types) === 1 && $shape_creation_infos === null) {
            return null;
        }

        $previous_creation_infos = $shape_creation_infos ?? [clone $array_creation_info];
        if (count($previous_creation_infos) * count($unpacked_shape_types) > self::MAX_SHAPE_COMBINATIONS) {
            $unpacked_shape_types = [$unpacked_array_type];
        }

        $shape_creation_infos = [];
        $edits_before = IssueBuffer::startDiscardedRecording();
        foreach ($previous_creation_infos as $previous_creation_info) {
            foreach ($unpacked_shape_types as $unpacked_shape_type) {
                $shape_creation_info = clone $previous_creation_info;
                self::handleUnpackedArray(
                    $statements_analyzer,
                    $shape_creation_info,
                    $item,
                    $unpacked_shape_type,
                    $codebase,
                );
                $shape_creation_infos[] = $shape_creation_info;
            }
        }
        IssueBuffer::stopDiscardedRecording($edits_before);

        return $shape_creation_infos;
    }

    /**
     * Adds an item that isn't unpacked to the arrays built with each shape kept apart in the arrays unpacked
     *
     * @param non-empty-list<ArrayCreationInfo> $shape_creation_infos
     */
    private static function addItemToShapes(
        StatementsAnalyzer $statements_analyzer,
        array $shape_creation_infos,
        PhpParser\Node\ArrayItem $item,
        ?Union $key_type,
        int|string|null $item_key_value,
        bool $key_is_class_string,
        Union $item_value_type,
        Codebase $codebase,
    ): void {
        $edits_before = IssueBuffer::startDiscardedRecording();
        foreach ($shape_creation_infos as $shape_creation_info) {
            $shape_item_key = self::addItemKey(
                $statements_analyzer,
                $shape_creation_info,
                $item,
                $key_type,
                $item_key_value,
                $key_is_class_string,
                $codebase,
            );

            if ($shape_item_key === null) {
                continue;
            }

            [$shape_item_key_value, $shape_key_type, $shape_item_is_list_item] = $shape_item_key;
            self::addItemValue(
                $statements_analyzer,
                $shape_creation_info,
                $item,
                $shape_item_key_value,
                $shape_key_type,
                $shape_item_is_list_item,
                $item_value_type,
                $codebase,
            );
        }
        IssueBuffer::stopDiscardedRecording($edits_before);
    }

    /**
     * Adds the key of an item that isn't unpacked: $key_type is null for an item without a key, appended to the array
     *
     * @return array{int|string|null, Union, bool}|null the key, its type and whether the item is a list item, or null
     *     when it can't be added
     */
    private static function addItemKey(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $item,
        ?Union $key_type,
        int|string|null $item_key_value,
        bool $key_is_class_string,
        Codebase $codebase,
    ): ?array {
        $array_creation_info->can_be_empty = false;

        if ($key_type !== null) {
            if (is_string($item_key_value) && $key_is_class_string) {
                $array_creation_info->class_strings[$item_key_value] = true;
            }

            $negative_keys_count = $codebase->analysis_php_version_id >= 8_00_00;
            $item_is_list_item = is_int($item_key_value)
                && $array_creation_info->addExplicitIntKey($item_key_value, $negative_keys_count);

            if ($item_key_value === null) {
                $array_creation_info->addUnknownKey($codebase, $key_type, $negative_keys_count);
            }

            return [$item_key_value, $key_type, $item_is_list_item];
        }

        if ($array_creation_info->int_offset === PHP_INT_MAX) {
            IssueBuffer::maybeAdd(
                new InvalidArrayOffset(
                    'Cannot add an item with an offset beyond PHP_INT_MAX',
                    new CodeLocation($statements_analyzer, $item),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
            return null;
        }

        $array_creation_info->int_key_seen = true;

        if ($array_creation_info->int_offset_known) {
            $item_key_value = ++$array_creation_info->int_offset;
            $key_atomic_type = new TLiteralInt($item_key_value);
        } else {
            // appended after an unpacked array of unknown length or a key of unknown value, so at an unknown index
            $item_key_value = null;
            $key_atomic_type = $array_creation_info->getAppendedIntKeyType();
        }

        return [$item_key_value, new Union([$key_atomic_type]), true];
    }

    private static function addItemValue(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $item,
        int|string|null $item_key_value,
        Union $key_type,
        bool $item_is_list_item,
        Union $item_value_type,
        Codebase $codebase,
    ): void {
        $array_creation_info->all_list = $array_creation_info->all_list && $item_is_list_item;

        if ($item_key_value !== null) {
            if (isset($array_creation_info->array_keys[$item_key_value])) {
                IssueBuffer::maybeAdd(
                    new DuplicateArrayKey(
                        'Key \'' . $item_key_value . '\' already exists on array',
                        new CodeLocation($statements_analyzer, $item),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $array_creation_info->array_keys[$item_key_value] = true;

            if (isset($array_creation_info->property_types[$item_key_value])
                || count($array_creation_info->property_types) <= $codebase->config->max_shaped_array_size
            ) {
                $array_creation_info->property_types[$item_key_value] = $item_value_type;

                return;
            }

            if ($array_creation_info->can_create_objectlike) {
                Perf\Collector::cap('shaped_array.size');
            }
        }

        // a key of unknown value may be one of the known keys, and overwrite its value
        if ($item_key_value === null && !$item_is_list_item) {
            foreach ($array_creation_info->property_types as $known_key => $known_value) {
                if (self::mayBeKey($codebase, $array_creation_info, $known_key, $key_type)) {
                    $array_creation_info->property_types[$known_key] = Type::combineUnionTypes(
                        $known_value,
                        $item_value_type,
                        $codebase,
                    );
                }
            }
        }

        $array_creation_info->can_create_objectlike = false;
        $array_creation_info->written_item_key_types[] = $key_type;
        $array_creation_info->addItemsAtUnknownKeys($key_type, $item_value_type);
    }

    /**
     * Whether a key of type $key_type may be $key, which a numeric string is cast to
     */
    private static function mayBeKey(
        Codebase $codebase,
        ArrayCreationInfo $array_creation_info,
        int|string $key,
        Union $key_type,
    ): bool {
        if (is_int($key)) {
            return UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getInt(false, $key), $key_type)
                || UnionTypeComparator::canExpressionTypesBeIdentical(
                    $codebase,
                    Type::getString((string) $key),
                    $key_type,
                );
        }

        return UnionTypeComparator::canExpressionTypesBeIdentical(
            $codebase,
            new Union([
                isset($array_creation_info->class_strings[$key])
                    ? new TLiteralClassString($key)
                    : Type::getAtomicStringFromLiteral($key),
            ]),
            $key_type,
        );
    }

    /**
     * The type of the array created, of atomic type $array_type.
     */
    private static function getArrayType(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        TArray|TKeyedArray $array_type,
    ): Union {
        $parent_nodes = $array_creation_info->parent_taint_nodes;

        if ($array_creation_info->has_key_from_type_variable) {
            $array_type = $array_type->setFromTypeVariable(true);
        }

        if ($array_creation_info->unpacked_nodes
            && ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed())
        ) {
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
            $type = new Union([$array_type]);

            foreach ($array_creation_info->unpacked_nodes as [
                $unpacked_node,
                $unpacked_parent_nodes,
                $unknown_keys,
                $min_int_key,
            ]) {
                $location = $unpacked_node->code_location;

                if (!$location) {
                    continue;
                }

                // The unpacked items keep their taint under the keys they end up at, if they have parent
                // nodes of their own. The paths from the array unpacked take its values at any key, so
                // they only carry the taint it has when they don't, or when some of its items are not
                // at a key of their own.
                $has_item_paths = $taint_flow_graph?->addPathsFromNestedParentNodes(
                    $unpacked_node,
                    $type,
                    $location,
                ) ?? false;

                if ($unpacked_parent_nodes) {
                    $removed_taints = $has_item_paths && !$unknown_keys ? TaintKind::ALL : 0;

                    $value_node = DataFlowNode::getForAssignment('unpacked-value', $location);
                    $key_node = DataFlowNode::getForAssignment('unpacked-key', $location);

                    $graph->addNode($value_node);
                    $graph->addNode($key_node);

                    foreach ($unpacked_parent_nodes as $unpacked_parent_node) {
                        $graph->addPath($unpacked_parent_node, $value_node, 'arrayvalue-fetch', 0, $removed_taints);
                        $graph->addPath($unpacked_parent_node, $key_node, 'arraykey-fetch', 0, $removed_taints);
                    }

                    $assignment_path_type = $min_int_key !== null
                        ? 'arrayvalue-assignment-' . DataFlowGraph::getIntKeyFrom($min_int_key)
                        : 'arrayvalue-assignment';

                    $graph->addPath($value_node, $unpacked_node, $assignment_path_type);
                    $graph->addPath($key_node, $unpacked_node, 'arraykey-assignment');
                } elseif (!$has_item_paths) {
                    continue;
                }

                $graph->addNode($unpacked_node);
                $parent_nodes[$unpacked_node->id] = $unpacked_node;
            }
        }

        return new Union([$array_type], ['parent_nodes' => $parent_nodes]);
    }

    private static function handleUnpackedArray(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $item,
        Union $unpacked_array_type,
        Codebase $codebase,
    ): bool {
        $all_non_empty = true;
        $string_key_reported = false;
        $has_items_at_unknown_keys = false;

        // a callable is unpacked as the array it may be: its string and its object are the invalid parts
        $unpacked_atomic_types = AtomicParts::splitCallables(array_values($unpacked_array_type->getAtomicTypes()));
        $iterable_part_count = count(array_filter(
            $unpacked_atomic_types,
            static fn(Atomic $atomic): bool => $atomic->isIterable($codebase),
        ));

        foreach ($unpacked_atomic_types as $unpacked_atomic_type) {
            $unpacked_shape_properties = null;
            if ($unpacked_atomic_type instanceof TKeyedArray) {
                [$shape_int_offsets_unknown, $combined_int_value] = $array_creation_info->int_offset_known
                    ? self::getUnpackedShapeIntKeyInfo($unpacked_atomic_type, $codebase)
                    : [false, null];

                foreach ($unpacked_atomic_type->properties as $key => $property_value) {
                    // what is unpacked may be another array or Traversable, without the item
                    if ($iterable_part_count > 1) {
                        $property_value = $property_value->setPossiblyUndefined(true);
                    }

                    if (is_string($key)) {
                        if ($codebase->analysis_php_version_id <= 8_00_00) {
                            if (!$string_key_reported) {
                                IssueBuffer::maybeAdd(
                                    new DuplicateArrayKey(
                                        'String keys are not supported in unpacked arrays',
                                        new CodeLocation($statements_analyzer, $item->value),
                                    ),
                                    $statements_analyzer->getSuppressedIssues(),
                                );
                                $string_key_reported = true;
                            }

                            // before PHP 8.1 a string key throws: a spread that completes gives integer keys only
                            continue;
                        }

                        $array_creation_info->all_list = false;

                        if (isset($unpacked_atomic_type->class_strings[$key])) {
                            $array_creation_info->class_strings[$key] = true;
                        }

                        if ($property_value->possibly_undefined) {
                            // a string key keeps its place: it is either what the unpacked array holds under it, or
                            // what the array had before (a list renumbers its keys, so their places are unknown);
                            // not in array_keys, as a later item setting the key is no duplicate of a maybe missing one
                            $previous_value = $array_creation_info->property_types[$key] ?? null;

                            // or an item added before at a key that isn't known
                            if ($previous_value === null) {
                                foreach ($array_creation_info->items_at_unknown_keys as [$item_key_type, $item_type]) {
                                    if (self::mayBeKey($codebase, $array_creation_info, $key, $item_key_type)) {
                                        $property_value = Type::combineUnionTypes(
                                            $property_value,
                                            $item_type,
                                            $codebase,
                                        )->setPossiblyUndefined(true);
                                    }
                                }
                            }

                            $array_creation_info->property_types[$key] = $previous_value === null
                                ? $property_value
                                : Type::combineUnionTypes(
                                    $previous_value,
                                    $property_value->setPossiblyUndefined(false),
                                    $codebase,
                                )->setPossiblyUndefined($previous_value->possibly_undefined);

                            continue;
                        }

                        $new_offset = $key;
                    } else {
                        if ($array_creation_info->int_offset === PHP_INT_MAX) {
                            IssueBuffer::maybeAdd(
                                new InvalidArrayOffset(
                                    'Cannot add an item with an offset beyond PHP_INT_MAX',
                                    new CodeLocation($statements_analyzer, $item->value),
                                ),
                                $statements_analyzer->getSuppressedIssues(),
                            );
                            continue 2;
                        }
                        if (!$array_creation_info->int_offset_known
                            || $shape_int_offsets_unknown
                            || $property_value->possibly_undefined
                        ) {
                            // renumbered after an unpacked array of unknown length, from a non-list shape whose
                            // int keys have an unknown order and count, or from an optional int key, so at an
                            // unknown index
                            $array_creation_info->can_create_objectlike = false;
                            $array_creation_info->int_offset_known = false;
                            $array_creation_info->int_key_seen = true;
                            $array_creation_info->item_key_atomic_types[] =
                                $array_creation_info->getAppendedIntKeyType();
                            $array_creation_info->addItemValueTypes($property_value);
                            $has_items_at_unknown_keys = true;
                            continue;
                        }
                        $array_creation_info->int_key_seen = true;
                        $new_offset = ++$array_creation_info->int_offset;
                        if ($combined_int_value !== null) {
                            $property_value = $combined_int_value;
                            $has_items_at_unknown_keys = true;
                        }
                    }

                    $array_creation_info->array_keys[$new_offset] = true;
                    $array_creation_info->property_types[$new_offset] = $property_value;
                }

                if (!$unpacked_atomic_type->isNonEmpty()) {
                    $all_non_empty = false;
                }

                if (!$unpacked_atomic_type->fallback_params) {
                    continue;
                }

                $unpacked_shape_properties = $unpacked_atomic_type->properties;
                $unpacked_atomic_type = new TArray($unpacked_atomic_type->fallback_params);
            } elseif (!$unpacked_atomic_type instanceof TNonEmptyArray) {
                $all_non_empty = false;
            }

            if (!$unpacked_atomic_type->isIterable($codebase)) {
                if ($unpacked_atomic_type instanceof TNever) {
                    ExpressionAnalyzer::reportNoValue(
                        $statements_analyzer,
                        $unpacked_array_type,
                        $item->value,
                        'spread',
                    );
                } else {
                    $type_id = $unpacked_array_type->getId();
                    $location = new CodeLocation($statements_analyzer, $item->value);

                    IssueBuffer::maybeAdd(
                        $iterable_part_count !== 0
                            ? new PossiblyInvalidOperand(
                                "Cannot use spread operator on possibly non-iterable type $type_id",
                                $location,
                            )
                            : new InvalidOperand("Cannot use spread operator on non-iterable type $type_id", $location),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                // a value whose type rules out a Traversable throws: it overwrites no key and moves no offset
                if (!$unpacked_atomic_type instanceof TMixed
                    && !$unpacked_atomic_type instanceof TObject
                    && !$unpacked_atomic_type instanceof TTemplateParam
                ) {
                    $array_creation_info->can_create_objectlike = false;
                    $array_creation_info->item_key_atomic_types[] = new TArrayKey();
                    $array_creation_info->item_value_atomic_types[] = new TMixed();

                    continue;
                }

                // after an invalid operand, the array still holds what is unpacked, under keys of any type
                $key_type = Type::getArrayKey();
                $value_type = Type::getMixed();
            } else {
                $iterable_type = $unpacked_atomic_type->getIterable($codebase);
                [$key_type, $value_type] = $iterable_type->type_params;

                if ($key_type->isNever()) {
                    continue;
                }

                if (!UnionTypeComparator::isContainedBy($codebase, $key_type, Type::getArrayKey())) {
                    IssueBuffer::maybeAdd(
                        new InvalidOperand(
                            "Cannot use spread operator on iterable with key type " . $key_type->getId(),
                            new CodeLocation($statements_analyzer, $item->value),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    // a key of another type throws: a spread that completes gives the keys PHP accepts only
                    $array_key_types = [];
                    foreach ($key_type->getAtomicTypes() as $key_atomic_type) {
                        if ($key_atomic_type instanceof TInt
                            || $key_atomic_type instanceof TString
                            || $key_atomic_type instanceof TArrayKey
                        ) {
                            $array_key_types[] = $key_atomic_type;
                        } elseif ($key_atomic_type instanceof TMixed
                            || $key_atomic_type instanceof TScalar
                            || $key_atomic_type instanceof TTemplateParam
                        ) {
                            $array_key_types[] = new TArrayKey();
                        }
                    }

                    if ($array_key_types === []) {
                        continue;
                    }

                    $key_type = TypeCombiner::combine($array_key_types, $codebase);

                    $string_key_reported = true;
                }

                if ($key_type->hasString() && $codebase->analysis_php_version_id <= 8_00_00) {
                    if (!$string_key_reported) {
                        IssueBuffer::maybeAdd(
                            new DuplicateArrayKey(
                                'String keys are not supported in unpacked arrays',
                                new CodeLocation($statements_analyzer, $item->value),
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                        $string_key_reported = true;
                    }

                    // before PHP 8.1 a string key throws: a spread that completes gives integer keys only
                    $int_key_types = [];
                    foreach ($key_type->getAtomicTypes() as $key_atomic_type) {
                        if ($key_atomic_type instanceof TArrayKey) {
                            $int_key_types[] = new TInt();
                        } elseif ($key_atomic_type instanceof TInt) {
                            $int_key_types[] = $key_atomic_type;
                        }
                    }

                    if ($int_key_types === []) {
                        continue;
                    }

                    $key_type = new Union($int_key_types);
                }
            }

            $has_items_at_unknown_keys = true;

            $array_creation_info->can_create_objectlike = false;

            if ($key_type->hasString()) {
                $array_creation_info->all_list = false;
            }

            // the integer keys of the items unpacked are renumbered, and how many there are is unknown
            if (!$key_type->isString()) {
                $array_creation_info->int_offset_known = false;
                $array_creation_info->int_key_seen = true;
            }

            // Unpacked array might overwrite known properties, so values are merged when the keys intersect.
            // Only string keys can be overwritten: unpacked integer keys are renumbered past the known ones.
            foreach ($array_creation_info->property_types as $prop_key_val => $prop_val) {
                if (is_int($prop_key_val) || isset($unpacked_shape_properties[$prop_key_val])) {
                    continue;
                }
                if (self::mayBeKey($codebase, $array_creation_info, $prop_key_val, $key_type)) {
                    $array_creation_info->property_types[$prop_key_val] = Type::combineUnionTypes(
                        $prop_val,
                        $value_type,
                        $codebase,
                    );
                }
            }

            $array_creation_info->addItemsAtUnknownKeys(
                self::getRenumberedKeyType($key_type, $array_creation_info->getAppendedIntKeyType()),
                $value_type,
            );
        }

        if ($all_non_empty) {
            $array_creation_info->can_be_empty = false;
        }

        return $has_items_at_unknown_keys;
    }

    /**
     * Describes how the int keys of an unpacked shape map to offsets:
     * - `[true, null]` when the shape is not a list and has an int-capable rest or an optional int key, so neither
     *   order nor count is known
     * - `[false, $combined]` when the shape is not a list and has several required int keys with no int-capable rest,
     *   so their count is known while their order is not
     * - `[false, null]` otherwise (a list, or at most one required int key with no int-capable rest)
     *
     * @return array{bool, ?Union}
     * @psalm-external-mutation-free
     */
    public static function getUnpackedShapeIntKeyInfo(TKeyedArray $shape, ?Codebase $codebase = null): array
    {
        if ($shape->is_list) {
            return [false, null];
        }

        if ($shape->fallback_params !== null
            && self::canHoldAnInt($shape->fallback_params[0])
        ) {
            return [true, null];
        }

        $first_int_value = null;
        $combined_int_value = null;

        foreach ($shape->properties as $key => $property_value) {
            if (is_string($key)) {
                continue;
            }

            if ($property_value->possibly_undefined) {
                return [true, null];
            }

            if ($first_int_value === null) {
                $first_int_value = $property_value;
            } else {
                $combined_int_value = Type::combineUnionTypes(
                    $combined_int_value ?? $first_int_value,
                    $property_value,
                    $codebase,
                );
            }
        }

        return [false, $combined_int_value];
    }

    /**
     * @psalm-pure
     */
    public static function hasSeveralIntKeys(TKeyedArray $shape): bool
    {
        $has_int_key = false;
        foreach ($shape->properties as $key => $_) {
            if (is_string($key)) {
                continue;
            }

            if ($has_int_key) {
                return true;
            }

            $has_int_key = true;
        }

        return false;
    }

    /**
     * The type of the keys of an array once unpacked or merged: PHP renumbers the int keys
     *
     * @param TInt $appended_key_type the type of the new int keys
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getRenumberedKeyType(Union $key_type, TInt $appended_key_type): Union
    {
        $atomic_types = [];
        $renumbered = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TInt && $atomic_type::class !== TInt::class) {
                $atomic_type = $appended_key_type;
                $renumbered = true;
            }

            $atomic_types[] = $atomic_type;
        }

        return $renumbered ? TypeCombiner::combine($atomic_types) : $key_type;
    }

    /**
     * Whether a key type can hold an int, which makes the int keys of an unpacked or merged array shift later offsets
     *
     * @psalm-pure
     */
    public static function canHoldAnInt(Union $key_type): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TString && !$atomic_type instanceof TNever) {
                return true;
            }
        }

        return false;
    }
}

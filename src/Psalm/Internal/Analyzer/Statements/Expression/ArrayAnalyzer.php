<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\DataFlowGraph;
use Psalm\Internal\Codebase\NosqlEqualityOperand;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\DuplicateArrayKey;
use Psalm\Issue\InvalidArrayOffset;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\MixedArrayOffset;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_map;
use function array_push;
use function array_shift;
use function array_unshift;
use function count;
use function filter_var;
use function is_int;
use function is_string;
use function min;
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

    /** Unpacked shape property or nested container carries taint parent nodes */
    private const UNPACKED_NESTED_PARENT_NODES = 1;

    /** Unpacked item has integer keys renumbered to unknown offsets */
    private const UNPACKED_REINDEXED_INT_KEYS = 2;

    /** Unpacked non-list shape has integer keys renumbered to unknown offsets */
    private const UNPACKED_NON_LIST_REINDEXED_INT_KEYS = 4;

    /** Unpacked iterable or fallback may contribute unknown string keys */
    private const UNPACKED_UNKNOWN_STRING_KEYS = 8;

    /** Unpacked keyed array has known string-keyed properties */
    private const UNPACKED_KNOWN_STRING_KEYS = 16;

    /** Unpacked keyed array placed integer-keyed properties into known offsets */
    private const UNPACKED_INT_KEYS = 32;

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

        $codebase = $statements_analyzer->getCodebase();

        $array_creation_info = new ArrayCreationInfo();

        // the array built with each shape kept apart in the arrays unpacked, once one has such shapes
        $shape_creation_infos = null;

        foreach ($stmt->items as $item) {
            if ($item->unpack) {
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

        $shape_array_type = $shape_creation_infos !== null
            ? self::getShapeArrayType($statements_analyzer, $shape_creation_infos, $stmt, $codebase)
            : null;
        if ($shape_array_type !== null) {
            $array_type = $shape_array_type;
        }

        $statements_analyzer->node_data->setType(
            $stmt,
            $array_type instanceof TArray && $array_type->isEmptyArray()
                ? Type::getEmptyArray()
                : self::getArrayType(
                    $statements_analyzer,
                    $array_creation_info,
                    $array_type,
                    $shape_array_type !== null,
                ),
        );

        return true;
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
        IssueBuffer::startRecording();
        $shape_array_types = array_map(
            static fn(ArrayCreationInfo $shape_creation_info): TArray|TKeyedArray => self::getAtomicArrayType(
                $statements_analyzer,
                $shape_creation_info,
                $stmt,
                $codebase,
            ),
            $shape_creation_infos,
        );
        IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();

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
        if (count($array_creation_info->item_key_atomic_types) !== 0) {
            $item_key_type = TypeCombiner::combine(
                $array_creation_info->item_key_atomic_types,
                $codebase,
            );
        } else {
            $item_key_type = null;
        }

        if (count($array_creation_info->item_value_atomic_types) !== 0) {
            $item_value_type = TypeCombiner::combine(
                $array_creation_info->item_value_atomic_types,
                $codebase,
            );
        } else {
            $item_value_type = null;
        }

        if ($item_key_type) {
            $has_bad_types = false;
            $good_types = [];

            foreach ($item_key_type->getAtomicTypes() as $atomic_key_type) {
                if ($atomic_key_type instanceof TMixed) {
                    IssueBuffer::maybeAdd(
                        new MixedArrayOffset(
                            'Cannot create mixed offset – expecting array-key',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    $has_bad_types = true;
                    $good_types[] = new TArrayKey;

                    continue;
                }

                if ($atomic_key_type instanceof TTypeVariable) {
                    // a type variable is a key, constrained from above to array-key
                    $statements_analyzer->type_variable_tracker->addBounds(
                        [],
                        [[$atomic_key_type->name, new TemplateBound(Type::getArrayKey())]],
                        new CodeLocation($statements_analyzer->getSource(), $stmt),
                    );

                    $good_types[] = $atomic_key_type;

                    continue;
                }

                if (!$atomic_key_type instanceof TString
                    && !$atomic_key_type instanceof TInt
                    && !$atomic_key_type instanceof TArrayKey
                    && !$atomic_key_type instanceof TTemplateParam
                    && !$atomic_key_type instanceof TTemplateKeyOf
                    && !(
                        $atomic_key_type instanceof TObjectWithProperties
                        && isset($atomic_key_type->methods['__tostring'])
                    )
                ) {
                    IssueBuffer::maybeAdd(
                        new InvalidArrayOffset(
                            'Cannot create offset of type ' . $item_key_type->getId() . ', expecting array-key',
                            new CodeLocation($statements_analyzer->getSource(), $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    $has_bad_types = true;

                    if ($atomic_key_type instanceof TNull) {
                        $good_types[] = Type::getAtomicStringFromLiteral('');
                    } else {
                        array_push($good_types, ...ArrayFetchAnalyzer::getOffsetCastTypes($atomic_key_type));
                    }

                    continue;
                }

                $good_types[] = $atomic_key_type;
            }

            // the keys PHP makes of the invalid ones
            if ($has_bad_types && $good_types) {
                $item_key_type = TypeCombiner::combine($good_types, $codebase);
            }
        }

        // if this array looks like an object-like array, let's return that instead
        if (count($array_creation_info->property_types) !== 0) {
            $atomic_type = TKeyedArray::make(
                $array_creation_info->property_types,
                $array_creation_info->class_strings,
                $array_creation_info->can_create_objectlike
                    ? null :
                    [$item_key_type ?? Type::getArrayKey(), $item_value_type ?? Type::getMixed()],
                $array_creation_info->all_list,
            );

            if (!$array_creation_info->can_be_empty && $atomic_type instanceof TKeyedArray) {
                $atomic_type = $atomic_type->setNonEmpty();
            }

            return $atomic_type;
        }

        if ($item_key_type === null && $item_value_type === null) {
            return Type::getEmptyArrayAtomic();
        }

        if ($array_creation_info->all_list) {
            if ($array_creation_info->can_be_empty) {
                $array_type = Type::getListAtomic($item_value_type ?? Type::getMixed());
            } else {
                $array_type = Type::getNonEmptyListAtomic($item_value_type ?? Type::getMixed());
            }

            return $array_type;
        }

        $array_args = [
            $item_key_type && !$item_key_type->hasMixed() ? $item_key_type : Type::getArrayKey(),
            $item_value_type ?? Type::getMixed(),
        ];
        return $array_creation_info->can_be_empty ? new TArray($array_args) : new TNonEmptyArray($array_args);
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

        // an int contains every literal int
        $has_int = false;
        foreach ($input_types as $atomic_type) {
            if ($atomic_type instanceof TNumericString
                || $atomic_type::class === TInt::class
            ) {
                $has_int = true;
            }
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
                $atomic_type = $has_int ? new TInt($atomic_type->from_docblock) : new TLiteralInt(
                    (int) $atomic_type->value,
                    $atomic_type->from_docblock,
                );
                $changed = true;
            }

            $atomic_types[$atomic_type->getKey()] ??= $atomic_type;
        }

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

        [$next_shape_creation_infos, $shape_taint_flags] = self::addUnpackedArrayToShapes(
            $statements_analyzer,
            $array_creation_info,
            $shape_creation_infos,
            $item,
            $unpacked_array_type,
            $codebase,
        );

        $taint_flags = self::handleUnpackedArray(
            $statements_analyzer,
            $array_creation_info,
            $item,
            $unpacked_array_type,
            $codebase,
        );

        if ($statements_analyzer->data_flow_graph) {
            $array_creation_info->unpacked_nodes[] = [
                DataFlowNode::getForAssignment(
                    'array',
                    new CodeLocation($statements_analyzer->getSource(), $item->value),
                ),
                $unpacked_array_type->parent_nodes,
                $taint_flags,
                $shape_taint_flags ?? $taint_flags,
            ];
        }

        return $next_shape_creation_infos;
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

        [$item_key_type, $key_type, $item_key_value, $key_is_int_literal, $key_is_class_string] = $item_key_info;

        $explicit_key_type = $key_type;
        $explicit_key_value = $item_key_value;

        $item_key = self::addItemKey(
            $statements_analyzer,
            $array_creation_info,
            $item,
            $key_type,
            $item_key_value,
            $key_is_int_literal,
            $key_is_class_string,
            $codebase,
        );

        if ($item_key === null) {
            return;
        }

        [$item_key_value, $key_type, $item_is_list_item] = $item_key;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $item->value, $context) === false) {
            return;
        }

        if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

            if ($item_value_type = $statements_analyzer->node_data->getType($item->value)) {
                if ($item_value_type->parent_nodes) {
                    $var_location = new CodeLocation($statements_analyzer->getSource(), $item);

                    $key_path_suffix = $item_key_value !== null && $item_key_type?->isFromTypeVariable() !== true
                        ? '-\'' . $item_key_value . '\''
                        : ArrayFetchAnalyzer::getKeyPrefixPathSuffix($statements_analyzer, $item->key) ?? '';

                    $new_parent_node = DataFlowNode::getForAssignment(
                        'array' . ($key_path_suffix !== '' ? '[' . substr($key_path_suffix, 1) . ']' : ''),
                        $var_location,
                    );

                    $graph->addNode($new_parent_node);

                    $added_taints = 0;
                    $removed_taints = 0;
                    if ($item_value_type->allSpecificLiterals() && !$item_value_type->isFromTypeVariable()) {
                        // literal values carry no taint
                        $removed_taints = TaintKind::ALL;
                    } elseif ($taint_flow_graph) {
                        $event = new AddRemoveTaintsEvent($item, $context, $statements_analyzer, $codebase);

                        $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
                        $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

                        $taints = $added_taints & ~$removed_taints;
                        if ($taints !== 0) {
                            $taint_source = $new_parent_node->setTaints($taints);
                            $taint_flow_graph->addSource($taint_source);
                        }

                        // what an item holds can't carry the taints its type can't (see Union::getTaintsToRemove())
                        $removed_taints |= $item_value_type->getTaintsToRemove($codebase->getInputTaints());
                        $removed_taints |= NosqlEqualityOperand::getRemovedTaints($statements_analyzer, $item);
                    }

                    foreach ($item_value_type->parent_nodes as $parent_node) {
                        $graph->addPath(
                            $parent_node,
                            $new_parent_node,
                            'arrayvalue-assignment' . $key_path_suffix,
                            $added_taints,
                            $removed_taints,
                        );
                    }

                    $array_creation_info->parent_taint_nodes += [$new_parent_node->id => $new_parent_node];
                }

                if ($item_key_type
                    && $item_key_type->parent_nodes
                    && ($item_key_value === null || $item_key_type->isFromTypeVariable())
                ) {
                    $var_location = new CodeLocation($statements_analyzer->getSource(), $item);

                    $new_parent_node = DataFlowNode::getForAssignment(
                        'array',
                        $var_location,
                    );

                    $graph->addNode($new_parent_node);

                    $added_taints = 0;
                    $removed_taints = 0;
                    if ($item_key_type->allSpecificLiterals() && !$item_key_type->isFromTypeVariable()) {
                        // literal keys carry no taint
                        $removed_taints = TaintKind::ALL;
                    } elseif ($taint_flow_graph) {
                        $event = new AddRemoveTaintsEvent($item, $context, $statements_analyzer, $codebase);

                        $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
                        $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

                        $taints = $added_taints & ~$removed_taints;
                        if ($taints !== 0) {
                            $taint_source = $new_parent_node->setTaints($taints);
                            $taint_flow_graph->addSource($taint_source);
                        }

                        $removed_taints |= $item_key_type->getTaintsToRemove($codebase->getInputTaints());
                    }

                    foreach ($item_key_type->parent_nodes as $parent_node) {
                        $graph->addPath(
                            $parent_node,
                            $new_parent_node,
                            'arraykey-assignment',
                            $added_taints,
                            $removed_taints,
                        );
                    }

                    $array_creation_info->parent_taint_nodes += [$new_parent_node->id => $new_parent_node];
                }
            }
        }

        if ($item->byRef) {
            AssignmentAnalyzer::checkConstantObjectWrite($statements_analyzer, $item->value);
            AssignmentAnalyzer::checkGlobalsWrite($statements_analyzer, $item->value);

            if ($item->value instanceof PhpParser\Node\Expr\PropertyFetch) {
                ArgumentsAnalyzer::handleByRefPropertyFetch($statements_analyzer, $context, $item->value);
            }

            $var_id = ExpressionIdentifier::getExtendedVarId(
                $item->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($var_id) {
                if (isset($context->vars_in_scope[$var_id])) {
                    $context->removeDescendents(
                        $var_id,
                        $context->vars_in_scope[$var_id],
                        null,
                        $statements_analyzer,
                    );
                }

                $context->vars_in_scope[$var_id] = Type::getMixed();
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
                $key_is_int_literal,
                $key_is_class_string,
                $item_value_type,
                $codebase,
            );
        }
    }

    /**
     * Analyses the key of an item that isn't unpacked
     *
     * @return array{?Union, ?Union, int|string|null, bool, bool}|null the type of the key expression, the type of
     *     the key once cast (null when the item has no key), its literal value, whether it is an int literal, whether
     *     it is a class-string literal; null when the key can't be analysed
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
        $key_is_int_literal = false;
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
                    $string_to_int = self::getLiteralArrayKeyInt($item_key_literal_type->value);
                    $item_key_value = $string_to_int === false ? $item_key_literal_type->value : $string_to_int;
                    $key_is_class_string = $item_key_literal_type instanceof TLiteralClassString;
                } elseif ($key_type->isSingleIntLiteral()) {
                    $item_key_value = $key_type->getSingleIntLiteral()->value;
                    $key_is_int_literal = true;
                }
            } else {
                $key_type = Type::getArrayKey();
            }
        }

        return [$item_key_type, $key_type, $item_key_value, $key_is_int_literal, $key_is_class_string];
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
     * @return array{non-empty-list<ArrayCreationInfo>|null, ?int}
     */
    private static function addUnpackedArrayToShapes(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        ?array $shape_creation_infos,
        PhpParser\Node\ArrayItem $item,
        Union $unpacked_array_type,
        Codebase $codebase,
    ): array {
        $unpacked_shape_types = self::getTypePerDisjointShape($unpacked_array_type);
        if (count($unpacked_shape_types) === 1 && $shape_creation_infos === null) {
            return [null, null];
        }

        $previous_creation_infos = $shape_creation_infos ?? [clone $array_creation_info];
        if (count($previous_creation_infos) * count($unpacked_shape_types) > self::MAX_SHAPE_COMBINATIONS) {
            $unpacked_shape_types = [$unpacked_array_type];
        }

        $shape_taint_flags = 0;

        $shape_creation_infos = [];
        IssueBuffer::startRecording();
        foreach ($previous_creation_infos as $previous_creation_info) {
            foreach ($unpacked_shape_types as $unpacked_shape_type) {
                $shape_creation_info = clone $previous_creation_info;
                $shape_taint_flags |= self::handleUnpackedArray(
                    $statements_analyzer,
                    $shape_creation_info,
                    $item,
                    $unpacked_shape_type,
                    $codebase,
                );
                $shape_creation_infos[] = $shape_creation_info;
            }
        }
        IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();

        return [$shape_creation_infos, $shape_taint_flags];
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
        bool $key_is_int_literal,
        bool $key_is_class_string,
        Union $item_value_type,
        Codebase $codebase,
    ): void {
        IssueBuffer::startRecording();
        foreach ($shape_creation_infos as $shape_creation_info) {
            $shape_item_key = self::addItemKey(
                $statements_analyzer,
                $shape_creation_info,
                $item,
                $key_type,
                $item_key_value,
                $key_is_int_literal,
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
        IssueBuffer::clearRecordingLevel();
        IssueBuffer::stopRecording();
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
        bool $key_is_int_literal,
        bool $key_is_class_string,
        Codebase $codebase,
    ): ?array {
        $array_creation_info->can_be_empty = false;

        if ($key_type !== null) {
            if (is_string($item_key_value) && $key_is_class_string) {
                $array_creation_info->class_strings[$item_key_value] = true;
            }

            $item_is_list_item = is_int($item_key_value) && $key_is_int_literal
                && $array_creation_info->addExplicitIntKey(
                    $item_key_value,
                    $codebase->analysis_php_version_id >= 8_00_00,
                );

            // a key of unknown value that may be an integer moves the next implicit key to an unknown one
            if ($item_key_value === null
                && (UnionTypeComparator::canExpressionTypesBeIdentical($codebase, Type::getInt(), $key_type)
                    || UnionTypeComparator::canExpressionTypesBeIdentical(
                        $codebase,
                        Type::getNumericString(),
                        $key_type,
                    ))
                && ($min_key = self::getMinIntKey($key_type)) !== false
            ) {
                $array_creation_info->int_offset_known = false;

                $negative_key_counts = !$array_creation_info->int_key_seen
                    && $codebase->analysis_php_version_id >= 8_00_00;

                if ($key_type->isInt()) {
                    // the next implicit key is past this one
                    if ($min_key === null) {
                        $array_creation_info->int_offset_bounded = $array_creation_info->int_offset_bounded
                            && !$negative_key_counts;
                    } elseif ($negative_key_counts
                        || !$array_creation_info->int_offset_bounded
                        || $min_key > $array_creation_info->int_offset
                    ) {
                        $array_creation_info->int_offset = $min_key;
                        $array_creation_info->int_offset_bounded = true;
                    }

                    $array_creation_info->int_key_seen = true;
                } elseif ($negative_key_counts) {
                    // the next implicit key is past this one if it is an integer
                    if ($min_key === null) {
                        $array_creation_info->int_offset_bounded = false;
                    } elseif ($min_key < $array_creation_info->int_offset) {
                        $array_creation_info->int_offset = $min_key;
                    }
                }
            }

            return [$item_key_value, $key_type, $item_is_list_item];
        }

        if ($array_creation_info->int_offset === PHP_INT_MAX) {
            IssueBuffer::maybeAdd(
                new InvalidArrayOffset(
                    'Cannot add an item with an offset beyond PHP_INT_MAX',
                    new CodeLocation($statements_analyzer->getSource(), $item),
                ),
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

        $array_creation_info->item_key_atomic_types[] = $key_atomic_type;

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
                        new CodeLocation($statements_analyzer->getSource(), $item),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            $array_creation_info->array_keys[$item_key_value] = true;

            if (count($array_creation_info->property_types) <= $codebase->config->max_shaped_array_size) {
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
        $array_creation_info->addItemKeyTypes($key_type);
        $array_creation_info->addItemValueTypes($item_value_type);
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
     * The least integer a key of type $key_type may be, null if it has no lower bound, or false if none of its values
     * is an integer key (`'05'|'x'` stays a string)
     *
     * @psalm-pure
     */
    private static function getMinIntKey(Union $key_type): int|false|null
    {
        $min_key = false;

        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt) {
                $int_key = $atomic_type->value;
            } elseif ($atomic_type instanceof TIntRange && $atomic_type->min_bound !== null) {
                $int_key = $atomic_type->min_bound;
            } elseif ($atomic_type instanceof TLiteralString) {
                $int_key = self::getLiteralArrayKeyInt($atomic_type->value);

                if ($int_key === false) {
                    continue;
                }
            } else {
                return null;
            }

            $min_key = $min_key === false ? $int_key : min($min_key, $int_key);
        }

        return $min_key;
    }

    /**
     * The type of the array created, of atomic type $array_type.
     */
    private static function getArrayType(
        StatementsAnalyzer $statements_analyzer,
        ArrayCreationInfo $array_creation_info,
        TArray|TKeyedArray $array_type,
        bool $uses_shape_array_type = false,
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
                $taint_flags,
                $shape_taint_flags,
            ]) {
                $location = $unpacked_node->code_location;

                if (!$location) {
                    continue;
                }

                $item_taint_flags = $uses_shape_array_type ? $shape_taint_flags : $taint_flags;

                // The unpacked items keep their taint under the keys they end up at, if they have parent
                // nodes of their own. The paths from the array unpacked take its values at any key, so
                // they only carry the taint it has when they don't.
                $has_item_paths = ($item_taint_flags & self::UNPACKED_NESTED_PARENT_NODES) !== 0
                    && ($taint_flow_graph?->addPathsFromNestedParentNodes(
                        $unpacked_node,
                        $type,
                        $location,
                    ) ?? false);

                if ($unpacked_parent_nodes) {
                    $forward_string_keys = false;
                    $suppress_unkeyed_value_taints = $has_item_paths;

                    if ($taint_flow_graph !== null) {
                        $has_int_keys = ($item_taint_flags & self::UNPACKED_INT_KEYS) !== 0;
                        $has_reindexed_int_keys = ($item_taint_flags & self::UNPACKED_REINDEXED_INT_KEYS) !== 0;
                        $has_known_string_keys = ($item_taint_flags & self::UNPACKED_KNOWN_STRING_KEYS) !== 0;
                        $has_unknown_string_keys = ($item_taint_flags & self::UNPACKED_UNKNOWN_STRING_KEYS) !== 0;
                        $has_absorbed_disjoint_int_keys = $uses_shape_array_type
                            && $has_int_keys
                            && (($array_type instanceof TKeyedArray
                                    && $array_type->fallback_params !== null
                                    && !$array_type->fallback_params[0]->isString())
                                || ($array_type instanceof TArray && !$array_type->type_params[0]->isString()));
                        $has_absorbed_disjoint_string_keys = $uses_shape_array_type
                            && $has_known_string_keys
                            && (($array_type instanceof TKeyedArray
                                    && $array_type->fallback_params !== null
                                    && !$array_type->fallback_params[0]->isInt())
                                || ($array_type instanceof TArray && !$array_type->type_params[0]->isInt()));

                        $is_non_list_keyed_result = $array_type instanceof TKeyedArray && !$array_type->is_list;
                        $forward_reindexed_int_keys =
                            ($item_taint_flags & self::UNPACKED_NON_LIST_REINDEXED_INT_KEYS) !== 0
                            || ($has_item_paths && ($has_reindexed_int_keys || $has_absorbed_disjoint_int_keys))
                            || (!$has_item_paths
                                && $is_non_list_keyed_result
                                && ($has_reindexed_int_keys || $has_int_keys)
                                && !$has_unknown_string_keys);
                        $forward_sealed_string_only = !$has_item_paths
                            && $is_non_list_keyed_result
                            && !$has_reindexed_int_keys
                            && !$has_int_keys
                            && $has_known_string_keys
                            && !$has_unknown_string_keys;
                        $forward_string_keys = ($forward_reindexed_int_keys
                                && !$has_item_paths
                                && ($has_known_string_keys || $has_unknown_string_keys))
                            || $forward_sealed_string_only
                            || ($has_item_paths
                                && ($has_unknown_string_keys || $has_absorbed_disjoint_string_keys));
                        $suppress_unkeyed_value_taints = $has_item_paths
                            || $forward_reindexed_int_keys
                            || $forward_sealed_string_only;

                        if ($forward_reindexed_int_keys) {
                            $int_value_node = DataFlowNode::getForAssignment('unpacked-int-value', $location);
                            $taint_flow_graph->addNode($int_value_node);

                            foreach ($unpacked_parent_nodes as $unpacked_parent_node) {
                                $taint_flow_graph->addPath(
                                    $unpacked_parent_node,
                                    $int_value_node,
                                    'arrayvalue-fetch-' . DataFlowGraph::INTEGER_KEY,
                                );
                            }

                            $taint_flow_graph->addPath(
                                $int_value_node,
                                $unpacked_node,
                                'arrayvalue-assignment-' . DataFlowGraph::INTEGER_KEY,
                            );
                        }

                        if ($forward_string_keys) {
                            foreach ($unpacked_parent_nodes as $unpacked_parent_node) {
                                $taint_flow_graph->addPath($unpacked_parent_node, $unpacked_node, '=');
                            }
                        }
                    }

                    $removed_value_taints = $suppress_unkeyed_value_taints ? TaintKind::ALL : 0;
                    $removed_key_taints = $has_item_paths || $forward_string_keys ? TaintKind::ALL : 0;

                    $value_node = DataFlowNode::getForAssignment('unpacked-value', $location);
                    $key_node = DataFlowNode::getForAssignment('unpacked-key', $location);

                    $graph->addNode($value_node);
                    $graph->addNode($key_node);

                    foreach ($unpacked_parent_nodes as $unpacked_parent_node) {
                        $graph->addPath(
                            $unpacked_parent_node,
                            $value_node,
                            'arrayvalue-fetch',
                            0,
                            $removed_value_taints,
                        );
                        $graph->addPath(
                            $unpacked_parent_node,
                            $key_node,
                            'arraykey-fetch',
                            0,
                            $removed_key_taints,
                        );
                    }

                    $graph->addPath($value_node, $unpacked_node, 'arrayvalue-assignment');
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
    ): int {
        $all_non_empty = true;
        $track_taints = $statements_analyzer->getTaintFlowGraphWithSuppressed() !== null;
        $taint_flags = 0;
        $string_key_reported = false;

        foreach ($unpacked_array_type->getAtomicTypes() as $unpacked_atomic_type) {
            $unpacked_shape_properties = null;
            $unpacked_shape_is_list = false;
            if ($unpacked_atomic_type instanceof TKeyedArray) {
                [$shape_int_offsets_unknown, $combined_int_value] =
                    self::getUnpackedShapeIntKeyInfo($unpacked_atomic_type, $codebase);

                foreach ($unpacked_atomic_type->properties as $key => $property_value) {
                    if (is_string($key)) {
                        if ($codebase->analysis_php_version_id <= 8_00_00) {
                            if (!$string_key_reported) {
                                IssueBuffer::maybeAdd(
                                    new DuplicateArrayKey(
                                        'String keys are not supported in unpacked arrays',
                                        new CodeLocation($statements_analyzer->getSource(), $item->value),
                                    ),
                                    $statements_analyzer->getSuppressedIssues(),
                                );
                                $string_key_reported = true;
                            }

                            // before PHP 8.1 a string key throws: a spread that completes gives integer keys only
                            continue;
                        }

                        $array_creation_info->all_list = false;
                        $taint_flags |= self::UNPACKED_KNOWN_STRING_KEYS;

                        if ($property_value->possibly_undefined) {
                            // a string key keeps its place: it is either what the unpacked array holds under it, or
                            // what the array had before (a list renumbers its keys, so their places are unknown);
                            // not in array_keys, as a later item setting the key is no duplicate of a maybe missing one
                            $previous_value = $array_creation_info->property_types[$key] ?? null;

                            $array_creation_info->property_types[$key] = $previous_value === null
                                ? $property_value
                                : Type::combineUnionTypes(
                                    $previous_value,
                                    $property_value->setPossiblyUndefined(false),
                                    $codebase,
                                )->setPossiblyUndefined($previous_value->possibly_undefined);
                            if ($track_taints
                                && ($taint_flags & self::UNPACKED_NESTED_PARENT_NODES) === 0
                                && self::hasParentNodes($property_value)
                            ) {
                                $taint_flags |= self::UNPACKED_NESTED_PARENT_NODES;
                            }

                            continue;
                        }

                        $new_offset = $key;
                    } else {
                        if ($array_creation_info->int_offset === PHP_INT_MAX) {
                            IssueBuffer::maybeAdd(
                                new InvalidArrayOffset(
                                    'Cannot add an item with an offset beyond PHP_INT_MAX',
                                    new CodeLocation($statements_analyzer->getSource(), $item->value),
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
                            $array_creation_info->addItemValueTypes($property_value->setPossiblyUndefined(false));
                            $taint_flags |= $unpacked_atomic_type->is_list
                                ? self::UNPACKED_REINDEXED_INT_KEYS
                                : self::UNPACKED_REINDEXED_INT_KEYS | self::UNPACKED_NON_LIST_REINDEXED_INT_KEYS;
                            if ($track_taints
                                && ($taint_flags & self::UNPACKED_NESTED_PARENT_NODES) === 0
                                && self::hasNestedParentNodes($property_value)
                            ) {
                                $taint_flags |= self::UNPACKED_NESTED_PARENT_NODES;
                            }
                            continue;
                        }
                        $array_creation_info->int_key_seen = true;
                        $new_offset = ++$array_creation_info->int_offset;
                        $property_value = $combined_int_value ?? $property_value;
                        $taint_flags |= self::UNPACKED_INT_KEYS;
                    }

                    $array_creation_info->array_keys[$new_offset] = true;
                    $array_creation_info->property_types[$new_offset] = $property_value;
                    if ($track_taints
                        && ($taint_flags & self::UNPACKED_NESTED_PARENT_NODES) === 0
                        && self::hasParentNodes($property_value)
                    ) {
                        $taint_flags |= self::UNPACKED_NESTED_PARENT_NODES;
                    }
                }

                if (!$unpacked_atomic_type->isNonEmpty()) {
                    $all_non_empty = false;
                }

                if (!$unpacked_atomic_type->fallback_params) {
                    continue;
                }

                $unpacked_shape_properties = $unpacked_atomic_type->properties;
                $unpacked_shape_is_list = $unpacked_atomic_type->is_list;
                $unpacked_atomic_type = new TArray($unpacked_atomic_type->fallback_params);
            } elseif (!$unpacked_atomic_type instanceof TNonEmptyArray) {
                $all_non_empty = false;
            }

            $codebase = $statements_analyzer->getCodebase();

            if (!$unpacked_atomic_type->isIterable($codebase)) {
                IssueBuffer::maybeAdd(
                    new InvalidOperand(
                        "Cannot use spread operator on non-iterable type {$unpacked_array_type->getId()}",
                        new CodeLocation($statements_analyzer->getSource(), $item->value),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                // a value whose type rules out a Traversable throws: it overwrites no key and moves no offset
                if (!$unpacked_atomic_type instanceof TMixed
                    && !$unpacked_atomic_type instanceof TObject
                    && !$unpacked_atomic_type instanceof TTemplateParam
                ) {
                    $array_creation_info->can_create_objectlike = false;
                    $array_creation_info->item_key_atomic_types[] = new TArrayKey();
                    $array_creation_info->item_value_atomic_types[] = new TMixed();
                    $taint_flags |= self::UNPACKED_REINDEXED_INT_KEYS | self::UNPACKED_UNKNOWN_STRING_KEYS;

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
                            new CodeLocation($statements_analyzer->getSource(), $item->value),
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

                    if (!$array_key_types) {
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
                                new CodeLocation($statements_analyzer->getSource(), $item->value),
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

                    if (!$int_key_types) {
                        continue;
                    }

                    $key_type = new Union($int_key_types);
                }
            }

            $array_creation_info->can_create_objectlike = false;

            if ($key_type->hasString()) {
                $array_creation_info->all_list = false;
            }

            if (!$key_type->isInt()) {
                $taint_flags |= self::UNPACKED_UNKNOWN_STRING_KEYS;
            }

            // the integer keys of the items unpacked are renumbered, and how many there are is unknown
            if (!$key_type->isString()) {
                $array_creation_info->int_offset_known = false;
                $array_creation_info->int_key_seen = true;
                $taint_flags |= $unpacked_shape_properties !== null && !$unpacked_shape_is_list
                    ? self::UNPACKED_REINDEXED_INT_KEYS | self::UNPACKED_NON_LIST_REINDEXED_INT_KEYS
                    : self::UNPACKED_REINDEXED_INT_KEYS;
            }

            // Unpacked array might overwrite known properties, so values are merged when the keys intersect.
            // Only string keys can be overwritten: unpacked integer keys are renumbered past the known ones.
            foreach ($array_creation_info->property_types as $prop_key_val => $prop_val) {
                if (is_int($prop_key_val) || isset($unpacked_shape_properties[$prop_key_val])) {
                    continue;
                }
                if (self::mayBeKey($codebase, $array_creation_info, $prop_key_val, $key_type)) {
                    $new_prop_val = Type::combineUnionTypes($prop_val, $value_type);
                    $array_creation_info->property_types[$prop_key_val] = $new_prop_val;
                }
            }

            $array_creation_info->addItemKeyTypes($key_type);
            $array_creation_info->addItemValueTypes($value_type);
            if ($track_taints
                && ($taint_flags & self::UNPACKED_NESTED_PARENT_NODES) === 0
                && self::hasNestedParentNodes($value_type)
            ) {
                $taint_flags |= self::UNPACKED_NESTED_PARENT_NODES;
            }
        }

        if ($all_non_empty) {
            $array_creation_info->can_be_empty = false;
        }

        return $taint_flags;
    }

    /**
     * @psalm-pure
     */
    private static function hasParentNodes(Union $type): bool
    {
        return $type->parent_nodes !== [] || self::hasNestedParentNodes($type);
    }

    /**
     * @psalm-pure
     */
    private static function hasNestedParentNodes(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TKeyedArray) {
                foreach ($atomic_type->properties as $property_type) {
                    if (self::hasParentNodes($property_type)) {
                        return true;
                    }
                }

                if ($atomic_type->fallback_params !== null
                    && (self::hasParentNodes($atomic_type->fallback_params[0])
                        || self::hasParentNodes($atomic_type->fallback_params[1]))
                ) {
                    return true;
                }
            } elseif ($atomic_type instanceof TArray
                && (self::hasParentNodes($atomic_type->type_params[0])
                    || self::hasParentNodes($atomic_type->type_params[1]))
            ) {
                return true;
            }
        }

        return false;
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

        $has_int_fallback = $shape->fallback_params !== null
            && !$shape->fallback_params[0]->isNever()
            && self::canHoldAnInt($shape->fallback_params[0]);
        $has_optional_int_key = false;

        foreach ($shape->properties as $key => $property_value) {
            if (is_int($key) && $property_value->possibly_undefined) {
                $has_optional_int_key = true;
                break;
            }
        }

        if ($has_int_fallback || $has_optional_int_key) {
            return [true, null];
        }

        if (!self::hasSeveralIntKeys($shape)) {
            return [false, null];
        }

        $combined_int_value = null;
        foreach ($shape->properties as $key => $property_value) {
            if (is_int($key)) {
                $combined_int_value = $combined_int_value === null
                    ? $property_value
                    : Type::combineUnionTypes($combined_int_value, $property_value, $codebase);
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
     * Whether a key type can hold an int, which makes the int keys of an unpacked or merged array shift later offsets
     *
     * @psalm-pure
     */
    public static function canHoldAnInt(Union $key_type): bool
    {
        foreach ($key_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TString) {
                return true;
            }
        }

        return false;
    }
}

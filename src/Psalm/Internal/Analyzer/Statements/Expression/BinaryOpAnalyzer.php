<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ConditionIssueFactory;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\NonComparisonOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\OrAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\PipeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\InvalidStringClass;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_values;
use function count;
use function is_float;
use function is_int;
use function is_nan;
use function is_numeric;
use function is_string;
use function preg_match;
use function rtrim;
use function strlen;

/**
 * @internal
 */
final class BinaryOpAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        bool $from_stmt,
    ): bool {
        $is_and = $stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd;

        if ($is_and
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            $expr_result = $is_and
                ? AndAnalyzer::analyze($statements_analyzer, $stmt, $context, $from_stmt)
                : OrAnalyzer::analyze($statements_analyzer, $stmt, $context, $from_stmt);

            $context->inside_general_use = $was_inside_general_use;

            $statements_analyzer->node_data->setType($stmt, Type::getBool());

            return $expr_result;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
            $expr_result = CoalesceAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
            );

            self::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'coalesce',
            );

            return $expr_result;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Pipe) {
            return PipeAnalyzer::analyze($statements_analyzer, $stmt, $context);
        }

        if (!self::analyzeOperand($statements_analyzer, $stmt, $stmt->left, $stmt->right, $context)
            || !self::analyzeOperand($statements_analyzer, $stmt, $stmt->right, $stmt->left, $context)
        ) {
            return false;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $stmt_type = ConcatAnalyzer::analyze($statements_analyzer, $stmt->left, $stmt->right, $context)
                ?? Type::getString();

            if ($graph = $statements_analyzer->getDataFlowGraphWithSuppressed()) {
                $stmt_type = self::taintConcat($statements_analyzer, $graph, $stmt, $context, $stmt_type);
            }

            $statements_analyzer->node_data->setType($stmt, $stmt_type);

            return true;
        }

        TimingComparisonAnalyzer::analyzeBinaryOp($statements_analyzer, $stmt);

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Spaceship) {
            IntMaskComparisonAnalyzer::analyzeBinaryOp($statements_analyzer, $stmt);

            // the passes over a loop may not see every literal it gives a variable
            $changes_in_loop = $context->inside_loop
                && (ArithmeticOpAnalyzer::isChangeableByLoop($stmt->left, $context, false)
                    || ArithmeticOpAnalyzer::isChangeableByLoop($stmt->right, $context, false));

            $statements_analyzer->node_data->setType(
                $stmt,
                self::getComparisonType(
                    $stmt::class,
                    $changes_in_loop ? null : $statements_analyzer->node_data->getType($stmt->left),
                    $changes_in_loop ? null : $statements_analyzer->node_data->getType($stmt->right),
                    $statements_analyzer->codebase->analysis_php_version_id,
                ),
            );

            $left_type = $statements_analyzer->node_data->getType($stmt->left);
            $right_type = $statements_analyzer->node_data->getType($stmt->right);

            if ($left_type && $right_type) {
                self::signalImplicitToStringComparison(
                    $context,
                    $statements_analyzer,
                    $stmt->left,
                    $stmt->right,
                    $left_type,
                    $right_type,
                    $stmt,
                );
            }

            self::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                '<=>',
            );

            return true;
        }

        if (self::isComparison($stmt)) {
            self::analyzeComparison($statements_analyzer, $stmt, $context);

            return true;
        }

        NonComparisonOpAnalyzer::analyze(
            $statements_analyzer,
            $stmt,
            $context,
        );

        return true;
    }

    private static function analyzeComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
    ): void {
        $config = $statements_analyzer->codebase->config;
        $left_type = $statements_analyzer->node_data->getType($stmt->left);
        $right_type = $statements_analyzer->node_data->getType($stmt->right);

        $statements_analyzer->node_data->setType(
            $stmt,
            // a condition is checked from what it asserts of its operands, not from its type
            $context->inside_conditional
                ? Type::getBool()
                : self::getComparisonType(
                    $stmt::class,
                    $left_type,
                    $right_type,
                    $statements_analyzer->codebase->analysis_php_version_id,
                ),
        );

        IntMaskComparisonAnalyzer::analyzeBinaryOp($statements_analyzer, $stmt);

        $is_strict = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical;
        $is_loose_equality = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual;

        if ($is_loose_equality) {
            LooseEqualityAnalyzer::analyze($statements_analyzer, $stmt, $left_type, $right_type);
        }

        if ($is_strict || $is_loose_equality) {
            if (!$config->allow_string_standin_for_class && $left_type && $right_type) {
                self::checkClassStringLiteralComparison($statements_analyzer, $stmt->left, $left_type, $right_type);
                self::checkClassStringLiteralComparison($statements_analyzer, $stmt->right, $right_type, $left_type);
            }

            self::checkSubstrLengthComparison($statements_analyzer, $stmt, $right_type, $is_loose_equality);
        } else {
            if ($config->strict_binary_operands
                && $left_type
                && $right_type
                && (($left_type->isSingleAtomic() && $left_type->hasBool())
                    || ($right_type->isSingleAtomic() && $right_type->hasBool()))
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidOperand(
                        'Cannot compare ' . $left_type->getId() . ' to ' . $right_type->getId(),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if ($config->strict_nullable_comparison) {
                if ($left_type && !$left_type->ignore_nullable_issues) {
                    ArithmeticOpAnalyzer::reportNullOperand($statements_analyzer, $stmt->left, $left_type, 'Left');
                }

                if ($right_type && !$right_type->ignore_nullable_issues) {
                    ArithmeticOpAnalyzer::reportNullOperand($statements_analyzer, $stmt->right, $right_type, 'Right');
                }
            }
        }

        if (!$is_strict && $left_type && $right_type) {
            self::signalImplicitToStringComparison(
                $context,
                $statements_analyzer,
                $stmt->left,
                $stmt->right,
                $left_type,
                $right_type,
                $stmt,
            );
        }

        self::addDataFlow($statements_analyzer, $stmt, $stmt->left, $stmt->right, 'comparison');
    }

    /**
     * Whether this is a comparison that gives a bool
     *
     * @psalm-pure
     */
    public static function isComparison(PhpParser\Node\Expr $stmt): bool
    {
        return $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Greater
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual;
    }

    /**
     * The type of a comparison: a literal when it gives the same result for all the values of its operands
     *
     * @param class-string<PhpParser\Node\Expr\BinaryOp> $operator
     * @psalm-pure
     */
    public static function getComparisonType(
        string $operator,
        ?Union $left_type,
        ?Union $right_type,
        int $analysis_php_version_id,
    ): Union {
        $unknown_type = $operator === PhpParser\Node\Expr\BinaryOp\Spaceship::class
            ? new Union([new TLiteralInt(-1), new TLiteralInt(0), new TLiteralInt(1)])
            : Type::getBool();
        $left_values = self::getKnownValues($left_type);
        $right_values = self::getKnownValues($right_type);

        if ($left_type === null
            || $right_type === null
            || $left_values === []
            || $right_values === []
            || count($left_values) * count($right_values) > TypeCombiner::LITERAL_LIMIT
        ) {
            return $unknown_type;
        }

        $result = null;

        foreach ($left_values as $left_value) {
            foreach ($right_values as $right_value) {
                $pair_result = self::compareValues($operator, $left_value, $right_value, $analysis_php_version_id);

                if ($pair_result === null || ($result !== null && $pair_result !== $result)) {
                    return $unknown_type;
                }

                $result = $pair_result;
            }
        }

        $from_docblock = $left_type->from_docblock || $right_type->from_docblock;

        if (is_int($result)) {
            return new Union([new TLiteralInt($result, $from_docblock)]);
        }

        return new Union([$result === true ? new TTrue($from_docblock) : new TFalse($from_docblock)]);
    }

    /**
     * The values an operand can have, none when they are not all known
     *
     * @return list<int|float|string|bool|null>
     * @psalm-pure
     */
    public static function getKnownValues(?Union $type): array
    {
        if ($type === null
            || $type->possibly_undefined_from_try
            || $type->isFromTypeVariable()
        ) {
            return [];
        }

        $values = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralInt
                || ($atomic_type instanceof TLiteralFloat && !is_nan($atomic_type->value))
                // a class-string may be the name of a child class, or be written in another case
                || ($atomic_type instanceof TLiteralString && !$atomic_type instanceof TLiteralClassString)
            ) {
                $values[] = $atomic_type->value;
            } elseif ($atomic_type instanceof TTrue) {
                $values[] = true;
            } elseif ($atomic_type instanceof TFalse) {
                $values[] = false;
            } elseif ($atomic_type instanceof TNull) {
                $values[] = null;
            } else {
                return [];
            }
        }

        return $values;
    }

    /**
     * @param class-string<PhpParser\Node\Expr\BinaryOp> $operator
     * @return bool|int|null null when the result is not known for the analysed PHP version
     * @psalm-pure
     */
    private static function compareValues(
        string $operator,
        int|float|string|bool|null $left,
        int|float|string|bool|null $right,
        int $analysis_php_version_id,
    ): bool|int|null {
        if ($operator === PhpParser\Node\Expr\BinaryOp\Identical::class) {
            return $left === $right;
        }

        if ($operator === PhpParser\Node\Expr\BinaryOp\NotIdentical::class) {
            return $left !== $right;
        }

        if ($analysis_php_version_id < 8_00_00) {
            if (is_string($left) && is_string($right)) {
                // a string with trailing whitespace is numeric since PHP 8.0 only
                if (($left !== rtrim($left, " \t\n\r\v\f") && is_numeric($left))
                    || ($right !== rtrim($right, " \t\n\r\v\f") && is_numeric($right))
                ) {
                    return null;
                }
            } elseif (is_string($left) && (is_int($right) || is_float($right))) {
                $left = self::getNumberPhp7Compares($left);
            } elseif (is_string($right) && (is_int($left) || is_float($left))) {
                $right = self::getNumberPhp7Compares($right);
            }
        }

        /** @psalm-suppress LooseEqualityComparison evaluates the == of the code analysed */
        return match (true) {
            $operator === PhpParser\Node\Expr\BinaryOp\Equal::class => $left == $right,
            $operator === PhpParser\Node\Expr\BinaryOp\NotEqual::class => $left != $right,
            $operator === PhpParser\Node\Expr\BinaryOp\Greater::class => $left > $right,
            $operator === PhpParser\Node\Expr\BinaryOp\GreaterOrEqual::class => $left >= $right,
            $operator === PhpParser\Node\Expr\BinaryOp\Smaller::class => $left < $right,
            $operator === PhpParser\Node\Expr\BinaryOp\SmallerOrEqual::class => $left <= $right,
            $operator === PhpParser\Node\Expr\BinaryOp\Spaceship::class => $left <=> $right,
            default => null,
        };
    }

    /**
     * Before PHP 8.0, a string compared to a number is the number it starts with, or 0
     *
     * @psalm-pure
     */
    private static function getNumberPhp7Compares(string $value): int|float
    {
        $starts_with_float = preg_match('/^\s*[+-]?(?:\d+\.|\.\d|\d+e[+-]?\d)/i', $value) === 1;

        return $starts_with_float ? (float) $value : (LiteralCast::toInt($value) ?? (float) $value);
    }

    /**
     * `substr()` returns at most as many bytes as its length, so only a literal longer than that never matches.
     */
    private static function checkSubstrLengthComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        ?Union $stmt_right_type,
        bool $is_loose,
    ): void {
        $call = $stmt->left;

        if (!$call instanceof PhpParser\Node\Expr\FuncCall
            || !$call->name instanceof PhpParser\Node\Name
            || $call->isPartialFunctionApplication()
            || !$stmt_right_type
            || !$stmt_right_type->hasLiteralString()
            || $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $call->name,
                $statements_analyzer,
                ['substr'],
            ) === null
        ) {
            return;
        }

        $args = $call->getArgs();
        $offset_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'offset', false);
        $length_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 2, 'length', false);

        if (!$offset_arg) {
            return;
        }

        $from_type = $statements_analyzer->node_data->getType($offset_arg->value);

        $length_type = $length_arg
            ? ($statements_analyzer->node_data->getType($length_arg->value) ?? Type::getMixed())
            : null;

        $string_length = null;

        if ($from_type && $from_type->isSingleIntLiteral() && $length_type === null) {
            $string_length = -$from_type->getSingleIntLiteral()->value;
        } elseif ($length_type && $length_type->isSingleIntLiteral()) {
            $string_length = $length_type->getSingleIntLiteral()->value;
        }

        if ($string_length <= 0) {
            return;
        }

        foreach ($stmt_right_type->getAtomicTypes() as $atomic_right_type) {
            // numeric strings compare equal whatever their length ("1e3" == "1000")
            if (!$atomic_right_type instanceof TLiteralString
                || strlen($atomic_right_type->value) <= $string_length
                || ($is_loose && is_numeric($atomic_right_type->value))
            ) {
                return;
            }
        }

        $is_equality = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical;

        foreach ($stmt_right_type->getAtomicTypes() as $literal) {
            $literal_id = $literal->getId();
            $message = $literal_id . ($is_equality ? ' string is longer than ' : ' string is always longer than ')
                . $string_length;
            $location = new CodeLocation($statements_analyzer, $stmt);
            $dupe_key = "strlen($literal_id) > $string_length";

            IssueBuffer::maybeAdd(
                ConditionIssueFactory::create(
                    !$is_equality,
                    $literal->from_docblock,
                    $message,
                    $location,
                    $dupe_key,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Report a class-name literal independently of the types' ability to compare equal.
     * That keeps type reconciliation correct in both configurations.
     * Only a literal written at the comparison site is reported: a variable whose type merely
     * contains a literal (e.g. class-string|'libXMLError') is not a string used instead of ::class.
     */
    private static function checkClassStringLiteralComparison(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $literal_expr,
        Union $literal_type,
        Union $class_type,
    ): void {
        if (!$literal_expr instanceof PhpParser\Node\Scalar\String_) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        foreach ($literal_type->getAtomicTypes() as $literal) {
            if ($literal::class !== TLiteralString::class) {
                continue;
            }

            foreach ($class_type->getAtomicTypes() as $class_string) {
                if ($class_string instanceof TLiteralClassString) {
                    $matches = $literal->value === $class_string->value;
                } elseif ($class_string instanceof TClassString
                    || $class_string instanceof TDependentGetClass
                ) {
                    $matches = ClassLikeStringComparator::canLiteralNameBeClassString(
                        $codebase,
                        $literal,
                        $class_string,
                        true,
                    );
                } else {
                    continue;
                }

                if ($matches) {
                    IssueBuffer::maybeAdd(
                        new InvalidStringClass(
                            'Use ::class instead of a string literal for a class name',
                            new CodeLocation($statements_analyzer, $literal_expr),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );

                    return;
                }
            }
        }
    }

    public static function addDataFlow(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        string $type,
    ): void {
        $result_type = $statements_analyzer->node_data->getType($stmt);
        if (!$result_type) {
            return;
        }

        $graph = $statements_analyzer->data_flow_graph;

        if (!$graph) {
            return;
        }

        // a comparison gives a bool decided by the code; any other operation gives what its result can hold: a number
        // still carries what a number can (the time it makes the code wait, what it decodes to), and the bitwise
        // operators of strings and the + of arrays give what they are given
        $removed_taints = $stmt instanceof PhpParser\Node\Expr\BinaryOp
            && !$stmt instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ? (self::isArithmetic($stmt)
                ? $result_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints())
                : TaintKind::ALL)
            : 0;

        $stmt_left_type = $statements_analyzer->node_data->getType($left);
        $stmt_right_type = $statements_analyzer->node_data->getType($right);

        $is_number = $stmt instanceof PhpParser\Node\Expr\BinaryOp
            && self::isArithmetic($stmt)
            // `$a++` and `$a--` leave a string that isn't numeric as text
            && ($stmt->getAttribute(IncDecExpressionAnalyzer::INC_DEC_ATTRIBUTE) !== true
                || self::isNeverAString($stmt_left_type))
            && self::givesANumber($stmt, $stmt_left_type, $stmt_right_type);

        if ($is_number) {
            // also when the analysis doesn't know the type of the result, such as with a mixed operand: the type then
            // says so to the next operations on the value
            $mixed = $result_type->getAtomicTypes()['mixed'] ?? null;
            if ($mixed instanceof TMixed && $result_type->isMixed()) {
                $result_type = new Union([TMixed::number($mixed->from_loop_isset)]);
            }

            $removed_taints |= Type::getFloat()->getTaintsToRemove(
                $statements_analyzer->codebase->getInputTaints(),
            );
        }

        // those of strings give other characters than the ones they are given
        $restored_taints = ArithmeticOpAnalyzer::isBitwiseOperator($stmt) ? TaintShadows::ALL : 0;

        $new_parent_node = DataFlowNode::getForAssignment($type, new CodeLocation($statements_analyzer, $stmt));
        $graph->addNode($new_parent_node);

        $statements_analyzer->node_data->setType(
            $stmt,
            $result_type->setParentNodes([$new_parent_node->id => $new_parent_node]),
        );

        foreach ([$stmt_left_type, $stmt_right_type] as $operand_type) {
            foreach ($operand_type->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $new_parent_node, $type, 0, $removed_taints, 0, $restored_taints);
            }
        }
    }

    /**
     * @psalm-pure
     */
    public static function isArithmetic(PhpParser\Node\Expr\BinaryOp $stmt): bool
    {
        return $stmt instanceof PhpParser\Node\Expr\BinaryOp\Plus
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Minus
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Mul
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Div
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Mod
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Pow
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight;
    }

    /**
     * @psalm-pure
     */
    private static function isNeverAString(?Union $type): bool
    {
        return $type !== null && !$type->isFromTypeVariable() && !CastAnalyzer::mayBeString($type);
    }

    /**
     * Whether an arithmetic operation that doesn't throw gives a number (or a number object, which is no different as a
     * string) whatever its operands are
     *
     * @psalm-pure
     */
    private static function givesANumber(
        PhpParser\Node\Expr\BinaryOp $stmt,
        ?Union $left_type,
        ?Union $right_type,
    ): bool {
        // the + of two arrays gives an array
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
            return ($left_type !== null && !self::mayBeArray($left_type))
                || ($right_type !== null && !self::mayBeArray($right_type));
        }

        // the bitwise operators of two strings give a string
        if (ArithmeticOpAnalyzer::isBitwiseOperator($stmt)) {
            return self::isNeverAString($left_type) || self::isNeverAString($right_type);
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function mayBeArray(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic->isFromTypeVariable()) {
                return true;
            }

            if ($atomic instanceof TTemplateParam) {
                if (self::mayBeArray($atomic->as)) {
                    return true;
                }
            } elseif (!$atomic instanceof Scalar
                && !$atomic instanceof TNull
                && !$atomic instanceof TNamedObject
                && !($atomic instanceof TMixed && $atomic->is_number)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * A loose comparison of an object with a value that may be a string converts the object with its `__toString()`.
     */
    public static function signalImplicitToStringComparison(
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        Union $left_type,
        Union $right_type,
        PhpParser\Node $location,
    ): void {
        foreach ([
            [$left_type, $right, $right_type],
            [$right_type, $left, $left_type],
        ] as [$string_type, $object_expr, $object_type]) {
            if (!CastAnalyzer::mayBeString($string_type)) {
                continue;
            }

            foreach (CastAnalyzer::getStringConvertedObjects(array_values($object_type->getAtomicTypes())) as $object) {
                MethodCallPurityAnalyzer::signalImplicitToStringCall(
                    $statements_analyzer,
                    $context,
                    $object_expr,
                    $object,
                    $location,
                );
            }
        }
    }

    /**
     * The concatenation takes the taints of its operands, an object operand those of what its __toString returns
     */
    private static function taintConcat(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        PhpParser\Node\Expr\BinaryOp\Concat $stmt,
        Context $context,
        Union $stmt_type,
    ): Union {
        $var_location = new CodeLocation($statements_analyzer, $stmt);

        $new_parent_node = DataFlowNode::getForAssignment('concat', $var_location);
        $graph->addNode($new_parent_node);

        $stmt_type = $stmt_type->setParentNodes([
            $new_parent_node->id => $new_parent_node,
        ]);

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = $added_taints & ~$removed_taints;
        if ($taints !== 0 && !$graph instanceof VariableUseGraph) {
            $taint_source = $new_parent_node->setTaints($taints);
            $graph->addSource($taint_source);
        }

        // where the right operand is embedded: the escaping of a value only fits some positions
        $left_context = StringContext::getUnknown();
        $operand_removed_taints = [$removed_taints, $removed_taints];
        $right_position_removed_taints = 0;
        $right_restored_taints = 0;

        // only taints depend on what the string starts with and on the position of its parts
        if ($statements_analyzer->taint_flow_graph) {
            $literal_prefixes = ConcatAnalyzer::getConcatLiteralPrefixes(
                $statements_analyzer,
                $stmt->left,
                $stmt->right,
            );
            $statements_analyzer->node_data->setLiteralPrefixes($stmt, $literal_prefixes);

            $left_context = StringContext::getForExpression($statements_analyzer, $stmt->left);
            $statements_analyzer->node_data->setStringContext(
                $stmt,
                $left_context->afterExpression($statements_analyzer, $stmt->right),
            );

            // a value in a string literal (`"[@id='" . $id . "']"`) can only change an XPath query by ending it
            if (ConcatAnalyzer::isQuotedOperand($statements_analyzer, $stmt)) {
                $operand_removed_taints[0] |= TaintKind::INPUT_XPATH;
            }

            $operand_removed_taints[1] |= $left_context->getRemovedTaints();

            // After the start of a URL fixing its server (the left operand's, and the right operand's own literal
            // start when the left operand is a literal), the right operand can't choose it. What the right operand's
            // own start fixed holds only if nothing is put before it (see TaintShadows).
            $right_position_removed_taints = ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins($literal_prefixes)
                | $left_context->getPositionRemovedTaints()
                | (ConcatAnalyzer::isEncodedQuery($statements_analyzer, $stmt->left, $stmt->right)
                    ? TaintKind::INPUT_SSRF | TaintKind::INPUT_FILE
                    : 0);
            $right_restored_taints = TaintShadows::restoredBy(
                ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $stmt->left),
                $statements_analyzer->node_data->getType($stmt->left)?->allStringLiterals() ?? false,
            );
        }

        // an object operand is concatenated as what its __toString returns
        foreach ([$stmt->left, $stmt->right] as $offset => $operand) {
            $operand_type = $statements_analyzer->node_data->getType($operand);

            if (!$operand_type) {
                continue;
            }

            $operand_parent_nodes = CastAnalyzer::getStringConversionParentNodes(
                $statements_analyzer,
                $context,
                $operand,
                $operand_type,
            );

            foreach ($operand_parent_nodes as $parent_node) {
                $graph->addPath(
                    $parent_node,
                    $new_parent_node,
                    'concat' . CastAnalyzer::getArrayConversionSuffix($operand_type),
                    $added_taints,
                    $operand_removed_taints[$offset],
                    $offset === 1 ? $right_position_removed_taints : 0,
                    $offset === 1 ? $right_restored_taints : 0,
                );
            }

            if ($offset === 1 && $left_context->getSinkTaints() !== 0) {
                ConcatAnalyzer::addPositionSinks(
                    $statements_analyzer,
                    [$left_context],
                    $operand_parent_nodes,
                    $operand_type->getTaintsToRemove($statements_analyzer->codebase->getInputTaints()),
                    new CodeLocation($statements_analyzer, $operand),
                );
            }
        }

        return $stmt_type;
    }

    private static function analyzeOperand(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        PhpParser\Node\Expr $operand,
        PhpParser\Node\Expr $other_operand,
        Context $context,
    ): bool {
        $was_inside_negation = $context->inside_negation;

        if ($context->inside_conditional && self::isCallComparedToFalse($stmt, $operand, $other_operand)) {
            $context->inside_negation = !$was_inside_negation;
        }

        if ($operand instanceof PhpParser\Node\Expr\PropertyFetch
            && $other_operand instanceof PhpParser\Node\Expr\ConstFetch
            && $other_operand->name->toLowerString() === 'null'
            && ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual)
        ) {
            $operand->setAttribute(InstancePropertyFetchAnalyzer::COMPARED_TO_NULL, true);
        }

        $result = ExpressionAnalyzer::analyze($statements_analyzer, $operand, $context);

        $context->inside_negation = $was_inside_negation;

        return $result;
    }

    /**
     * `false === is_int($x)` holds exactly when `!is_int($x)` does, so the call is analysed as a negated one
     *
     * @psalm-capabilities read-props
     */
    private static function isCallComparedToFalse(
        PhpParser\Node\Expr\BinaryOp $stmt,
        PhpParser\Node\Expr $call,
        PhpParser\Node\Expr $other,
    ): bool {
        return $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && $call instanceof PhpParser\Node\Expr\FuncCall
            && AssertionFinder::isBoolLiteral($other, false);
    }
}

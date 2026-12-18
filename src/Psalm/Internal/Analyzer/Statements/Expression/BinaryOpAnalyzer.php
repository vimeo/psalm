<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\AndAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\CoalesceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ConcatAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\NonComparisonOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\OrAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\PipeAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintShadows;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\ClassLikeStringComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\DocblockTypeContradiction;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\InvalidStringClass;
use Psalm\Issue\NullOperand;
use Psalm\Issue\PossiblyNullOperand;
use Psalm\Issue\RedundantCondition;
use Psalm\Issue\RedundantConditionGivenDocblockType;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_pop;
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
use function strtolower;

/**
 * @internal
 */
final class BinaryOpAnalyzer
{
    /** Whether an operation gives a number, set by addDataFlow() */
    private const NUMBER_ATTRIBUTE = 'givesANumber';

    /**
     * The number of operations an operation is an operand of, which ExpressionAnalyzer passes back to analyze()
     */
    public const NESTING_ATTRIBUTE = 'psalm-binary-op-nesting';

    /**
     * Marks an operand of a concatenation, whose value only escapes as part of the longer string
     */
    public const CONCAT_OPERAND_ATTRIBUTE = 'psalmConcatOperand';

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        Context $context,
        int $nesting = 0,
        bool $from_stmt = false,
    ): bool {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat && $nesting > 100) {
            Perf\Collector::cap('concat.nesting');
            $statements_analyzer->node_data->setType($stmt, Type::getString());

            // ignore deeply-nested string concatenation
            return true;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd ||
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            $expr_result = AndAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $from_stmt,
            );

            $context->inside_general_use = $was_inside_general_use;

            $statements_analyzer->node_data->setType($stmt, Type::getBool());

            return $expr_result;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr ||
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $was_inside_general_use = $context->inside_general_use;
            $context->inside_general_use = true;

            $expr_result = OrAnalyzer::analyze(
                $statements_analyzer,
                $stmt,
                $context,
                $from_stmt,
            );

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

        // an operation that is an operand is analysed as any other expression, which plugins see, and the depth of the
        // concatenations it is part of is kept on it
        if ($stmt->left instanceof PhpParser\Node\Expr\BinaryOp) {
            $stmt->left->setAttribute(self::NESTING_ATTRIBUTE, $nesting + 1);
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $stmt->left->setAttribute(self::CONCAT_OPERAND_ATTRIBUTE, true);
            $stmt->right->setAttribute(self::CONCAT_OPERAND_ATTRIBUTE, true);
        }

        $was_inside_negation = $context->inside_negation;
        $context->inside_negation = $context->inside_conditional
            && self::isCallComparedToFalse($stmt, $stmt->left, $stmt->right)
            ? !$was_inside_negation
            : $was_inside_negation;

        $left_result = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->left, $context);

        $context->inside_negation = $was_inside_negation;

        if ($left_result === false) {
            return false;
        }

        if ($stmt->right instanceof PhpParser\Node\Expr\BinaryOp) {
            $stmt->right->setAttribute(self::NESTING_ATTRIBUTE, $nesting + 1);
        }

        $was_inside_negation = $context->inside_negation;
        $context->inside_negation = $context->inside_conditional
            && self::isCallComparedToFalse($stmt, $stmt->right, $stmt->left)
            ? !$was_inside_negation
            : $was_inside_negation;

        $right_result = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->right, $context);

        $context->inside_negation = $was_inside_negation;

        if ($right_result === false) {
            return false;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $stmt_type = Type::getString();

            ConcatAnalyzer::analyze(
                $statements_analyzer,
                $stmt->left,
                $stmt->right,
                $context,
                $result_type,
            );

            if ($result_type) {
                $stmt_type = $result_type;
            }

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
                    $stmt,
                    $changes_in_loop ? null : $statements_analyzer->node_data->getType($stmt->left),
                    $changes_in_loop ? null : $statements_analyzer->node_data->getType($stmt->right),
                    $statements_analyzer->getCodebase()->analysis_php_version_id,
                ),
            );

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
            $stmt_left_type = $statements_analyzer->node_data->getType($stmt->left);
            $stmt_right_type = $statements_analyzer->node_data->getType($stmt->right);

            $statements_analyzer->node_data->setType(
                $stmt,
                // a condition is checked from what it asserts of its operands, not from its type
                $context->inside_conditional
                    ? Type::getBool()
                    : self::getComparisonType(
                        $stmt,
                        $stmt_left_type,
                        $stmt_right_type,
                        $statements_analyzer->getCodebase()->analysis_php_version_id,
                    ),
            );

            IntMaskComparisonAnalyzer::analyzeBinaryOp($statements_analyzer, $stmt);

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
            ) {
                LooseEqualityAnalyzer::analyze($statements_analyzer, $stmt, $stmt_left_type, $stmt_right_type);
            }

            if (!$statements_analyzer->getCodebase()->config->allow_string_standin_for_class
                && ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical)
                && $stmt_left_type !== null
                && $stmt_right_type !== null
            ) {
                self::checkClassStringLiteralComparison(
                    $statements_analyzer,
                    $stmt->left,
                    $stmt_left_type,
                    $stmt_right_type,
                );
                self::checkClassStringLiteralComparison(
                    $statements_analyzer,
                    $stmt->right,
                    $stmt_right_type,
                    $stmt_left_type,
                );
            }

            if (($stmt instanceof PhpParser\Node\Expr\BinaryOp\Greater
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Smaller
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual)
                && $statements_analyzer->getCodebase()->config->strict_binary_operands
                && $stmt_left_type
                && $stmt_right_type
                && (($stmt_left_type->isSingleAtomic() && $stmt_left_type->hasBool())
                    || ($stmt_right_type->isSingleAtomic() && $stmt_right_type->hasBool()))
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidOperand(
                        'Cannot compare ' . $stmt_left_type->getId() . ' to ' . $stmt_right_type->getId(),
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            if (($stmt instanceof PhpParser\Node\Expr\BinaryOp\Greater
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Smaller
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual)
                && $statements_analyzer->getCodebase()->config->strict_nullable_comparison
            ) {
                self::checkForNullableOperands($statements_analyzer, $stmt, $stmt_left_type, $stmt_right_type);
            }

            self::checkSubstrLengthComparison($statements_analyzer, $stmt, $stmt_right_type);

            $codebase = $statements_analyzer->getCodebase();

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                && $stmt_left_type
                && $stmt_right_type
                && ($context->capabilities !== Capabilities::ALL
                    || $codebase->alter_code
                )
            ) {
                self::checkForImpureEqualityComparison(
                    $context,
                    $statements_analyzer,
                    $stmt,
                    $stmt_left_type,
                    $stmt_right_type,
                );
            }

            self::addDataFlow(
                $statements_analyzer,
                $stmt,
                $stmt->left,
                $stmt->right,
                'comparison',
            );

            return true;
        }

        NonComparisonOpAnalyzer::analyze(
            $statements_analyzer,
            $stmt,
            $context,
        );

        return true;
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
     * @psalm-pure
     */
    public static function getComparisonType(
        PhpParser\Node\Expr\BinaryOp $stmt,
        ?Union $left_type,
        ?Union $right_type,
        int $analysis_php_version_id,
    ): Union {
        $unknown_type = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Spaceship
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
                $pair_result = self::compareValues($stmt, $left_value, $right_value, $analysis_php_version_id);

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
     * @return bool|int|null null when the result is not known for the analysed PHP version
     * @psalm-pure
     */
    private static function compareValues(
        PhpParser\Node\Expr\BinaryOp $stmt,
        int|float|string|bool|null $left,
        int|float|string|bool|null $right,
        int $analysis_php_version_id,
    ): bool|int|null {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical) {
            return $left === $right;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical) {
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
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal => $left == $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual => $left != $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\Greater => $left > $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual => $left >= $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\Smaller => $left < $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual => $left <= $right,
            $stmt instanceof PhpParser\Node\Expr\BinaryOp\Spaceship => $left <=> $right,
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
    ): void {
        $call = $stmt->left;

        if (!($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical)
            || !$call instanceof PhpParser\Node\Expr\FuncCall
            || !$call->name instanceof PhpParser\Node\Name
            || $call->name->getParts() !== ['substr']
            || $call->isPartialFunctionApplication()
            || !$stmt_right_type
            || !$stmt_right_type->hasLiteralString()
        ) {
            return;
        }

        $args = $call->getArgs();

        if (!isset($args[1])) {
            return;
        }

        $from_type = $statements_analyzer->node_data->getType($args[1]->value);

        $length_type = isset($args[2])
            ? ($statements_analyzer->node_data->getType($args[2]->value) ?? Type::getMixed())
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

        $is_loose = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual;

        foreach ($stmt_right_type->getAtomicTypes() as $atomic_right_type) {
            // numeric strings compare equal whatever their length ("1e3" == "1000")
            if (!$atomic_right_type instanceof TLiteralString
                || strlen($atomic_right_type->value) <= $string_length
                || ($is_loose && is_numeric($atomic_right_type->value))
            ) {
                return;
            }
        }

        foreach ($stmt_right_type->getAtomicTypes() as $atomic_right_type) {
            if ($atomic_right_type instanceof TLiteralString) {
                if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal
                    || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
                ) {
                    if ($atomic_right_type->from_docblock) {
                        IssueBuffer::maybeAdd(
                            new DocblockTypeContradiction(
                                $atomic_right_type . ' string is longer than ' . $string_length,
                                new CodeLocation($statements_analyzer, $stmt),
                                "strlen($atomic_right_type) > $string_length",
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } else {
                        IssueBuffer::maybeAdd(
                            new TypeDoesNotContainType(
                                $atomic_right_type . ' string is longer than ' . $string_length,
                                new CodeLocation($statements_analyzer, $stmt),
                                "strlen($atomic_right_type) > $string_length",
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                } else {
                    if ($atomic_right_type->from_docblock) {
                        IssueBuffer::maybeAdd(
                            new RedundantConditionGivenDocblockType(
                                $atomic_right_type . ' string is always longer than ' . $string_length,
                                new CodeLocation($statements_analyzer, $stmt),
                                "strlen($atomic_right_type) > $string_length",
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } else {
                        IssueBuffer::maybeAdd(
                            new RedundantCondition(
                                $atomic_right_type . ' string is always longer than ' . $string_length,
                                new CodeLocation($statements_analyzer, $stmt),
                                "strlen($atomic_right_type) > $string_length",
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            }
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

        $codebase = $statements_analyzer->getCodebase();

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

    private static function checkForNullableOperands(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp $stmt,
        ?Union $stmt_left_type,
        ?Union $stmt_right_type,
    ): void {
        $operands = [
            ['Left', $stmt->left, $stmt_left_type],
            ['Right', $stmt->right, $stmt_right_type],
        ];

        foreach ($operands as [$side, $operand_expr, $operand_type]) {
            if (!$operand_type || $operand_type->ignore_nullable_issues) {
                continue;
            }

            if ($operand_type->isNull()) {
                IssueBuffer::maybeAdd(
                    new NullOperand(
                        $side . ' operand cannot be null',
                        new CodeLocation($statements_analyzer, $operand_expr),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } elseif ($operand_type->isNullable()) {
                IssueBuffer::maybeAdd(
                    new PossiblyNullOperand(
                        $side . ' operand cannot be nullable, got ' . $operand_type->getId(),
                        new CodeLocation($statements_analyzer, $operand_expr),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    public static function addDataFlow(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        string $type = 'binaryop',
    ): void {
        if ($stmt->getLine() === -1) {
            throw new UnexpectedValueException('bad');
        }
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
            && !$stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat
            && !$stmt instanceof PhpParser\Node\Expr\BinaryOp\Coalesce
            ? (self::isArithmetic($stmt)
                ? $result_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints())
                : TaintKind::ALL)
            : 0;

        $stmt_left_type = $statements_analyzer->node_data->getType($left);
        $stmt_right_type = $statements_analyzer->node_data->getType($right);

        $is_number = $stmt instanceof PhpParser\Node\Expr\BinaryOp
            && self::isArithmetic($stmt)
            // `$a++` and `$a--` leave a string that isn't numeric as text
            && $stmt->getAttribute(IncDecExpressionAnalyzer::INC_DEC_ATTRIBUTE) !== true
            && self::givesANumber(
                $stmt,
                self::isNumber($left) ? Type::getFloat() : $stmt_left_type,
                self::isNumber($right) ? Type::getFloat() : $stmt_right_type,
            );
        $stmt->setAttribute(self::NUMBER_ATTRIBUTE, $is_number);

        if ($is_number) {
            // also when the analysis doesn't know the type of the result, such as with a mixed operand
            $removed_taints |= Type::getFloat()->getTaintsToRemove(
                $statements_analyzer->getCodebase()->getInputTaints(),
            );
        }

        // those of strings give other characters than the ones they are given
        $restored_taints = $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
            ? TaintShadows::ALL
            : 0;

            $var_location = new CodeLocation($statements_analyzer, $stmt);

            $new_parent_node = DataFlowNode::getForAssignment($type, $var_location);
            $graph->addNode($new_parent_node);

            $result_type = $result_type->setParentNodes([
                $new_parent_node->id => $new_parent_node,
            ]);
            $statements_analyzer->node_data->setType($stmt, $result_type);

        if ($stmt_left_type && $stmt_left_type->parent_nodes) {
            foreach ($stmt_left_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $new_parent_node, $type, 0, $removed_taints, 0, $restored_taints);
            }
        }

        if ($stmt_right_type && $stmt_right_type->parent_nodes) {
            foreach ($stmt_right_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $new_parent_node, $type, 0, $removed_taints, 0, $restored_taints);
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\AssignOp) {
            $root_expr = $left;

            while ($root_expr instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $root_expr = $root_expr->var;
            }

            if ($left instanceof PhpParser\Node\Expr\PropertyFetch) {
                $graph->addPath(
                    $new_parent_node,
                    DataFlowNode::getForVariableUse(),
                    'used-by-instance-property',
                );
            } if ($left instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
                $graph->addPath(
                    $new_parent_node,
                    DataFlowNode::getForVariableUse(),
                    'use-in-static-property',
                );
            } elseif (!$left instanceof PhpParser\Node\Expr\Variable) {
                $graph->addPath(
                    $new_parent_node,
                    DataFlowNode::getForVariableUse(),
                    'variable-use',
                );
            }
        }
    }

    /**
     * @psalm-pure
     */
    private static function isArithmetic(PhpParser\Node\Expr\BinaryOp $stmt): bool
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
     * Whether an operand is an operation that gives a number, though its type may be mixed
     */
    private static function isNumber(PhpParser\Node\Expr $operand): bool
    {
        return $operand instanceof PhpParser\Node\Expr\UnaryMinus
            || $operand instanceof PhpParser\Node\Expr\UnaryPlus
            || $operand->getAttribute(self::NUMBER_ATTRIBUTE) === true;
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
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
        ) {
            return ($left_type !== null
                    && !$left_type->isFromTypeVariable()
                    && !CastAnalyzer::mayBeString($left_type))
                || ($right_type !== null
                    && !$right_type->isFromTypeVariable()
                    && !CastAnalyzer::mayBeString($right_type));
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
            } elseif (!$atomic instanceof Scalar && !$atomic instanceof TNull && !$atomic instanceof TNamedObject) {
                return true;
            }
        }

        return false;
    }

    private static function checkForImpureEqualityComparison(
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Equal $stmt,
        Union $stmt_left_type,
        Union $stmt_right_type,
    ): void {
        $codebase = $statements_analyzer->getCodebase();

        // an object compared loosely to a string is converted with its __toString
        foreach ([
            [$stmt_left_type, $stmt->right, $stmt_right_type],
            [$stmt_right_type, $stmt->left, $stmt_left_type],
        ] as [$string_type, $object_expr, $object_type]) {
            $objects = $string_type->hasString() ? self::getObjectsOf($object_type) : [];

            if (!$objects) {
                continue;
            }

            foreach ($objects as $object) {
                try {
                    $storage = $codebase->methods->getStorage(new MethodIdentifier($object->value, '__tostring'));
                } catch (UnexpectedValueException) {
                    continue;
                }

                $var_id = ExpressionIdentifier::getExtendedVarId(
                    $object_expr,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                $statements_analyzer->signalMutation(
                    $storage->capabilities,
                    $context,
                    'possibly-mutating method ' . $object->value . '::__toString',
                    ImpureMethodCall::class,
                    $stmt,
                    null,
                    false,
                    $var_id === '$this' ? $storage : null,
                );
            }

            return;
        }
    }

    /**
     * The classes a value of $type may be an object of: those of its objects, of the types they are intersected with,
     * and of the bounds of its templates (with what the templates are intersected with)
     *
     * @return list<TNamedObject>
     * @psalm-pure
     */
    private static function getObjectsOf(Union $type): array
    {
        $objects = [];
        $atomic_types = array_values($type->getAtomicTypes());

        while ($atomic_types) {
            $atomic_type = array_pop($atomic_types);

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...CastAnalyzer::getTemplateBoundAtomics($atomic_type)];
            } elseif ($atomic_type instanceof TNamedObject) {
                $objects[] = $atomic_type;

                foreach ($atomic_type->extra_types as $extra_type) {
                    if ($extra_type instanceof TNamedObject) {
                        $objects[] = $extra_type;
                    }
                }
            }
        }

        return $objects;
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

        $literal_prefixes = ConcatAnalyzer::getConcatLiteralPrefixes(
            $statements_analyzer,
            $stmt->left,
            $stmt->right,
        );
        $statements_analyzer->node_data->setLiteralPrefixes($stmt, $literal_prefixes);

        // where the right operand is embedded: the escaping of a value only fits some positions
        $left_context = $statements_analyzer->taint_flow_graph
            ? StringContext::getForExpression($statements_analyzer, $stmt->left)
            : StringContext::getUnknown();

        if ($statements_analyzer->taint_flow_graph) {
            $statements_analyzer->node_data->setStringContext(
                $stmt,
                $left_context->afterExpression($statements_analyzer, $stmt->right),
            );
        }

        $operand_removed_taints = [
            // a value in a string literal (`"[@id='" . $id . "']"`) can only change an XPath query by ending it
            $removed_taints
                | (
                    $statements_analyzer->taint_flow_graph
                    && ConcatAnalyzer::isQuotedOperand($statements_analyzer, $stmt)
                        ? TaintKind::INPUT_XPATH
                        : 0
                ),
            $removed_taints | $left_context->getRemovedTaints(),
        ];

        // After the start of a URL fixing its server (the left operand's, and the right operand's own literal start
        // when the left operand is a literal), the right operand can't choose it. What the right operand's own start
        // fixed holds only if nothing is put before it (see TaintShadows).
        $right_position_removed_taints = ConcatAnalyzer::getTaintsRemovedAfterUrlOrigins($literal_prefixes)
            | $left_context->getPositionRemovedTaints();
        $right_restored_taints = TaintShadows::restoredBy(
            ConcatAnalyzer::getLiteralPrefixes($statements_analyzer, $stmt->left),
            $statements_analyzer->node_data->getType($stmt->left)?->allStringLiterals() ?? false,
        );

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

            if ($offset === 1) {
                ConcatAnalyzer::addPositionSinks(
                    $statements_analyzer,
                    $left_context,
                    $operand_parent_nodes,
                    $operand_type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints()),
                    new CodeLocation($statements_analyzer, $operand),
                );
            }
        }

        return $stmt_type;
    }

    /**
     * `false === is_int($x)` holds exactly when `!is_int($x)` does, so the call is analysed as a negated one
     */
    private static function isCallComparedToFalse(
        PhpParser\Node\Expr\BinaryOp $stmt,
        PhpParser\Node\Expr $call,
        PhpParser\Node\Expr $other,
    ): bool {
        return $stmt instanceof PhpParser\Node\Expr\BinaryOp\Identical
            && $call instanceof PhpParser\Node\Expr\FuncCall
            && $other instanceof PhpParser\Node\Expr\ConstFetch
            && strtolower($other->name->getLast()) === 'false';
    }
}

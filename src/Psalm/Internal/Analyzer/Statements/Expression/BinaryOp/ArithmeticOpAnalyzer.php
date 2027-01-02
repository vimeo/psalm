<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\IncDecExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\FalseOperand;
use Psalm\Issue\ImplicitFloatToIntCast;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\MixedOperand;
use Psalm\Issue\NullOperand;
use Psalm\Issue\PossiblyFalseOperand;
use Psalm\Issue\PossiblyInvalidOperand;
use Psalm\Issue\PossiblyNullOperand;
use Psalm\Issue\StringIncrement;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualMinus;
use Psalm\Node\Expr\BinaryOp\VirtualPlus;
use Psalm\NodeTypeProvider;
use Psalm\StatementsSource;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function array_all;
use function array_diff_key;
use function array_values;
use function count;
use function floor;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function preg_match;
use function strrpos;
use function strtolower;
use function substr;

use const INF;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * @internal
 */
final class ArithmeticOpAnalyzer
{
    /** Set on the 0 that stands for the null `$list[] += $value` takes */
    public const NULL_AS_ZERO = 'nullAsZero';

    /** @var array<lowercase-string, string> classes whose instances overload the arithmetic operators */
    private const OPERATOR_OVERLOADING_CLASSES = [
        'decimal\\decimal' => 'Decimal\\Decimal',
        'bcmath\\number' => 'BcMath\\Number',
    ];

    /**
     * Whether the objects of a class overload the arithmetic operators
     *
     * @psalm-pure
     */
    public static function overloadsOperators(string $fq_class_name): bool
    {
        $class_lc = strtolower($fq_class_name);

        return $class_lc === 'gmp' || isset(self::OPERATOR_OVERLOADING_CLASSES[$class_lc]);
    }

    public static function analyze(
        ?StatementsSource $statements_source,
        NodeDataProvider $nodes,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        ?Union &$result_type = null,
        ?Context $context = null,
        ?Codebase $codebase = null,
    ): void {
        $codebase ??= $statements_source?->getCodebase();

        $left_type = $nodes->getType($left);
        $right_type = $nodes->getType($right);

        if ($codebase) {
            $left_type = $left_type ? TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $left_type) : null;
            $right_type = $right_type ? TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $right_type) : null;
        }

        // PHP reads a missing item of an array as null, which counts as 0 next to a number, and is a TypeError next to
        // an array, as the array it would be
        if ($left_type?->isNever() && self::isMissingItem($statements_source, $nodes, $left, $context)) {
            $left_type = $right_type?->hasArray() ? $right_type : Type::getInt(false, 0);
        }

        if ($right_type?->isNever() && self::isMissingItem($statements_source, $nodes, $right, $context)) {
            $right_type = $left_type?->hasArray() ? $left_type : Type::getInt(false, 0);
        }

        $never_operand = CastAnalyzer::cantExist($left_type) ? $left_type : null;
        if (CastAnalyzer::cantExist($right_type) && ($never_operand === null || $never_operand->kind_from_docblock)) {
            $never_operand = $right_type;
        }

        // Keep checking operands even when the expression can't produce a value.
        self::analyzeOperation(
            $statements_source,
            $codebase,
            $left,
            $right,
            $parent,
            $left_type,
            $right_type,
            $result_type,
            $context,
        );

        // `++` and `--` are left out, so that a loop that is never entered is analyzed as before
        if ($never_operand !== null && !$parent->hasAttribute(IncDecExpressionAnalyzer::INC_DEC_ATTRIBUTE)) {
            // an operation that always throws has no value, whatever a docblock says of the operands
            $result_type = $right_type !== null && self::alwaysThrows($parent, $right_type)
                ? Type::getNever()
                : CastAnalyzer::getNeverFrom($never_operand);
        }
    }

    private static function analyzeOperation(
        ?StatementsSource $statements_source,
        ?Codebase $codebase,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        ?Union $left_type,
        ?Union $right_type,
        ?Union &$result_type,
        ?Context $context,
    ): void {
        [$left_type, $right_type] = self::getOperandTypes($left_type, $right_type);

        if ($left_type && $right_type) {
            if (self::reportNullOperand($statements_source, $left, $left_type, 'Left')
                || self::reportNullOperand($statements_source, $right, $right_type, 'Right')
            ) {
                $result_type = Type::getMixed();

                return;
            }

            if (self::reportFalseOperand($statements_source, $left, $left_type, 'Left')
                || self::reportFalseOperand($statements_source, $right, $right_type, 'Right')
            ) {
                return;
            }

            $int_operation = self::getNameOfAnOperationOnInts($parent);

            if ($statements_source && $int_operation !== null) {
                self::reportFloatOperand($statements_source, $left, $left_type, 'Left', $int_operation);
                self::reportFloatOperand($statements_source, $right, $right_type, 'Right', $int_operation);
            }

            $bitwise_result_type = self::getBitwiseResultOfNonNegativeLiterals($parent, $left_type, $right_type);
            if ($bitwise_result_type !== null) {
                $result_type = $bitwise_result_type;

                return;
            }

            $invalid_left_message = null;
            $invalid_right_message = null;
            $has_valid_left_operand = false;
            $has_valid_right_operand = false;
            $string_increment_message = null;

            [$left_type_parts, $right_type_parts] = self::getOperandsParts(
                $left_type,
                $right_type,
                $left,
                $right,
                $parent,
                $context,
            );

            $config = Config::getInstance();
            // the string of an array key is left out, as it would add a float: a bitwise operation gives an int anyway
            $is_left_key = !self::isBitwiseOperator($parent) && self::isArrayKey($left_type);
            $is_right_key = !self::isBitwiseOperator($parent) && self::isArrayKey($right_type);
            $literal_results = [];
            $computes_literal_pairs = null;

            foreach ($left_type_parts as $left_type_part) {
                foreach ($right_type_parts as $right_type_part) {
                    $is_mixed = self::analyzeOperands(
                        $statements_source,
                        $codebase,
                        $config,
                        $context,
                        $left,
                        $right,
                        $parent,
                        $left_type,
                        $right_type,
                        $left_type_part,
                        $right_type_part,
                        $is_left_key,
                        $is_right_key,
                        $invalid_left_message,
                        $invalid_right_message,
                        $has_valid_left_operand,
                        $has_valid_right_operand,
                        $string_increment_message,
                        $literal_results,
                        $computes_literal_pairs,
                        $result_type,
                    );

                    if ($is_mixed) {
                        return;
                    }
                }
            }

            self::combineLiteralResults($literal_results, $result_type);

            if (self::alwaysThrows($parent, $right_type)) {
                $result_type = Type::getNever();
            }

            // an operand that may already be a float from an overflow stays one after another int operation
            if ($int_operation === null
                && ($left_type->from_calculation || $right_type->from_calculation)
                && $result_type !== null
                && $result_type->isInt()
            ) {
                $result_type = $result_type->setProperties(['from_calculation' => true]);
            }

            self::reportInvalidOperand($statements_source, $left, $invalid_left_message, $has_valid_left_operand);
            self::reportInvalidOperand($statements_source, $right, $invalid_right_message, $has_valid_right_operand);

            self::reportStringIncrement($statements_source, $left, $string_increment_message);
        }
    }

    /**
     * The types the operation is computed with: an operand that is never takes the type of the other one
     *
     * @psalm-pure
     * @return array{?Union, ?Union}
     */
    private static function getOperandTypes(?Union $left_type, ?Union $right_type): array
    {
        if ($left_type && $left_type->isNever()) {
            return [$right_type, $right_type];
        }

        if ($right_type && $right_type->isNever()) {
            return [$left_type, $left_type];
        }

        return [$left_type, $right_type];
    }

    /**
     * Whether the expression reads an item that an array doesn't have, which PHP reads as null. An item of an array
     * that a condition around it reads may be never only because the condition can't hold, as on the first pass over
     * a loop
     */
    public static function isMissingItem(
        ?StatementsSource $statements_source,
        NodeDataProvider $nodes,
        PhpParser\Node\Expr $expr,
        ?Context $context,
    ): bool {
        if (!$expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || ($array_type = $nodes->getType($expr->var)) === null
            || $array_type->isNever()
        ) {
            return false;
        }

        $array_id = $context !== null
            ? ExpressionIdentifier::getExtendedVarId($expr->var, $context->self, $statements_source)
            : null;

        return $array_id === null || !isset($context->condition_read_var_ids[$array_id]);
    }

    private static function reportStringIncrement(
        ?StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        ?string $message,
    ): void {
        if ($message !== null && $statements_source) {
            IssueBuffer::maybeAdd(
                new StringIncrement($message, new CodeLocation($statements_source, $operand)),
                $statements_source->getSuppressedIssues(),
            );
        }
    }

    /**
     * A template whose bound is only ints and floats is the sum of the results for each of them, and an array-key
     * is an int or a string
     *
     * @psalm-pure
     * @return list<Atomic>
     */
    private static function expandNumericTemplates(Union $type): array
    {
        $parts = [];

        foreach ($type->getAtomicTypes() as $part) {
            if ($part instanceof TTemplateParam && self::isNumeric($part->as)) {
                foreach ($part->as->getAtomicTypes() as $bound_part) {
                    $parts[] = $bound_part;
                }
            } elseif ($part instanceof TArrayKey) {
                $parts[] = new TInt($part->from_docblock);
                $parts[] = new TString($part->from_docblock);
            } else {
                $parts[] = $part;
            }
        }

        return $parts;
    }

    /**
     * @psalm-pure
     */
    private static function mayBeNumericString(Atomic $part): bool
    {
        return $part instanceof TString
            && !$part instanceof TClassString
            && (!$part instanceof TLiteralString || is_numeric($part->value));
    }

    /**
     * The 0 PHP converts null or false to next to an int, a float, null or false, of the same type as a number next to
     * it so that no int and float are mixed. Not for a null or a false the type of the operand says to ignore
     * (`@psalm-ignore-nullable-return`, `@psalm-ignore-falsable-return`)
     *
     * @psalm-pure
     */
    private static function getZeroNextTo(Atomic $part, Atomic $other_part, Union $type): ?Atomic
    {
        if (!($part instanceof TNull && !$type->ignore_nullable_issues)
            && !($part instanceof TFalse && !$type->ignore_falsable_issues)
        ) {
            return null;
        }

        return match (true) {
            $other_part instanceof TInt, $other_part instanceof TNull, $other_part instanceof TFalse
                => new TLiteralInt(0),
            $other_part instanceof TFloat => new TLiteralFloat(0.0),
            default => null,
        };
    }

    /**
     * @psalm-pure
     */
    private static function isIncrementOrDecrement(PhpParser\Node $operation): bool
    {
        return $operation instanceof PhpParser\Node\Expr\PostInc
            || $operation instanceof PhpParser\Node\Expr\PreInc
            || $operation instanceof PhpParser\Node\Expr\PostDec
            || $operation instanceof PhpParser\Node\Expr\PreDec
            || $operation->getAttribute(IncDecExpressionAnalyzer::INC_DEC_ATTRIBUTE) === true;
    }

    /**
     * Whether the type is the one of an array key: an `array-key`, or an int other than a literal and a string
     *
     * @psalm-pure
     */
    private static function isArrayKey(Union $type): bool
    {
        if ($type->hasArrayKey()) {
            return true;
        }

        $has_int = false;
        $has_string = false;

        foreach ($type->getAtomicTypes() as $part) {
            $has_int = $has_int || ($part instanceof TInt && !$part instanceof TLiteralInt);
            $has_string = $has_string || $part instanceof TString;
        }

        return $has_int && $has_string;
    }

    /**
     * @psalm-pure
     */
    public static function isBitwiseOperator(PhpParser\Node $operation): bool
    {
        return $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor;
    }

    /**
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function expandDisjointShapes(array $parts): array
    {
        $expanded_parts = [];

        foreach ($parts as $part) {
            if ($part instanceof TKeyedArray && $part->disjoint_shapes !== null) {
                foreach ($part->disjoint_shapes as $shape) {
                    $expanded_parts[] = $shape;
                }
            } else {
                $expanded_parts[] = $part;
            }
        }

        return $expanded_parts;
    }

    /**
     * In a loop, `++`, `--`, `+=` and `-=` make a single literal an unbounded range, as the next iterations go further.
     * Several literals are the values the passes over the loop combined: they are shifted as the range they span,
     * which the loop analysis widens if the iterations keep shifting it.
     *
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getLiteralIntsAsRange(array $parts): array
    {
        $other_parts = [];
        $min = null;
        $max = null;

        foreach ($parts as $part) {
            if ($part instanceof TLiteralInt && $part->value !== PHP_INT_MIN && $part->value !== PHP_INT_MAX) {
                $min = $min === null ? $part->value : min($min, $part->value);
                $max = $max === null ? $part->value : max($max, $part->value);
            } else {
                $other_parts[] = $part;
            }
        }

        if ($min === null || $max === null || $min === $max) {
            return $parts;
        }

        $other_parts[] = new TIntRange($min, $max);

        return $other_parts;
    }

    /**
     * The atomic types of both operands that are computed one by one with each other. Past the literal limit, the
     * results of the pairs of literals would widen to a type that says little about them, after computing every pair:
     * the literals are computed as the ranges they span instead
     *
     * @return array{list<Atomic>, list<Atomic>}
     */
    private static function getOperandsParts(
        Union $left_type,
        Union $right_type,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        ?Context $context,
    ): array {
        $right_parts = self::getOperandParts($right_type, $right, $parent, $context);
        $left_parts = self::getOperandParts($left_type, $left, $parent, $context);

        if (!self::givesMoreLiteralsThanTheLimit($parent, $left_parts, $right_parts)) {
            return [$left_parts, $right_parts];
        }

        Perf\Collector::cap('arithmetic.literal_results');

        return [self::getLiteralIntsAsRange($left_parts), self::getLiteralIntsAsRange($right_parts)];
    }

    /**
     * Whether a `+`, `-` or `*` of the literal ints of the operands gives more ints than a union keeps as literals,
     * none of them past the bounds of an int: the range of the results is then the one the ranges of the literals give
     *
     * @param list<Atomic> $left_parts
     * @param list<Atomic> $right_parts
     * @psalm-pure
     */
    private static function givesMoreLiteralsThanTheLimit(
        PhpParser\Node $parent,
        array $left_parts,
        array $right_parts,
    ): bool {
        if (!$parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
            && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Minus
            && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Mul
        ) {
            return false;
        }

        $left_values = self::getLiteralIntValues($left_parts);
        $right_values = self::getLiteralIntValues($right_parts);

        if ($left_values === []
            || $right_values === []
            || count($left_values) * count($right_values) <= TypeCombiner::LITERAL_LIMIT
        ) {
            return false;
        }

        $operation = static fn(int $left_value, int $right_value): int|float => match (true) {
            $parent instanceof PhpParser\Node\Expr\BinaryOp\Plus => $left_value + $right_value,
            $parent instanceof PhpParser\Node\Expr\BinaryOp\Minus => $left_value - $right_value,
            default => $left_value * $right_value,
        };

        // the results of these operations are the furthest at the bounds of the operands: when none of those is
        // past the bounds of an int (a float), no result is
        foreach ([min($left_values), max($left_values)] as $left_value) {
            foreach ([min($right_values), max($right_values)] as $right_value) {
                if (!is_int($operation($left_value, $right_value))) {
                    return false;
                }
            }
        }

        $results = [];

        foreach ($left_values as $left_value) {
            foreach ($right_values as $right_value) {
                $results[(int) $operation($left_value, $right_value)] = true;

                if (count($results) > TypeCombiner::LITERAL_LIMIT) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<Atomic> $parts
     * @return list<int>
     * @psalm-pure
     */
    private static function getLiteralIntValues(array $parts): array
    {
        $values = [];

        foreach ($parts as $part) {
            if ($part instanceof TLiteralInt) {
                $values[] = $part->value;
            }
        }

        return $values;
    }

    /**
     * The atomic types of an operand that are computed one by one with those of the other operand
     *
     * @return list<Atomic>
     */
    private static function getOperandParts(
        Union $type,
        PhpParser\Node\Expr $operand,
        PhpParser\Node $parent,
        ?Context $context,
    ): array {
        $parts = self::expandNumericTemplates($type);

        // the shapes kept apart in an array are each added to each shape of the other
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
            $parts = self::expandDisjointShapes($parts);
        }

        // what a loop changes is not computed literal by literal: its literals and ranges are the range they span
        if (count($parts) < 2
            || $context === null
            || !$context->inside_loop
            || !self::isChangeableByLoop($operand, $context)
        ) {
            return $parts;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Minus
        ) {
            $parts = self::getLiteralIntsAsRange($parts);
        }

        return self::getIntRangesAndLiteralsAsRange($parts);
    }

    /**
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getIntRangesAndLiteralsAsRange(array $parts): array
    {
        $other_parts = [];
        $ints = [];
        $has_range = false;

        foreach ($parts as $part) {
            if ($part instanceof TIntRange || $part instanceof TLiteralInt) {
                $ints[] = $part;
                $has_range = $has_range || $part instanceof TIntRange;
            } else {
                $other_parts[] = $part;
            }
        }

        if (!$has_range || count($ints) < 2) {
            return $parts;
        }

        $min = null;
        $max = null;
        foreach ($ints as $i => $int) {
            $range = TIntRange::convertToIntRange($int);
            $min = $i === 0 ? $range->min_bound : TIntRange::getNewLowestBound($min, $range->min_bound);
            $max = $i === 0 ? $range->max_bound : TIntRange::getNewHighestBound($max, $range->max_bound);
        }

        $other_parts[] = new TIntRange($min, $max);

        return $other_parts;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     * @param array<string, Atomic> $literal_results
     */
    private static function combineLiteralResults(array &$literal_results, ?Union &$result_type): void
    {
        if ($literal_results === []) {
            return;
        }

        // the result comes first, as when each literal is combined into it: past the literal limit, the literals it
        // widens by are the ones seen first
        $result_type = $result_type === null
            ? TypeCombiner::combine(array_values($literal_results))
            : Type::combineUnionTypes($result_type, new Union(array_values($literal_results)));
        $literal_results = [];
    }

    /**
     * Whether the operation throws for every value of its right operand, whatever the left one is
     *
     * @psalm-pure
     */
    private static function alwaysThrows(PhpParser\Node $operation, Union $right_type): bool
    {
        return self::isDivisionByZero($operation, $right_type) || self::isNegativeShift($operation, $right_type);
    }

    /**
     * `/` by 0 and `%` by anything that converts to the int 0 throw, whatever the dividend is
     *
     * @psalm-pure
     */
    private static function isDivisionByZero(PhpParser\Node $operation, Union $divisor): bool
    {
        $is_mod = $operation instanceof PhpParser\Node\Expr\BinaryOp\Mod;

        if (!$is_mod && !$operation instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            return false;
        }

        foreach ($divisor->getAtomicTypes() as $atomic) {
            $atomic = self::getLiteralNumber($atomic) ?? $atomic;
            $is_zero = match (true) {
                $atomic instanceof TLiteralInt => $atomic->value === 0,
                $atomic instanceof TIntRange => $atomic->min_bound === 0 && $atomic->max_bound === 0,
                $atomic instanceof TLiteralFloat => $is_mod
                    ? LiteralCast::toInt($atomic->value) === 0
                    : $atomic->value === 0.0,
                default => false,
            };

            if (!$is_zero) {
                return false;
            }
        }

        return true;
    }

    /**
     * `<<` and `>>` by a negative number throw, whatever the left operand is
     *
     * @psalm-pure
     */
    private static function isNegativeShift(PhpParser\Node $operation, Union $shift): bool
    {
        if (!$operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
            && !$operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight
        ) {
            return false;
        }

        foreach ($shift->getAtomicTypes() as $atomic) {
            $atomic = self::getLiteralNumber($atomic) ?? $atomic;
            $max = match (true) {
                $atomic instanceof TLiteralInt => $atomic->value,
                $atomic instanceof TIntRange => $atomic->max_bound,
                $atomic instanceof TLiteralFloat => LiteralCast::toInt($atomic->value),
                default => null,
            };

            if ($max === null || $max >= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function isNumeric(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $part) {
            if (!$part instanceof TInt && !$part instanceof TFloat) {
                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-pure
     */
    private static function getNumericalType(int|float $result): Union
    {
        if (is_int($result)) {
            return Type::getInt(false, $result);
        }

        return Type::getFloat($result);
    }

    /**
     * The number a literal is in arithmetic, null for what is not the literal of a number
     *
     * @psalm-pure
     */
    private static function getLiteralNumber(Atomic $part): TLiteralInt|TLiteralFloat|null
    {
        if ($part instanceof TLiteralInt || $part instanceof TLiteralFloat) {
            return $part;
        }

        if (!$part instanceof TLiteralString || !is_numeric($part->value)) {
            return null;
        }

        // a digit string outside the int range is a float in arithmetic
        $number = +$part->value;

        return is_int($number) ? new TLiteralInt($number) : new TLiteralFloat($number);
    }

    /**
     * Combines the result for an atomic type of each operand into the result collected so far
     *
     * @param array<string, Atomic> $literal_results the results of pairs of literals not combined into the result yet
     * @param ?bool $computes_literal_pairs whether pairs of literals are computed, the same for every pair
     * @return bool whether the result is mixed, whatever the other atomic types are
     * @psalm-suppress ComplexMethod Unavoidably complex method.
     */
    private static function analyzeOperands(
        ?StatementsSource $statements_source,
        ?Codebase $codebase,
        Config $config,
        ?Context $context,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        Union $left_type,
        Union $right_type,
        Atomic $left_type_part,
        Atomic $right_type_part,
        bool $is_left_key,
        bool $is_right_key,
        ?string &$invalid_left_message,
        ?string &$invalid_right_message,
        bool &$has_valid_left_operand,
        bool &$has_valid_right_operand,
        ?string &$string_increment_message,
        array &$literal_results,
        ?bool &$computes_literal_pairs,
        ?Union &$result_type,
    ): bool {
        // null counts as 0.0 when the other operand is a float
        if ($right_type_part instanceof TFloat
            && $left->getAttribute(self::NULL_AS_ZERO) === true
            && !self::isIntegerOperator($parent)
        ) {
            $left_type_part = new TLiteralFloat(0.0);
        }

        $left_zero = null;
        $right_zero = null;

        // null and false are 0 next to a number (their operands are reported), and `++` and `--` leave them as they are
        if (!self::isIncrementOrDecrement($parent)) {
            $left_zero = self::getZeroNextTo($left_type_part, $right_type_part, $left_type);
            $right_zero = self::getZeroNextTo($right_type_part, $left_type_part, $right_type);

            // adding or subtracting that 0 leaves the other operand as it is, whatever a loop does to it
            $kept_type_part = match (true) {
                $right_zero !== null && $left_zero === null
                    && ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
                        || $parent instanceof PhpParser\Node\Expr\BinaryOp\Minus) => $left_type_part,
                $left_zero !== null && $right_zero === null
                    && $parent instanceof PhpParser\Node\Expr\BinaryOp\Plus => $right_type_part,
                default => null,
            };

            // an ignored null or false is left to the operation
            if ($kept_type_part !== null && !$kept_type_part instanceof TNull && !$kept_type_part instanceof TFalse) {
                $result_type = Type::combineUnionTypes(new Union([$kept_type_part]), $result_type);
                $has_valid_left_operand = true;
                $has_valid_right_operand = true;

                return false;
            }

            // multiplying a number by that 0 gives 0, whatever a loop does to the number
            $multiplied_type_part = match (true) {
                !$parent instanceof PhpParser\Node\Expr\BinaryOp\Mul => null,
                $right_zero !== null && $left_zero === null => $left_type_part,
                $left_zero !== null && $right_zero === null => $right_type_part,
                default => null,
            };

            if ($multiplied_type_part instanceof TInt || $multiplied_type_part instanceof TFloat) {
                $result_type = Type::combineUnionTypes(
                    new Union([$multiplied_type_part instanceof TInt ? new TLiteralInt(0) : new TLiteralFloat(0.0)]),
                    $result_type,
                );
                $has_valid_left_operand = true;
                $has_valid_right_operand = true;

                return false;
            }

            $left_type_part = $left_zero ?? $left_type_part;
            $right_type_part = $right_zero ?? $right_type_part;
        }

        $are_bitwise_strings = $left_type_part instanceof TString
            && $right_type_part instanceof TString
            && self::isBitwiseOperator($parent);

        if (!$are_bitwise_strings
            && ($left_number = self::getLiteralNumber($left_type_part)) !== null
            && ($right_number = self::getLiteralNumber($right_type_part)) !== null
            // we don't try to do arithmetics on what a loop can change in loops: variables, items, properties. The 0 of
            // a null or a false is the same whatever the loop does to its operand
            && ($left_zero !== null || $right_zero !== null
                ? $context === null
                    || $context->inside_loop === false
                    || (($left_zero !== null || !self::isChangeableByLoop($left, $context))
                        && ($right_zero !== null || !self::isChangeableByLoop($right, $context)))
                : ($computes_literal_pairs ??= $context === null
                    || $context->inside_loop === false
                    || (!self::isChangeableByLoop($left, $context) && !self::isChangeableByLoop($right, $context))))
        ) {
            // get_class is fine here because both classes are final.
            if ($left_number::class !== $right_number::class) {
                self::reportStrictOperands($statements_source, $config, $parent, 'ints and floats');
            }

            // time for some arithmetic!
            $calculated_type = self::arithmeticOperation($parent, $left_number->value, $right_number->value);

            if ($calculated_type) {
                // combined into the result once for all the pairs of literals: combining each one into the result
                // collected so far goes through all of it every time
                foreach ($calculated_type->getAtomicTypes() as $key => $calculated_type_part) {
                    $literal_results[$key] = $calculated_type_part;
                }

                // the result keeps no more literals than the literal limit of the combination
                if (count($literal_results) >= TypeCombiner::LITERAL_LIMIT) {
                    self::combineLiteralResults($literal_results, $result_type);
                }

                $has_valid_left_operand = true;
                $has_valid_right_operand = true;

                return false;
            }
        }

        if ($left_type_part instanceof TTypeVariable || $right_type_part instanceof TTypeVariable) {
            self::combineLiteralResults($literal_results, $result_type);

            // a type-variable operand flows through to the result and is
            // constrained from above to int|float
            foreach ([$left_type_part, $right_type_part] as $operand_type_part) {
                if ($operand_type_part instanceof TTypeVariable) {
                    $result_type = Type::combineUnionTypes(
                        new Union([$operand_type_part]),
                        $result_type,
                    );

                    if ($statements_source instanceof StatementsAnalyzer) {
                        $statements_source->type_variable_tracker->addBounds(
                            [],
                            [[
                                $operand_type_part->name,
                                new TemplateBound(new Union([new TInt(), new TFloat()])),
                            ],
                            ],
                            new CodeLocation($statements_source, $parent),
                        );
                    }
                }
            }

            $has_valid_left_operand = true;
            $has_valid_right_operand = true;

            return false;
        }

        if ($left_type_part instanceof TNull
            || $right_type_part instanceof TNull
            || $left_type_part instanceof TFalse
            || $right_type_part instanceof TFalse
        ) {
            // null and false are handled above, but the result with a bool is still an int
            $other_type_part = $left_type_part instanceof TNull || $left_type_part instanceof TFalse
                ? $right_type_part
                : $left_type_part;

            if ($other_type_part instanceof TBool && !$other_type_part instanceof TFalse) {
                $result_type = Type::combineUnionTypes(
                    self::getResultOfInts($context, $left, $right, $parent, new TInt(), new TInt()),
                    $result_type,
                );
            }

            return false;
        }

        // the results that follow are combined one by one, after those of the literals
        self::combineLiteralResults($literal_results, $result_type);

        // a bitwise operation on two strings works on their bytes
        if ($are_bitwise_strings) {
            $result_type = Type::combineUnionTypes(Type::getString(), $result_type);

            $has_valid_left_operand = true;
            $has_valid_right_operand = true;

            return false;
        }

        $is_increment = $parent instanceof PhpParser\Node\Expr\PostInc || $parent instanceof PhpParser\Node\Expr\PreInc;
        if ($left_type_part instanceof TString
            && $right_type_part instanceof TInt
            && ($is_increment
                || $parent instanceof PhpParser\Node\Expr\PostDec
                || $parent instanceof PhpParser\Node\Expr\PreDec
            )
        ) {
            $literal_value = $left_type_part instanceof TLiteralString ? $left_type_part->value : null;
            if ($left_type_part instanceof TNumericString || ($literal_value !== null && is_numeric($literal_value))) {
                $new_result_type = new Union(
                    [new TFloat(), new TInt()],
                    ['from_calculation' => true],
                );
            } elseif ($is_increment) {
                $new_result_type = Type::getNonEmptyString();
                $string_increment_message ??= match (true) {
                    $literal_value === '' => PhpDeprecations::getDeprecatedSinceMessage(
                        'Incrementing an empty string',
                        8_03_00,
                        null,
                    ),
                    $literal_value !== null && !preg_match('/^[a-zA-Z0-9]+$/', $literal_value)
                        => PhpDeprecations::getDeprecatedSinceMessage(
                            'Incrementing a non-alphanumeric string',
                            8_03_00,
                            null,
                        ),
                    default => PhpDeprecations::getDeprecatedSinceMessage(
                        'Incrementing a non-numeric string',
                        8_05_00,
                        'str_increment()',
                    ),
                };
            } else {
                // '' becomes -1, and the other non-numeric strings stay the same
                $new_result_type = match (true) {
                    $literal_value === '' => Type::getInt(false, -1),
                    $literal_value !== null => new Union([$left_type_part]),
                    default => new Union([$left_type_part, new TInt(), new TFloat()], ['from_calculation' => true]),
                };
                $string_increment_message ??= $literal_value === ''
                    ? PhpDeprecations::getDeprecatedSinceMessage('Decrementing an empty string', 8_03_00, null)
                    : PhpDeprecations::getDeprecatedSinceMessage('Decrementing a non-numeric string', 8_03_00, null)
                        . ', as it has no effect';
            }

            $result_type = Type::combineUnionTypes($new_result_type, $result_type);

            $has_valid_left_operand = true;
            $has_valid_right_operand = true;

            return false;
        }

        if ($left_type_part instanceof TTemplateParam
            && $right_type_part instanceof TTemplateParam
        ) {
            $combined_type = Type::combineUnionTypes(
                $left_type_part->as,
                $right_type_part->as,
            );

            $combined_atomic_types = array_values($combined_type->getAtomicTypes());

            if (count($combined_atomic_types) <= 2) {
                $left_type_part = $combined_atomic_types[0];
                $right_type_part = $combined_atomic_types[1] ?? $combined_atomic_types[0];
            }
        }

        if ($left_type_part instanceof TMixed || $right_type_part instanceof TMixed) {
            if ($statements_source instanceof StatementsAnalyzer && $context) {
                $statements_source->countMixed($context, true);
            }

            if ($left_type_part instanceof TMixed) {
                self::reportMixedOperand($statements_source, $left, 'Left operand cannot be mixed');
            } else {
                self::reportMixedOperand($statements_source, $right, 'Right operand cannot be mixed');
            }

            $from_loop_isset = (!($left_type_part instanceof TMixed) || $left_type_part->from_loop_isset)
                && (!($right_type_part instanceof TMixed) || $right_type_part->from_loop_isset);

            $result_type = Type::getMixed($from_loop_isset);

            return true;
        }

        if ($left_type_part instanceof TTemplateParam || $right_type_part instanceof TTemplateParam) {
            if ($left_type_part instanceof TTemplateParam
                && !$left_type_part->as->isInt()
                && !$left_type_part->as->isFloat()
            ) {
                self::reportMixedOperand($statements_source, $left, 'Left operand cannot be a non-numeric template');
            } elseif ($right_type_part instanceof TTemplateParam
                && !$right_type_part->as->isInt()
                && !$right_type_part->as->isFloat()
            ) {
                self::reportMixedOperand($statements_source, $right, 'Right operand cannot be a non-numeric template');
            }

            return false;
        }

        if ($statements_source instanceof StatementsAnalyzer && $context) {
            $statements_source->countMixed($context, false);
        }

        $left_is_array = $left_type_part instanceof TArray || $left_type_part instanceof TKeyedArray;
        $right_is_array = $right_type_part instanceof TArray || $right_type_part instanceof TKeyedArray;

        if ($left_is_array && $right_is_array) {
            if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                $result_type = Type::combineUnionTypes(
                    self::addArrays($codebase, $left_type_part, $right_type_part),
                    $result_type,
                    $codebase,
                );

                return false;
            }
        } elseif ($left_is_array) {
            $invalid_right_message ??= 'Cannot add an array to a non-array ' . (string) $right_type_part;
            $has_valid_left_operand = true;

            return false;
        } elseif ($right_is_array) {
            $invalid_left_message ??= 'Cannot add an array to a non-array ' . (string) $left_type_part;
            $has_valid_right_operand = true;

            return false;
        }

        $left_is_gmp = $left_type_part instanceof TNamedObject && strtolower($left_type_part->value) === 'gmp';
        $right_is_gmp = $right_type_part instanceof TNamedObject && strtolower($right_type_part->value) === 'gmp';

        if ($left_is_gmp || $right_is_gmp) {
            $other_type_part = $left_is_gmp ? $right_type_part : $left_type_part;

            if (($left_is_gmp && $right_is_gmp) || $other_type_part->isNumericType()) {
                $result_type = Type::combineUnionTypes(
                    new Union([new TNamedObject('GMP')]),
                    $result_type,
                );
            } else {
                if ($statements_source) {
                    IssueBuffer::maybeAdd(
                        new InvalidOperand(
                            'Cannot add GMP to non-numeric type',
                            new CodeLocation($statements_source, $parent),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            }

            return false;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Minus
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Mul
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Div
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Mod
            || $parent instanceof PhpParser\Node\Expr\BinaryOp\Pow
        ) {
            $overloading_operand = null;
            foreach (self::OPERATOR_OVERLOADING_CLASSES as $class_lc => $class_name) {
                if ($left_type_part instanceof TNamedObject && strtolower($left_type_part->value) === $class_lc) {
                    $overloading_operand = [$class_name, $right_type_part];
                    break;
                }

                if ($right_type_part instanceof TNamedObject && strtolower($right_type_part->value) === $class_lc) {
                    $overloading_operand = [$class_name, $left_type_part];
                    break;
                }
            }

            if ($overloading_operand !== null) {
                [$operator_class, $other_operand_type] = $overloading_operand;

                if ($other_operand_type instanceof TInt
                    || $other_operand_type instanceof TNumericString
                    || $other_operand_type instanceof TLiteralString && is_numeric($other_operand_type->value)
                    || $other_operand_type instanceof TNamedObject
                        && strtolower($other_operand_type->value) === strtolower($operator_class)
                ) {
                    $result_type = Type::combineUnionTypes(
                        new Union([new TNamedObject($operator_class)]),
                        $result_type,
                    );
                } else {
                    if ($statements_source) {
                        IssueBuffer::maybeAdd(
                            new InvalidOperand(
                                "Cannot add {$operator_class} to {$other_operand_type->getId()}",
                                new CodeLocation($statements_source, $parent),
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }
                }

                return false;
            }
        }

        $left_type_part = self::getLiteralNumber($left_type_part) ?? $left_type_part;
        $right_type_part = self::getLiteralNumber($right_type_part) ?? $right_type_part;

        if ($left_type_part->isNumericType() && $right_type_part->isNumericType()) {
            $has_valid_right_operand = true;
            $has_valid_left_operand = true;

            if ($left_type_part instanceof TInt && $right_type_part instanceof TInt) {
                $new_result_type = self::getResultOfInts(
                    $context,
                    $left,
                    $right,
                    $parent,
                    $left_type_part,
                    $right_type_part,
                );
            } else {
                $has_float = $left_type_part instanceof TFloat || $right_type_part instanceof TFloat;

                if (!$left_type_part instanceof TFloat || !$right_type_part instanceof TFloat) {
                    self::reportStrictOperands(
                        $statements_source,
                        $config,
                        $parent,
                        $has_float && ($left_type_part instanceof TInt || $right_type_part instanceof TInt)
                            ? 'ints and floats'
                            : 'numeric types together',
                    );
                }

                $new_result_type = self::getResultOfNumbers(
                    $context,
                    $left,
                    $right,
                    $parent,
                    $left_type_part,
                    $right_type_part,
                );
            }

            $result_type = Type::combineUnionTypes($new_result_type, $result_type);

            return false;
        }

        // a bool, which `++` and `--` leave as it is, and a string that may be numeric give a number too. The string of
        // an array key is left out: PHP turns the integer-like keys into ints
        if (($left_type_part->isNumericType()
                || ($left_type_part instanceof TBool && !self::isIncrementOrDecrement($parent))
                || (!$is_left_key && self::mayBeNumericString($left_type_part)))
            && ($right_type_part->isNumericType()
                || $right_type_part instanceof TBool
                || (!$is_right_key && self::mayBeNumericString($right_type_part)))
        ) {
            $result_type = Type::combineUnionTypes(
                self::getResultOfNumbers(
                    $context,
                    $left,
                    $right,
                    $parent,
                    $left_type_part,
                    $right_type_part,
                ),
                $result_type,
            );
        }

        if (!$left_type_part->isNumericType() && !$right_type_part->isNumericType()) {
            $invalid_left_message ??= 'Cannot perform a numeric operation with non-numeric types '
                . (string) $left_type_part
                . ' and ' . (string) $right_type_part;

            return false;
        }

        if ($right_type_part->isNumericType()) {
            $invalid_left_message ??= 'Cannot perform a numeric operation with a non-numeric type '
                . (string) $left_type_part;
            $has_valid_right_operand = true;
        } else {
            $invalid_right_message ??= 'Cannot perform a numeric operation with a non-numeric type '
                . (string) $right_type_part;
            $has_valid_left_operand = true;
        }

        return false;
    }

    /**
     * The sum of two arrays: the keys of the left one win
     */
    public static function addArrays(
        ?Codebase $codebase,
        TArray|TKeyedArray $left,
        TArray|TKeyedArray $right,
    ): Union {
        if ($left instanceof TKeyedArray && $right instanceof TKeyedArray) {
            $properties = $left->properties;

            foreach ($right->properties as $key => $type) {
                if (!isset($properties[$key])) {
                    // the rest of the left shape may hold the key too
                    $properties[$key] = $left->fallback_params !== null
                        && self::mayHaveKey(
                            $codebase,
                            $left->fallback_params[0],
                            $key,
                            isset($right->class_strings[$key]),
                        )
                        ? Type::combineUnionTypes($left->fallback_params[1], $type)
                        : $type;
                } elseif ($properties[$key]->possibly_undefined) {
                    $properties[$key] = self::combineValues(
                        $codebase,
                        $properties[$key],
                        $type,
                        $type->possibly_undefined,
                    );
                }
            }

            $class_strings = ($left->class_strings ?? [])
                + array_diff_key($right->class_strings ?? [], $left->properties);

            return new Union([TKeyedArray::make(
                $properties,
                $class_strings ?: null,
                self::combineFallbackParams($left->fallback_params, $right->fallback_params),
            )]);
        }

        if ($left instanceof TArray
            && !$left->isEmptyArray()
            && $right instanceof TKeyedArray
            && !$right->isGenericList()
        ) {
            // the result has every key the shape has, under it what the array had if it had it
            $properties = [];

            foreach ($right->properties as $key => $type) {
                $is_class_string = isset($right->class_strings[$key]);
                $properties[$key] = self::mayHaveKey($codebase, $left->type_params[0], $key, $is_class_string)
                    ? self::combineValues($codebase, $left->type_params[1], $type, $type->possibly_undefined)
                    : $type;
            }

            return new Union([TKeyedArray::make(
                $properties,
                $right->class_strings,
                self::combineFallbackParams($left->type_params, $right->fallback_params),
            )]);
        }

        if ($left instanceof TKeyedArray
            && !$left->isGenericList()
            && $right instanceof TArray
            && !$right->isEmptyArray()
        ) {
            // the shape's keys win, the array can only fill in those the shape may lack
            $properties = [];

            foreach ($left->properties as $key => $type) {
                $is_class_string = isset($left->class_strings[$key]);
                $properties[$key] = $type->possibly_undefined
                    && self::mayHaveKey($codebase, $right->type_params[0], $key, $is_class_string)
                    ? self::combineValues($codebase, $type, $right->type_params[1], true)
                    : $type;
            }

            return new Union([TKeyedArray::make(
                $properties,
                $left->class_strings,
                self::combineFallbackParams($left->fallback_params, $right->type_params),
            )]);
        }

        return TypeCombiner::combine([$left, $right], $codebase, true);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineValues(
        ?Codebase $codebase,
        Union $left_type,
        Union $right_type,
        bool $possibly_undefined,
    ): Union {
        return Type::combineUnionTypes(
            $left_type,
            $right_type,
            $codebase,
            false,
            true,
            TypeCombiner::LITERAL_LIMIT,
            $possibly_undefined,
        );
    }

    /**
     * @param array{Union, Union}|null $left
     * @param array{Union, Union}|null $right
     * @return array{Union, Union}|null
     * @psalm-external-mutation-free
     */
    private static function combineFallbackParams(?array $left, ?array $right): ?array
    {
        if ($left === null || $right === null) {
            return $left ?? $right;
        }

        return [
            Type::combineUnionTypes($left[0], $right[0]),
            Type::combineUnionTypes($left[1], $right[1]),
        ];
    }

    /**
     * The result for two numbers that are not both ints: at least one is a float, a string that may be numeric or a
     * bool, which PHP converts to an int
     */
    private static function getResultOfNumbers(
        ?Context $context,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        Atomic $left_type_part,
        Atomic $right_type_part,
    ): Union {
        return match (true) {
            self::isBitwiseOperator($parent) => Type::getInt(),
            self::isIntegerOperator($parent)
                || (($left_type_part instanceof TInt || $left_type_part instanceof TBool)
                    && ($right_type_part instanceof TInt || $right_type_part instanceof TBool))
                => self::getResultOfInts(
                    $context,
                    $left,
                    $right,
                    $parent,
                    $left_type_part instanceof TInt ? $left_type_part : new TInt(),
                    $right_type_part instanceof TInt ? $right_type_part : new TInt(),
                ),
            $left_type_part instanceof TFloat || $right_type_part instanceof TFloat => Type::getFloat(),
            default => new Union([new TInt(), new TFloat()]),
        };
    }

    private static function getResultOfInts(
        ?Context $context,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        PhpParser\Node $parent,
        TInt $left_type_part,
        TInt $right_type_part,
    ): Union {
        $has_range = $left_type_part instanceof TIntRange || $right_type_part instanceof TIntRange;

        // a loop is analysed a fixed number of times, which is not enough for a value that every pass shifts
        // further left: its range is not bounded by the one the passes have seen
        if ($has_range && $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft && $context?->inside_loop) {
            return Type::getInt();
        }

        if (!$has_range && ($parent instanceof VirtualPlus || $parent instanceof VirtualMinus)) {
            return new Union(
                [self::getSteppedInt($context, $left, $right, $parent, $left_type_part, $right_type_part)],
                ['from_calculation' => true],
            );
        }

        // literals that are not computed are those a loop changes: only the sign of what the next passes give is known
        if ($left_type_part instanceof TLiteralInt && $right_type_part instanceof TLiteralInt) {
            $left_value = $left_type_part->value;
            $right_value = $right_type_part->value;

            $is_positive = match (true) {
                $parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
                    => $left_value >= 0 && $right_value >= 0 && ($left_value > 0 || $right_value > 0),
                $parent instanceof PhpParser\Node\Expr\BinaryOp\Mul,
                $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr => $left_value > 0 && $right_value > 0,
                $parent instanceof PhpParser\Node\Expr\BinaryOp\Minus,
                $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor,
                $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft,
                $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight => false,
                default => null,
            };

            if ($is_positive !== null) {
                return $is_positive ? Type::getIntRange(1, null) : Type::getInt(true);
            }
        }

        if ($has_range
            && $parent instanceof PhpParser\Node\Expr\BinaryOp\Div
            && ($quotients = self::getQuotientsOfIntRanges(
                TIntRange::convertToIntRange($left_type_part),
                TIntRange::convertToIntRange($right_type_part),
            )) !== null
        ) {
            return $quotients;
        }

        return self::getResultOfIntRanges(
            $parent,
            TIntRange::convertToIntRange($left_type_part),
            TIntRange::convertToIntRange($right_type_part),
        );
    }

    /**
     * The quotients of the values of two bounded ranges with few enough of them: the range of those that are ints, and
     * a float if any is not
     *
     * @psalm-pure
     */
    private static function getQuotientsOfIntRanges(TIntRange $dividend, TIntRange $divisor): ?Union
    {
        if ($dividend->min_bound === null
            || $dividend->max_bound === null
            || $divisor->min_bound === null
            || $divisor->max_bound === null
            || ((float) $dividend->max_bound - (float) $dividend->min_bound + 1.0)
                * ((float) $divisor->max_bound - (float) $divisor->min_bound + 1.0) > TypeCombiner::LITERAL_LIMIT
        ) {
            return null;
        }

        $min_int = null;
        $max_int = null;
        $has_float = false;

        $dividend_span = $dividend->max_bound - $dividend->min_bound;
        $divisor_span = $divisor->max_bound - $divisor->min_bound;

        // offsets from the lower bounds, as incrementing the largest int would give a float
        for ($i = 0; $i <= $dividend_span; $i++) {
            for ($j = 0; $j <= $divisor_span; $j++) {
                $left = $dividend->min_bound + $i;
                $right = $divisor->min_bound + $j;

                // a division by zero throws
                if ($right === 0) {
                    continue;
                }

                $quotient = $left / $right;

                if (is_int($quotient)) {
                    $min_int = $min_int === null ? $quotient : min($min_int, $quotient);
                    $max_int = $max_int === null ? $quotient : max($max_int, $quotient);
                } else {
                    $has_float = true;
                }
            }
        }

        $types = [];

        if ($min_int !== null && $max_int !== null) {
            $types[] = $min_int === $max_int ? new TLiteralInt($min_int) : new TIntRange($min_int, $max_int);
        }

        if ($has_float) {
            $types[] = new TFloat();
        }

        return $types === [] ? null : new Union($types);
    }

    /**
     * A literal the loop changes moves further every pass in the direction of the right operand of `++`, `--`, `+=` or
     * `-=`, if that operand is a literal the loop leaves alone
     */
    private static function getSteppedInt(
        ?Context $context,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        VirtualPlus|VirtualMinus $parent,
        TInt $left_type_part,
        TInt $right_type_part,
    ): Atomic {
        if (!$left_type_part instanceof TLiteralInt
            || !$right_type_part instanceof TLiteralInt
            || self::isChangeableByLoop($right, $context, false)
        ) {
            return new TInt();
        }

        $step = $parent instanceof VirtualPlus ? $right_type_part->value : -$right_type_part->value;

        if ($step === 0) {
            return $left_type_part;
        }

        if (!is_int($step) || !$context?->inside_loop || !self::isChangeableByLoop($left, $context)) {
            return new TInt();
        }

        $bound = $left_type_part->value + $step;

        if (!is_int($bound)) {
            return new TFloat();
        }

        return $step > 0 ? new TIntRange($bound, null) : new TIntRange(null, $bound);
    }

    /**
     * Marks the result of an operation when only a docblock says what kind of value it is: `$a | $b` is a string if
     * both operands are strings, and `$a + $b` a float if one of them is
     *
     * @param ?PhpParser\Node $operation null for pow()
     */
    public static function withKindFromDocblock(
        Union $result_type,
        NodeTypeProvider $nodes,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        ?PhpParser\Node $operation = null,
    ): Union {
        $is_bitwise = $operation !== null && self::isBitwiseOperator($operation);

        if ($result_type->isNever() || (!$is_bitwise && $operation !== null && self::isIntegerOperator($operation))) {
            return $result_type;
        }

        $from_docblock = false;

        foreach ([$left, $right] as $operand) {
            $operand_type = $nodes->getType($operand);

            if ($operand_type === null) {
                continue;
            }

            if (self::isKindFromDocblock($operand, $operand_type)) {
                $from_docblock = true;
            } elseif (self::settlesKind($operand_type, $is_bitwise)) {
                return $result_type;
            }
        }

        return $from_docblock ? $result_type->setProperties(['kind_from_docblock' => true]) : $result_type;
    }

    /**
     * Whether only a docblock says what kind of value an operand is: PHP guarantees that of a cast
     *
     * @psalm-pure
     */
    public static function isKindFromDocblock(PhpParser\Node\Expr $operand, Union $type): bool
    {
        if ($type->isNever()) {
            return $type->kind_from_docblock;
        }

        return !$operand instanceof PhpParser\Node\Expr\Cast && ($type->from_docblock || $type->kind_from_docblock);
    }

    /**
     * Whether an operand gives the kind of the result whatever the other one is: a bitwise operation on a number is
     * an int, and arithmetic on a float is a float
     *
     * @psalm-pure
     */
    private static function settlesKind(Union $operand_type, bool $is_bitwise): bool
    {
        return array_all(
            $operand_type->getAtomicTypes(),
            static fn(Atomic $part): bool => $part instanceof TNamedObject
                || $part instanceof TFloat
                || ($is_bitwise
                    ? $part instanceof TInt || $part instanceof TBool || $part instanceof TNull
                    : $part instanceof TArray || $part instanceof TKeyedArray),
        );
    }

    /**
     * Operators that convert their operands to int, so their result is an int whatever the operands are
     *
     * @psalm-pure
     */
    public static function isIntegerOperator(PhpParser\Node $operation): bool
    {
        return $operation instanceof PhpParser\Node\Expr\BinaryOp\Mod
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight;
    }

    /**
     * @psalm-pure
     */
    private static function arithmeticOperation(
        PhpParser\Node $operation,
        float|int $operand1,
        float|int $operand2,
    ): ?Union {
        if (self::isIntegerOperator($operation)) {
            // PHP converts float operands of these operators to int implicitly, which raises
            // a warning/deprecation for non-representable or fractional floats
            $int1 = LiteralCast::toInt($operand1);
            $int2 = LiteralCast::toInt($operand2);

            if ($operation instanceof PhpParser\Node\Expr\BinaryOp\Mod && $int2 === 0) {
                return Type::getNever();
            }

            if ($int1 === null || $int2 === null) {
                return Type::getInt();
            }

            // a shift by a negative number always throws
            if ($int2 < 0
                && ($operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
                    || $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight)
            ) {
                return Type::getNever();
            }

            $result = match (true) {
                $operation instanceof PhpParser\Node\Expr\BinaryOp\Mod => $int1 % $int2,
                $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr => $int1 | $int2,
                $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd => $int1 & $int2,
                $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor => $int1 ^ $int2,
                $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft => $int1 << $int2,
                default => $int1 >> $int2,
            };
        } elseif ($operation instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
            $result = $operand1 + $operand2;
        } elseif ($operation instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
            $result = $operand1 - $operand2;
        } elseif ($operation instanceof PhpParser\Node\Expr\BinaryOp\Mul) {
            $result = $operand1 * $operand2;
        } elseif ($operation instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
            // zero to a negative power is INF, with a deprecation since PHP 8.4
            if ((float) $operand1 === 0.0 && $operand2 < 0) {
                return Type::getFloat();
            }

            $result = $operand1 ** $operand2;
        } elseif ($operation instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            if ($operand2 === 0 || $operand2 === 0.0) {
                return Type::getNever();
            }

            $result = $operand1 / $operand2;
        } else {
            return null;
        }

        return self::getNumericalType($result);
    }

    /**
     * Whether converting the number to an int loses nothing: it has no fraction and is in the range of an int
     *
     * @psalm-pure
     */
    public static function isExactInt(float $number): bool
    {
        return floor($number) === $number && $number >= (float) PHP_INT_MIN && $number < -(float) PHP_INT_MIN;
    }

    /**
     * The name of an operation that converts its operands to ints, null for any other
     *
     * @psalm-pure
     */
    private static function getNameOfAnOperationOnInts(PhpParser\Node $operation): ?string
    {
        if (!self::isIntegerOperator($operation)) {
            return null;
        }

        return $operation instanceof PhpParser\Node\Expr\BinaryOp\Mod ? 'a modulo operation' : 'a bitwise operation';
    }

    /**
     * Reports a null or nullable operand, and returns whether it is null
     */
    public static function reportNullOperand(
        ?StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $side,
    ): bool {
        if ($operand_type->isNull()) {
            if ($statements_source) {
                IssueBuffer::maybeAdd(
                    new NullOperand(
                        $side . ' operand cannot be null',
                        new CodeLocation($statements_source, $operand),
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            }

            return true;
        }

        if ($statements_source && $operand_type->isNullable() && !$operand_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullOperand(
                    $side . ' operand cannot be nullable, got ' . (string) $operand_type,
                    new CodeLocation($statements_source, $operand),
                ),
                $statements_source->getSuppressedIssues(),
            );
        }

        return false;
    }

    /**
     * Reports a false or falsable operand, and returns whether it is false
     */
    private static function reportFalseOperand(
        ?StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $side,
    ): bool {
        if ($operand_type->isFalse()) {
            if ($statements_source) {
                IssueBuffer::maybeAdd(
                    new FalseOperand(
                        $side . ' operand cannot be false',
                        new CodeLocation($statements_source, $operand),
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            }

            return true;
        }

        if ($statements_source && $operand_type->isFalsable() && !$operand_type->ignore_falsable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyFalseOperand(
                    $side . ' operand cannot be falsable, got ' . (string) $operand_type,
                    new CodeLocation($statements_source, $operand),
                ),
                $statements_source->getSuppressedIssues(),
            );
        }

        return false;
    }

    /**
     * Reports the first of the atomic types of an operand that the operation doesn't take, if there is one
     */
    private static function reportInvalidOperand(
        ?StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        ?string $message,
        bool $may_be_valid,
    ): void {
        if ($message === null || !$statements_source) {
            return;
        }

        $location = new CodeLocation($statements_source, $operand);

        IssueBuffer::maybeAdd(
            $may_be_valid ? new PossiblyInvalidOperand($message, $location) : new InvalidOperand($message, $location),
            $statements_source->getSuppressedIssues(),
        );
    }

    private static function reportMixedOperand(
        ?StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        string $message,
    ): void {
        if ($statements_source) {
            IssueBuffer::maybeAdd(
                new MixedOperand($message, new CodeLocation($statements_source, $operand)),
                $statements_source->getSuppressedIssues(),
            );
        }
    }

    /**
     * Reports operands of different numeric types, if the config forbids them
     */
    private static function reportStrictOperands(
        ?StatementsSource $statements_source,
        Config $config,
        PhpParser\Node $operation,
        string $operand_types,
    ): void {
        if ($statements_source
            && $config->strict_binary_operands
            && !$operation instanceof PhpParser\Node\Expr\BinaryOp\Pow
        ) {
            IssueBuffer::maybeAdd(
                new InvalidOperand(
                    'Cannot process ' . $operand_types . ' in strict binary operands mode, '
                        . 'please cast explicitly',
                    new CodeLocation($statements_source, $operation),
                ),
                $statements_source->getSuppressedIssues(),
            );
        }
    }

    /**
     * A bitwise or modulo operation converts its operands to ints, dropping the fraction of a float: reported when the
     * value is known to lose something, not when a float of unknown value might
     */
    private static function reportFloatOperand(
        StatementsSource $statements_source,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $side,
        string $operation,
    ): void {
        foreach ($operand_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TLiteralFloat && !self::isExactInt($atomic_type->value)) {
                IssueBuffer::maybeAdd(
                    new ImplicitFloatToIntCast(
                        $side . ' operand of ' . $operation . ' is converted to an int, got ' . $operand_type->getId(),
                        new CodeLocation($statements_source, $operand),
                    ),
                    $statements_source->getSuppressedIssues(),
                );

                return;
            }
        }
    }

    /**
     * What a loop can change: an operand that is a variable, an item or property of a variable the loop assigns or
     * passes to a call, and what is computed from those or from a variable the loop assigns (`$a ?? 0`,
     * `max($a, 0)`). What only selects between values (the condition of `$a ? 1 : 2`) doesn't count.
     */
    public static function isChangeableByLoop(PhpParser\Node $expr, ?Context $context, bool $is_operand = true): bool
    {
        if ($expr instanceof PhpParser\Node\Expr\Variable) {
            // a variable still holding what this pass assigned it, of a value the loop doesn't change
            if (is_string($expr->name)
                && $context?->loop_scope !== null
                && isset($context->loop_scope->pass_assigned_types['$' . $expr->name])
                && ($context->vars_in_scope['$' . $expr->name] ?? null)
                    === $context->loop_scope->pass_assigned_types['$' . $expr->name]
            ) {
                return false;
            }

            return $is_operand
                || !is_string($expr->name)
                || $context?->loop_scope === null
                || isset($context->loop_scope->assigned_root_var_ids['$' . $expr->name]);
        }

        if (!$expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            && !$expr instanceof PhpParser\Node\Expr\PropertyFetch
            && !$expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            $selector = null;

            if ($expr instanceof PhpParser\Node\Expr\Match_
                || ($expr instanceof PhpParser\Node\Expr\Ternary && $expr->if !== null)
            ) {
                $selector = 'cond';
            } elseif ($expr instanceof PhpParser\Node\MatchArm) {
                $selector = 'conds';
            }

            foreach ($expr->getSubNodeNames() as $sub_node_name) {
                if ($sub_node_name === $selector) {
                    continue;
                }

                /** @var mixed $sub_nodes */
                $sub_nodes = $expr->{$sub_node_name};

                /** @var mixed $sub_node */
                foreach (is_array($sub_nodes) ? $sub_nodes : [$sub_nodes] as $sub_node) {
                    if ($sub_node instanceof PhpParser\Node
                        && self::isChangeableByLoop($sub_node, $context, false)
                    ) {
                        return true;
                    }
                }
            }

            return false;
        }

        $root_var_id = $context !== null ? ExpressionIdentifier::getRootVarId($expr, $context->self) : null;

        if ($root_var_id === null || $context?->loop_scope === null) {
            return true;
        }

        // passing `$a` to a call or assigning `$a->b` changes what `$a->b->c` reads
        while (!isset($context->loop_scope->assigned_root_var_ids[$root_var_id])) {
            $property_separator = strrpos($root_var_id, '->');

            if ($property_separator === false) {
                return false;
            }

            $root_var_id = substr($root_var_id, 0, $property_separator);
        }

        return true;
    }

    /**
     * The values `&`, `|` or `^` of non-negative literal ints can give: their bits are those of the operands, so
     * unlike other arithmetic they can't grow from one pass of a loop to the next, and are computed in loops too
     * (e.g. a capability mask built with `$mask |= ...` stays a mask). Null for other operations or operands, and
     * for more values than a union keeps.
     *
     * @psalm-pure
     */
    private static function getBitwiseResultOfNonNegativeLiterals(
        PhpParser\Node $parent,
        Union $left_type,
        Union $right_type,
    ): ?Union {
        if (!self::isBitwiseOperator($parent)) {
            return null;
        }

        $left_values = self::getNonNegativeLiteralInts($left_type);
        $right_values = self::getNonNegativeLiteralInts($right_type);
        if ($left_values === null || $right_values === null) {
            return null;
        }

        $values = [];
        foreach ($left_values as $left_value) {
            foreach ($right_values as $right_value) {
                if ($parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr) {
                    $values[$left_value | $right_value] = true;
                } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd) {
                    $values[$left_value & $right_value] = true;
                } else {
                    $values[$left_value ^ $right_value] = true;
                }
            }
        }

        // as many literals as Type::combineUnionTypes() keeps: beyond that, the operation gives an int
        if (count($values) > TypeCombiner::LITERAL_LIMIT) {
            Perf\Collector::cap('literals.bitwise');

            return null;
        }

        $atomics = [];
        foreach ($values as $value => $_) {
            $atomics[] = new TLiteralInt($value);
        }

        return new Union($atomics);
    }

    /**
     * @return non-empty-list<int<0, max>>|null
     * @psalm-pure
     */
    private static function getNonNegativeLiteralInts(Union $type): ?array
    {
        $values = [];
        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralInt || $atomic->value < 0) {
                return null;
            }

            $values[] = $atomic->value;
        }

        return $values;
    }

    /**
     * The range `&`, `|`, `^` or `<<` of two non-negative ranges can give, or null when it can't be bounded
     * (an operand may be negative, or the result may overflow).
     *
     * @psalm-pure
     */
    private static function getBitwiseResultOfNonNegativeRanges(
        PhpParser\Node $parent,
        TIntRange $left_type_part,
        TIntRange $right_type_part,
    ): ?Union {
        $left_max = $left_type_part->max_bound;
        $right_max = $right_type_part->max_bound;

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd) {
            // the result has only bits of a non-negative operand, so neither the sign bit nor more than its maximum
            if (!$left_type_part->isPositiveOrZero()) {
                if (!$right_type_part->isPositiveOrZero()) {
                    return null;
                }

                $max = $right_max;
            } elseif (!$right_type_part->isPositiveOrZero() || $right_max === null) {
                $max = $left_max;
            } else {
                $max = $left_max === null ? $right_max : min($left_max, $right_max);
            }

            return $max === 0 ? Type::getInt(false, 0) : Type::getIntRange(0, $max);
        }

        if (!$left_type_part->isPositiveOrZero() || !$right_type_part->isPositiveOrZero()) {
            return null;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft) {
            // shifting by 63 or more gives 0 or overflows into the sign bit
            if ($left_max === null || $right_max === null || $right_max > 62 || $left_max > PHP_INT_MAX >> $right_max) {
                return null;
            }

            return Type::getIntRange(
                $left_type_part->min_bound << $right_type_part->min_bound,
                $left_max << $right_max,
            );
        }

        if ($left_max === null || $right_max === null) {
            return null;
        }

        // the result has at most as many bits as the wider operand
        $max = max($left_max, $right_max);
        $bits = 0;
        while ($max > 0) {
            $max >>= 1;
            $bits++;
        }

        return Type::getIntRange(0, $bits === 63 ? PHP_INT_MAX : (1 << $bits) - 1);
    }

    /**
     * @psalm-pure
     */
    private static function getResultOfIntRanges(PhpParser\Node $parent, TIntRange $left, TIntRange $right): Union
    {
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            //can't assume an int range will stay int after division
            return new Union([new TInt(), new TFloat()]);
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Mod) {
            return self::getModOfIntRanges($left, $right);
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight) {
            //really complex to calculate
            return Type::getInt();
        }

        if (self::isIntegerOperator($parent)) {
            return self::getBitwiseResultOfNonNegativeRanges($parent, $left, $right) ?? Type::getInt();
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Mul) {
            return self::getProductOfIntRanges($left, $right);
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
            return self::getPowOfIntRanges($left, $right);
        }

        // an unbounded operand side is at most PHP_INT_MAX or at least PHP_INT_MIN
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
            //for Minus, we have to assume the min is the min from first range minus the max from the second
            $has_min = $left->min_bound !== null && $right->max_bound !== null;
            $min = ($left->min_bound ?? PHP_INT_MIN) - ($right->max_bound ?? PHP_INT_MAX);
            //and the max is the max from first range minus the min from the second
            $has_max = $left->max_bound !== null && $right->min_bound !== null;
            $max = ($left->max_bound ?? PHP_INT_MAX) - ($right->min_bound ?? PHP_INT_MIN);
        } else {
            $has_min = $left->min_bound !== null && $right->min_bound !== null;
            $min = ($left->min_bound ?? PHP_INT_MIN) + ($right->min_bound ?? PHP_INT_MIN);
            $has_max = $left->max_bound !== null && $right->max_bound !== null;
            $max = ($left->max_bound ?? PHP_INT_MAX) + ($right->max_bound ?? PHP_INT_MAX);
        }

        return self::getCalculatedIntRange(
            $has_min && is_int($min) ? $min : null,
            $has_max && is_int($max) ? $max : null,
            !is_int($min) || !is_int($max),
        );
    }

    /**
     * @psalm-pure
     */
    private static function getProductOfIntRanges(TIntRange $left_type_part, TIntRange $right_type_part): Union
    {
        // [x1, x2] * [y1, y2] = [min(x1*y1, x1*y2, x2*y1, x2*y2), max(x1*y1, x1*y2, x2*y1, x2*y2)]
        $products = [
            self::multiplyBounds($left_type_part->min_bound, -1, $right_type_part->min_bound, -1),
            self::multiplyBounds($left_type_part->min_bound, -1, $right_type_part->max_bound, 1),
            self::multiplyBounds($left_type_part->max_bound, 1, $right_type_part->min_bound, -1),
            self::multiplyBounds($left_type_part->max_bound, 1, $right_type_part->max_bound, 1),
        ];

        $min_value = min($products);
        $max_value = max($products);

        $min_bound = is_int($min_value) ? $min_value : null;
        $max_bound = is_int($max_value) ? $max_value : null;

        // an unbounded operand side is at most PHP_INT_MAX or at least PHP_INT_MIN; the extremes are at the corners
        $left_min = $left_type_part->min_bound ?? PHP_INT_MIN;
        $left_max = $left_type_part->max_bound ?? PHP_INT_MAX;
        $right_min = $right_type_part->min_bound ?? PHP_INT_MIN;
        $right_max = $right_type_part->max_bound ?? PHP_INT_MAX;
        $may_overflow = !is_int(self::multiplyBounds($left_min, -1, $right_min, -1))
            || !is_int(self::multiplyBounds($left_min, -1, $right_max, 1))
            || !is_int(self::multiplyBounds($left_max, 1, $right_min, -1))
            || !is_int(self::multiplyBounds($left_max, 1, $right_max, 1));

        return self::getCalculatedIntRange($min_bound, $max_bound, $may_overflow);
    }

    /**
     * @param bool $may_overflow whether the result may leave the int range and be a float
     * @psalm-pure
     */
    private static function getCalculatedIntRange(?int $min_bound, ?int $max_bound, bool $may_overflow): Union
    {
        return new Union(
            [$min_bound === null && $max_bound === null ? new TInt() : new TIntRange($min_bound, $max_bound)],
            ['from_calculation' => $may_overflow],
        );
    }

    /**
     * Whether a power of ints in these ranges may leave the int range and be a float
     *
     * @psalm-pure
     */
    public static function powOfIntRangesMayOverflow(TIntRange $base, TIntRange $exponent): bool
    {
        // a positive power is the furthest from zero at a bound of the base, for the highest exponent; an unbounded
        // operand side is at most PHP_INT_MAX or at least PHP_INT_MIN
        $max_exponent = $exponent->max_bound ?? PHP_INT_MAX;
        if ($max_exponent <= 0) {
            return false;
        }

        $min_bound_power = ($base->min_bound ?? PHP_INT_MIN) ** $max_exponent;
        $max_bound_power = ($base->max_bound ?? PHP_INT_MAX) ** $max_exponent;

        return !is_int($min_bound_power) || !is_int($max_bound_power);
    }

    /**
     * Multiplies two range bounds, a null bound being the infinity of the given sign.
     * Returns INF or -INF for an infinite or overflowing product.
     *
     * @param -1|1 $infinity_sign1
     * @param -1|1 $infinity_sign2
     * @psalm-pure
     */
    private static function multiplyBounds(
        ?int $bound1,
        int $infinity_sign1,
        ?int $bound2,
        int $infinity_sign2,
    ): int|float {
        // a range bound is a value the operand can take, and zero times any value is zero
        if ($bound1 === 0 || $bound2 === 0) {
            return 0;
        }

        if ($bound1 !== null && $bound2 !== null) {
            $product = $bound1 * $bound2;

            if (is_int($product)) {
                return $product;
            }
        }

        return (($bound1 ?? $infinity_sign1) > 0) === (($bound2 ?? $infinity_sign2) > 0) ? INF : -INF;
    }

    /**
     * @psalm-pure
     */
    private static function getPowOfIntRanges(TIntRange $base, TIntRange $exponent): Union
    {
        if ($exponent->min_bound === 0 && $exponent->max_bound === 0) {
            return Type::getInt(true, 1);
        }

        if ($exponent->isNegative()) {
            return Type::getFloat();
        }

        $base_is_zero = $base->min_bound === 0 && $base->max_bound === 0;

        if (!$exponent->isPositive()) {
            // the exponent may be negative, 0 or positive
            return $base_is_zero
                ? new Union(
                    [new TFloat(), new TLiteralInt(0), new TLiteralInt(1)],
                    ['from_calculation' => true],
                )
                : new Union([new TInt(), new TFloat()]);
        }

        if ($base_is_zero) {
            return Type::getInt(true, 0);
        }

        $may_overflow = self::powOfIntRangesMayOverflow($base, $exponent);

        if ($base->isPositive()) {
            return self::getCalculatedIntRange(1, null, $may_overflow);
        }

        if ($exponent->min_bound !== $exponent->max_bound) {
            return Type::getInt(true);
        }

        if ($exponent->max_bound % 2 === 0) {
            // an even power is never negative, and is 0 only when the base is
            return self::getCalculatedIntRange($base->isNegative() ? 1 : 0, null, $may_overflow);
        }

        return $base->isNegative() ? self::getCalculatedIntRange(null, -1, $may_overflow) : Type::getInt(true);
    }

    /**
     * The result takes the sign of the dividend, and is less than the divisor in absolute value
     *
     * @psalm-pure
     */
    private static function getModOfIntRanges(TIntRange $dividend, TIntRange $divisor): Union
    {
        if ($divisor->min_bound === 0 && $divisor->max_bound === 0) {
            return Type::getNever();
        }

        if ($divisor->isPositive()) {
            $max = $divisor->max_bound === null ? null : $divisor->max_bound - 1;
        } elseif ($divisor->isNegative()) {
            // adding 1 first: PHP_INT_MIN has no opposite
            $max = $divisor->min_bound === null ? null : -($divisor->min_bound + 1);
        } else {
            return Type::getInt();
        }

        $min = $max === null ? null : -$max;

        return match (true) {
            $dividend->isPositiveOrZero() => Type::getIntRange(0, $max),
            $dividend->isNegativeOrZero() => Type::getIntRange($min, 0),
            default => Type::getIntRange($min, $max),
        };
    }

    /**
     * Reports raising 0 to a negative power, with `**` or pow(), which PHP deprecates whatever PHP version is analysed
     */
    public static function checkZeroToNegativePower(
        StatementsAnalyzer $statements_analyzer,
        Union $base,
        Union $exponent,
        PhpParser\Node $node,
    ): void {
        $base_value = $base->isSingleIntLiteral()
            ? $base->getSingleIntLiteral()->value
            : ($base->isSingleFloatLiteral() ? $base->getSingleFloatLiteral()->value : null);
        $exponent_value = $exponent->isSingleIntLiteral()
            ? $exponent->getSingleIntLiteral()->value
            : ($exponent->isSingleFloatLiteral() ? $exponent->getSingleFloatLiteral()->value : null);

        if ($base_value !== null && $exponent_value !== null && (float) $base_value === 0.0 && $exponent_value < 0) {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage('Raising 0 to a negative power', 8_04_00, 'fpow()'),
                    new CodeLocation($statements_analyzer, $node),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Whether an array of the key type may have the key of a shape: `array<string, V>` has no int key `0`
     */
    private static function mayHaveKey(
        ?Codebase $codebase,
        Union $key_type,
        int|string $key,
        bool $is_class_string = false,
    ): bool {
        // a template key stands for values not known yet
        if ($codebase === null || $key_type->hasTemplate()) {
            return true;
        }

        return UnionTypeComparator::canBeContainedBy(
            $codebase,
            new Union([
                is_int($key)
                    ? new TLiteralInt($key)
                    : ($is_class_string ? new TLiteralClassString($key) : TLiteralString::make($key)),
            ]),
            $key_type,
        );
    }
}

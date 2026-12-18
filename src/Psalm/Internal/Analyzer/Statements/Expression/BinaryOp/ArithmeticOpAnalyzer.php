<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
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
use Psalm\StatementsSource;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TArrayKey;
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
use Psalm\Type\Atomic\TNumeric;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function abs;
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
    ): void {
        $codebase = $statements_source ? $statements_source->getCodebase() : null;

        $left_type = $nodes->getType($left);
        $right_type = $nodes->getType($right);

        if ($codebase) {
            $left_type = $left_type ? TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $left_type) : null;
            $right_type = $right_type ? TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $right_type) : null;
        }

        if ($left_type && $left_type->isNever()) {
            $left_type = $right_type;
        } elseif ($right_type && $right_type->isNever()) {
            $right_type = $left_type;
        }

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

            $invalid_left_messages = [];
            $invalid_right_messages = [];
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
            $literal_results = [];

            foreach ($left_type_parts as $left_type_part) {
                foreach ($right_type_parts as $right_type_part) {
                    $candidate_result_type = self::analyzeOperands(
                        $statements_source,
                        $codebase,
                        $config,
                        $context,
                        $left,
                        $right,
                        $parent,
                        $left_type_part,
                        $right_type_part,
                        $invalid_left_messages,
                        $invalid_right_messages,
                        $has_valid_left_operand,
                        $has_valid_right_operand,
                        $string_increment_message,
                        $literal_results,
                        $result_type,
                    );

                    if ($candidate_result_type) {
                        $result_type = $candidate_result_type;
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

            if ($invalid_left_messages && $statements_source) {
                $first_left_message = $invalid_left_messages[0];

                if ($has_valid_left_operand) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidOperand(
                            $first_left_message,
                            new CodeLocation($statements_source, $left),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidOperand(
                            $first_left_message,
                            new CodeLocation($statements_source, $left),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            }

            if ($invalid_right_messages && $statements_source) {
                $first_right_message = $invalid_right_messages[0];

                if ($has_valid_right_operand) {
                    IssueBuffer::maybeAdd(
                        new PossiblyInvalidOperand(
                            $first_right_message,
                            new CodeLocation($statements_source, $right),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new InvalidOperand(
                            $first_right_message,
                            new CodeLocation($statements_source, $right),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            }

            if ($string_increment_message !== null && $statements_source) {
                IssueBuffer::maybeAdd(
                    new StringIncrement(
                        $string_increment_message,
                        new CodeLocation($statements_source, $left),
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            }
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
     * @param list<Atomic> $parts
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function expandArrayKeys(array $parts): array
    {
        $expanded_parts = [];

        foreach ($parts as $part) {
            if ($part instanceof TArrayKey) {
                $expanded_parts[] = new TInt();
                $expanded_parts[] = new TString();
            } else {
                $expanded_parts[] = $part;
            }
        }

        return $expanded_parts;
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
     * @psalm-pure
     */
    private static function isBitwiseOperator(PhpParser\Node $operation): bool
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
        } elseif (self::isBitwiseOperator($parent)) {
            // a bitwise operation on two strings gives a string, on an int and a numeric string an int
            $parts = self::expandArrayKeys($parts);
        }

        // what a loop changes is not computed literal by literal: its literals and ranges are the range they span
        if ($context === null || !$context->inside_loop || !self::isChangeableByLoop($operand, $context)) {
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

        $min = $max = null;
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
     * @param string[] $invalid_left_messages
     * @param string[] $invalid_right_messages
     * @param array<string, Atomic> $literal_results the results of pairs of literals not combined into the result yet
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
        Atomic $left_type_part,
        Atomic $right_type_part,
        array &$invalid_left_messages,
        array &$invalid_right_messages,
        bool &$has_valid_left_operand,
        bool &$has_valid_right_operand,
        ?string &$string_increment_message,
        array &$literal_results,
        ?Union &$result_type = null,
    ): ?Union {
        if (($left_type_part instanceof TLiteralInt || $left_type_part instanceof TLiteralFloat)
            && ($right_type_part instanceof TLiteralInt || $right_type_part instanceof TLiteralFloat)
            && (
                //we don't try to do arithmetics on what a loop can change in loops: variables, items, properties
                $context === null
                || $context->inside_loop === false
                || (!self::isChangeableByLoop($left, $context) && !self::isChangeableByLoop($right, $context))
            )
        ) {
            // get_class is fine here because both classes are final.
            if ($statements_source !== null
                && $config->strict_binary_operands
                && $left_type_part::class !== $right_type_part::class
                && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Pow
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidOperand(
                        'Cannot process numeric types together in strict operands mode, '.
                        'please cast explicitly',
                        new CodeLocation($statements_source, $parent),
                    ),
                    $statements_source->getSuppressedIssues(),
                );
            }

            // time for some arithmetic!
            $calculated_type = self::arithmeticOperation(
                $parent,
                $left_type_part->value,
                $right_type_part->value,
                true,
            );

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

                return null;
            }
        }

        // the other cases may replace the result collected so far rather than add to it
        self::combineLiteralResults($literal_results, $result_type);

        if ($left_type_part instanceof TTypeVariable || $right_type_part instanceof TTypeVariable) {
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

            return null;
        }

        if ($left_type_part instanceof TNull || $right_type_part instanceof TNull) {
            // null case is handled above
            return null;
        }

        if ($left_type_part instanceof TFalse || $right_type_part instanceof TFalse) {
            // null case is handled above
            return null;
        }

        // a bitwise operation on two strings works on their bytes
        if ($left_type_part instanceof TString
            && $right_type_part instanceof TString
            && self::isBitwiseOperator($parent)
        ) {
            $result_type = Type::combineUnionTypes(Type::getString(), $result_type);

            $has_valid_left_operand = true;
            $has_valid_right_operand = true;

            return null;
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

            return null;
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
                if ($statements_source) {
                    IssueBuffer::maybeAdd(
                        new MixedOperand(
                            'Left operand cannot be mixed',
                            new CodeLocation($statements_source, $left),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            } else {
                if ($statements_source) {
                    IssueBuffer::maybeAdd(
                        new MixedOperand(
                            'Right operand cannot be mixed',
                            new CodeLocation($statements_source, $right),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            }

            if ($left_type_part instanceof TMixed
                && $left_type_part->from_loop_isset
                && $parent instanceof PhpParser\Node\Expr\AssignOp\Plus
                && !$right_type_part instanceof TMixed
            ) {
                $result_type = Type::combineUnionTypes(new Union([$right_type_part]), $result_type);

                return null;
            }

            $from_loop_isset = (!($left_type_part instanceof TMixed) || $left_type_part->from_loop_isset)
                && (!($right_type_part instanceof TMixed) || $right_type_part->from_loop_isset);

            $result_type = Type::getMixed($from_loop_isset);

            return $result_type;
        }

        if ($left_type_part instanceof TTemplateParam || $right_type_part instanceof TTemplateParam) {
            if ($left_type_part instanceof TTemplateParam
                && !$left_type_part->as->isInt()
                && !$left_type_part->as->isFloat()
            ) {
                if ($statements_source) {
                    IssueBuffer::maybeAdd(
                        new MixedOperand(
                            'Left operand cannot be a non-numeric template',
                            new CodeLocation($statements_source, $left),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            } elseif ($right_type_part instanceof TTemplateParam
                && !$right_type_part->as->isInt()
                && !$right_type_part->as->isFloat()
            ) {
                if ($statements_source) {
                    IssueBuffer::maybeAdd(
                        new MixedOperand(
                            'Right operand cannot be a non-numeric template',
                            new CodeLocation($statements_source, $right),
                        ),
                        $statements_source->getSuppressedIssues(),
                    );
                }
            }

            return null;
        }

        if ($statements_source instanceof StatementsAnalyzer && $context) {
            $statements_source->countMixed($context, false);
        }

        if ($left_type_part instanceof TArray
            || $right_type_part instanceof TArray
            || $left_type_part instanceof TKeyedArray
            || $right_type_part instanceof TKeyedArray
        ) {
            if ((!$right_type_part instanceof TArray
                    && !$right_type_part instanceof TKeyedArray)
                || (!$left_type_part instanceof TArray
                    && !$left_type_part instanceof TKeyedArray)
            ) {
                if (!$left_type_part instanceof TArray
                    && !$left_type_part instanceof TKeyedArray
                ) {
                    $invalid_left_messages[] = 'Cannot add an array to a non-array ' . $left_type_part;
                } else {
                    $invalid_right_messages[] = 'Cannot add an array to a non-array ' . $right_type_part;
                }

                if ($left_type_part instanceof TArray
                    || $left_type_part instanceof TKeyedArray
                ) {
                    $has_valid_left_operand = true;
                } else {
                    $has_valid_right_operand = true;
                }

                return null;
            }

            if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                if ($left_type_part instanceof TKeyedArray
                    && $right_type_part instanceof TKeyedArray
                ) {
                    $properties = $left_type_part->properties;

                    foreach ($right_type_part->properties as $key => $type) {
                        if (!isset($properties[$key])) {
                            $properties[$key] = $type;
                        } elseif ($properties[$key]->possibly_undefined) {
                            $properties[$key] = Type::combineUnionTypes(
                                $properties[$key],
                                $type,
                                $codebase,
                                false,
                                true,
                                TypeCombiner::LITERAL_LIMIT,
                                $type->possibly_undefined,
                            );
                        }
                    }

                    // a key only the right shape has may also be one the rest of the left shape holds
                    if ($left_type_part->fallback_params !== null) {
                        $definitely_existing_mixed_right_properties = array_diff_key(
                            $right_type_part->properties,
                            $left_type_part->properties,
                        );

                        foreach ($definitely_existing_mixed_right_properties as $key => $type) {
                            $properties[$key] = self::mayHaveKey(
                                $codebase,
                                $left_type_part->fallback_params[0],
                                $key,
                                isset($right_type_part->class_strings[$key]),
                            )
                                ? Type::combineUnionTypes($left_type_part->fallback_params[1], $type)
                                : $type;
                        }
                    }

                    if ($left_type_part->fallback_params === null
                        && $right_type_part->fallback_params === null
                    ) {
                        $fallback_params = null;
                    } elseif ($left_type_part->fallback_params !== null
                        && $right_type_part->fallback_params !== null
                    ) {
                        $fallback_params = [
                            Type::combineUnionTypes(
                                $left_type_part->fallback_params[0],
                                $right_type_part->fallback_params[0],
                            ),
                            Type::combineUnionTypes(
                                $left_type_part->fallback_params[1],
                                $right_type_part->fallback_params[1],
                            ),
                        ];
                    } else {
                        $fallback_params = $left_type_part->fallback_params ?: $right_type_part->fallback_params;
                    }

                    $new_keyed_array = TKeyedArray::make(
                        $properties,
                        null,
                        $fallback_params,
                    );
                    $result_type_member = new Union([$new_keyed_array]);
                } elseif ($left_type_part instanceof TArray
                    && !$left_type_part->isEmptyArray()
                    && $right_type_part instanceof TKeyedArray
                    && !$right_type_part->isGenericList()
                ) {
                    [$left_key_type, $left_value_type] = $left_type_part->type_params;

                    // the result has every key the shape has, under it what the array had if it had it
                    $properties = [];

                    foreach ($right_type_part->properties as $key => $type) {
                        $is_class_string = isset($right_type_part->class_strings[$key]);
                        $properties[$key] = self::mayHaveKey($codebase, $left_key_type, $key, $is_class_string)
                            ? Type::combineUnionTypes(
                                $left_value_type,
                                $type,
                                $codebase,
                                false,
                                true,
                                TypeCombiner::LITERAL_LIMIT,
                                $type->possibly_undefined,
                            )
                            : $type;
                    }

                    $result_type_member = new Union([TKeyedArray::make(
                        $properties,
                        $right_type_part->class_strings,
                        $right_type_part->fallback_params === null
                            ? [$left_key_type, $left_value_type]
                            : [
                                Type::combineUnionTypes($left_key_type, $right_type_part->fallback_params[0]),
                                Type::combineUnionTypes($left_value_type, $right_type_part->fallback_params[1]),
                            ],
                    )]);
                } elseif ($left_type_part instanceof TKeyedArray
                    && !$left_type_part->isGenericList()
                    && $right_type_part instanceof TArray
                    && !$right_type_part->isEmptyArray()
                ) {
                    [$right_key_type, $right_value_type] = $right_type_part->type_params;

                    // the shape's keys win, the array can only fill in those the shape may lack
                    $properties = [];

                    foreach ($left_type_part->properties as $key => $type) {
                        $is_class_string = isset($left_type_part->class_strings[$key]);
                        $properties[$key] = $type->possibly_undefined
                            && self::mayHaveKey($codebase, $right_key_type, $key, $is_class_string)
                            ? Type::combineUnionTypes(
                                $type,
                                $right_value_type,
                                $codebase,
                                false,
                                true,
                                TypeCombiner::LITERAL_LIMIT,
                                true,
                            )
                            : $type;
                    }

                    $result_type_member = new Union([TKeyedArray::make(
                        $properties,
                        $left_type_part->class_strings,
                        $left_type_part->fallback_params === null
                            ? [$right_key_type, $right_value_type]
                            : [
                                Type::combineUnionTypes($left_type_part->fallback_params[0], $right_key_type),
                                Type::combineUnionTypes($left_type_part->fallback_params[1], $right_value_type),
                            ],
                    )]);
                } else {
                    $result_type_member = TypeCombiner::combine(
                        [$left_type_part, $right_type_part],
                        $codebase,
                        true,
                    );
                }

                $result_type = Type::combineUnionTypes($result_type_member, $result_type, $codebase);

                return null;
            }
        }

        if (($left_type_part instanceof TNamedObject && strtolower($left_type_part->value) === 'gmp')
            || ($right_type_part instanceof TNamedObject && strtolower($right_type_part->value) === 'gmp')
        ) {
            if ((($left_type_part instanceof TNamedObject
                        && strtolower($left_type_part->value) === 'gmp')
                    && (($right_type_part instanceof TNamedObject
                            && strtolower($right_type_part->value) === 'gmp')
                        || ($right_type_part->isNumericType() || $right_type_part instanceof TMixed)))
                || (($right_type_part instanceof TNamedObject
                        && strtolower($right_type_part->value) === 'gmp')
                    && (($left_type_part instanceof TNamedObject
                            && strtolower($left_type_part->value) === 'gmp')
                        || ($left_type_part->isNumericType() || $left_type_part instanceof TMixed)))
            ) {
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

            return null;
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

                return null;
            }
        }

        if ($left_type_part instanceof TLiteralString) {
            if (preg_match('/^\-?\d+$/', $left_type_part->value)) {
                // a digit string outside the int range is a float in arithmetic
                $int = LiteralCast::toInt($left_type_part->value);
                $left_type_part = $int === null
                    ? new TLiteralFloat((float) $left_type_part->value)
                    : new TLiteralInt($int);
            } elseif (preg_match('/^\-?\d?\.\d+$/', $left_type_part->value)) {
                $left_type_part = new TLiteralFloat((float) $left_type_part->value);
            }
        }

        if ($right_type_part instanceof TLiteralString) {
            if (preg_match('/^\-?\d+$/', $right_type_part->value)) {
                $int = LiteralCast::toInt($right_type_part->value);
                $right_type_part = $int === null
                    ? new TLiteralFloat((float) $right_type_part->value)
                    : new TLiteralInt($int);
            } elseif (preg_match('/^\-?\d?\.\d+$/', $right_type_part->value)) {
                $right_type_part = new TLiteralFloat((float) $right_type_part->value);
            }
        }

        if ($left_type_part->isNumericType() || $right_type_part->isNumericType()) {
            if (($left_type_part instanceof TNumeric || $right_type_part instanceof TNumeric)
                && ($left_type_part->isNumericType() && $right_type_part->isNumericType())
            ) {
                if ($config->strict_binary_operands && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
                    if ($statements_source) {
                        IssueBuffer::maybeAdd(
                            new InvalidOperand(
                                'Cannot process different numeric types together in strict binary operands mode, '.
                                'please cast explicitly',
                                new CodeLocation($statements_source, $parent),
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }
                }

                if (self::isIntegerOperator($parent)) {
                    $new_result_type = Type::getInt();
                } else {
                    $new_result_type = new Union([new TFloat(), new TInt()]);
                }

                $result_type = Type::combineUnionTypes($new_result_type, $result_type);

                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                return null;
            }

            // a loop is analysed a fixed number of times, which is not enough for a value that every pass shifts
            // further left: its range is not bounded by the one the passes have seen
            if ($parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
                && $context !== null
                && $context->inside_loop
                && ($left_type_part instanceof TIntRange || $right_type_part instanceof TIntRange)
                && $left_type_part->isNumericType()
                && $right_type_part->isNumericType()
            ) {
                $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
                $has_valid_right_operand = true;
                $has_valid_left_operand = true;
                return null;
            }

            if ($left_type_part instanceof TIntRange && $right_type_part instanceof TIntRange) {
                self::analyzeOperandsBetweenIntRange($parent, $result_type, $left_type_part, $right_type_part);
                $has_valid_right_operand = true;
                $has_valid_left_operand = true;
                return null;
            }

            if (($left_type_part instanceof TIntRange && $right_type_part instanceof TInt) ||
                ($left_type_part instanceof TInt && $right_type_part instanceof TIntRange)
            ) {
                self::analyzeOperandsBetweenIntRangeAndInt(
                    $parent,
                    $result_type,
                    $left_type_part,
                    $right_type_part,
                );
                $has_valid_right_operand = true;
                $has_valid_left_operand = true;
                return null;
            }

            if ($left_type_part instanceof TInt && $right_type_part instanceof TInt) {
                $bitwise_and_result = $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
                    ? self::getBitwiseResultOfNonNegativeRanges(
                        $parent,
                        TIntRange::convertToIntRange($left_type_part),
                        TIntRange::convertToIntRange($right_type_part),
                    )
                    : null;

                if ($bitwise_and_result !== null) {
                    $result_type = Type::combineUnionTypes($bitwise_and_result, $result_type);
                } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\Div) {
                    $result_type = new Union([new TInt(), new TFloat()]);
                } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\Pow
                    && $right_type_part instanceof TLiteralInt
                    && $right_type_part->value < 0
                ) {
                    $result_type = Type::combineUnionTypes(Type::getFloat(), $result_type);
                } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\Pow
                    && !$right_type_part instanceof TLiteralInt
                ) {
                    // a negative exponent gives a float
                    $result_type = Type::combineUnionTypes(new Union([new TInt(), new TFloat()]), $result_type);
                } else {
                    $left_is_positive = ($left_type_part instanceof TLiteralInt && $left_type_part->value > 0)
                        || ($left_type_part instanceof TIntRange && $left_type_part->isPositive());

                    $right_is_positive = ($right_type_part instanceof TLiteralInt && $right_type_part->value > 0)
                        || ($right_type_part instanceof TIntRange && $right_type_part->isPositive());

                    if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
                        $always_positive = false;
                    } elseif ($left_is_positive && $right_is_positive) {
                        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
                            || $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
                            || $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
                            || $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight
                        ) {
                            $always_positive = false;
                        } else {
                            $always_positive = true;
                        }
                    } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
                        && ($left_type_part instanceof TLiteralInt && $left_type_part->value === 0)
                        && $right_is_positive
                    ) {
                        $always_positive = true;
                    } elseif ($parent instanceof PhpParser\Node\Expr\BinaryOp\Plus
                        && ($right_type_part instanceof TLiteralInt && $right_type_part->value === 0)
                        && $left_is_positive
                    ) {
                        $always_positive = true;
                    } else {
                        $always_positive = false;
                    }

                    if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Mod) {
                        if ($right_type_part instanceof TLiteralInt) {
                            $literal_value_max = $right_type_part->value === PHP_INT_MIN
                                ? PHP_INT_MAX
                                : abs($right_type_part->value) - 1;
                            if ($always_positive) {
                                $result_type = Type::combineUnionTypes(
                                    Type::getIntRange(0, $literal_value_max),
                                    $result_type,
                                );
                            } else {
                                $result_type = Type::combineUnionTypes(
                                    Type::getIntRange(-$literal_value_max, $literal_value_max),
                                    $result_type,
                                );
                            }
                        } else {
                            if ($always_positive) {
                                $result_type = Type::combineUnionTypes(Type::getListKey(), $result_type);
                            } else {
                                $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
                            }
                        }
                    } elseif ($parent instanceof VirtualPlus || $parent instanceof VirtualMinus) {
                        // a literal the loop changes moves further every pass in the direction of the right operand,
                        // if that operand is a literal the loop leaves alone
                        $step = null;
                        if ($right_type_part instanceof TLiteralInt
                            && !self::isChangeableByLoop($right, $context, false)
                        ) {
                            $step = $parent instanceof VirtualPlus
                                ? $right_type_part->value
                                : ($right_type_part->value === PHP_INT_MIN ? null : -$right_type_part->value);
                        }

                        if ($context
                            && $context->inside_loop
                            && $left_type_part instanceof TLiteralInt
                            && $step !== null
                            && $step !== 0
                            && self::isChangeableByLoop($left, $context)
                        ) {
                            $bound = $left_type_part->value + $step;

                            if (!is_int($bound)) {
                                $new_type = new TFloat();
                            } elseif ($step > 0) {
                                $new_type = new TIntRange($bound, null);
                            } else {
                                $new_type = new TIntRange(null, $bound);
                            }
                        } elseif ($left_type_part instanceof TLiteralInt && $step === 0) {
                            $new_type = $left_type_part;
                        } else {
                            $new_type = new TInt();
                        }

                        $result_type = Type::combineUnionTypes(
                            new Union([$new_type], ['from_calculation' => true]),
                            $result_type,
                        );
                    } else {
                        // a bitwise operation on ints never overflows to a float
                        $result_type = Type::combineUnionTypes(
                            $always_positive
                                ? Type::getIntRange(1, null)
                                : Type::getInt(!self::isIntegerOperator($parent)),
                            $result_type,
                        );
                    }
                }

                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                return null;
            }

            if ($left_type_part instanceof TFloat && $right_type_part instanceof TFloat) {
                if (self::isIntegerOperator($parent)) {
                    $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
                } else {
                    $result_type = Type::combineUnionTypes(Type::getFloat(), $result_type);
                }

                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                return null;
            }

            if (($left_type_part instanceof TFloat && $right_type_part instanceof TInt)
                || ($left_type_part instanceof TInt && $right_type_part instanceof TFloat)
            ) {
                if ($config->strict_binary_operands && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
                    if ($statements_source) {
                        IssueBuffer::maybeAdd(
                            new InvalidOperand(
                                'Cannot process ints and floats in strict binary operands mode, '.
                                'please cast explicitly',
                                new CodeLocation($statements_source, $parent),
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }
                }

                if (self::isIntegerOperator($parent)) {
                    $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
                } else {
                    $result_type = Type::combineUnionTypes(Type::getFloat(), $result_type);
                }

                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                return null;
            }

            if ($left_type_part->isNumericType() && $right_type_part->isNumericType()) {
                if ($config->strict_binary_operands && !$parent instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
                    if ($statements_source) {
                        IssueBuffer::maybeAdd(
                            new InvalidOperand(
                                'Cannot process numeric types together in strict operands mode, '.
                                'please cast explicitly',
                                new CodeLocation($statements_source, $parent),
                            ),
                            $statements_source->getSuppressedIssues(),
                        );
                    }
                }

                if (self::isIntegerOperator($parent)) {
                    $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
                } else {
                    $result_type = new Union([new TInt, new TFloat]);
                }

                $has_valid_right_operand = true;
                $has_valid_left_operand = true;

                return null;
            }

            // a bitwise operation on an int or a float and a string that may be numeric gives an int
            if (self::isBitwiseOperator($parent)
                && ((($left_type_part instanceof TInt || $left_type_part instanceof TFloat)
                        && self::mayBeNumericString($right_type_part))
                    || (($right_type_part instanceof TInt || $right_type_part instanceof TFloat)
                        && self::mayBeNumericString($left_type_part)))
            ) {
                $result_type = Type::combineUnionTypes(Type::getInt(), $result_type);
            }

            if (!$left_type_part->isNumericType()) {
                $invalid_left_messages[] = 'Cannot perform a numeric operation with a non-numeric type '
                    . $left_type_part;
                $has_valid_right_operand = true;
            } else {
                $invalid_right_messages[] = 'Cannot perform a numeric operation with a non-numeric type '
                    . $right_type_part;
                $has_valid_left_operand = true;
            }
        } else {
            $invalid_left_messages[] =
                'Cannot perform a numeric operation with non-numeric types ' . $left_type_part
                    . ' and ' . $right_type_part;
        }

        return null;
    }

    /**
     * Operators that convert their operands to int, so their result is an int whatever the operands are
     *
     * @psalm-pure
     */
    private static function isIntegerOperator(PhpParser\Node $operation): bool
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
    public static function arithmeticOperation(
        PhpParser\Node $operation,
        float|int $operand1,
        float|int $operand2,
        bool $allow_float_result,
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

        $calculated_type = self::getNumericalType($result);
        if (!$allow_float_result && $calculated_type->isFloat()) {
            return null;
        }

        return $calculated_type;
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
        if ($operation instanceof PhpParser\Node\Expr\BinaryOp\Mod) {
            return 'a modulo operation';
        }

        return $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
            || $operation instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight
                ? 'a bitwise operation'
                : null;
    }

    /**
     * Reports a null or nullable operand, and returns whether it is null
     */
    private static function reportNullOperand(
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
                $sub_nodes = $expr->$sub_node_name;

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
        if (!$parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
            && !$parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            && !$parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
        ) {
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
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function analyzeOperandsBetweenIntRange(
        PhpParser\Node $parent,
        ?Union &$result_type,
        TIntRange $left_type_part,
        TIntRange $right_type_part,
    ): void {
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Div) {
            //can't assume an int range will stay int after division
            $result_type = Type::combineUnionTypes(
                new Union([new TInt(), new TFloat()]),
                $result_type,
            );
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Mod) {
            self::analyzeModBetweenIntRange($result_type, $left_type_part, $right_type_part);
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd ||
            $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr ||
            $parent instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor ||
            $parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
        ) {
            $result_type = Type::combineUnionTypes(
                self::getBitwiseResultOfNonNegativeRanges($parent, $left_type_part, $right_type_part)
                    ?? Type::getInt(),
                $result_type,
            );
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight) {
            //really complex to calculate
            $result_type = Type::combineUnionTypes(
                new Union([new TInt()]),
                $result_type,
            );
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Mul) {
            self::analyzeMulBetweenIntRange($result_type, $left_type_part, $right_type_part);
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Pow) {
            self::analyzePowBetweenIntRange($result_type, $left_type_part, $right_type_part);
            return;
        }

        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
            //for Minus, we have to assume the min is the min from first range minus the max from the second
            $min_operand1 = $left_type_part->min_bound;
            $min_operand2 = $right_type_part->max_bound;
            //and the max is the max from first range minus the min from the second
            $max_operand1 = $left_type_part->max_bound;
            $max_operand2 = $right_type_part->min_bound;
        } else {
            $min_operand1 = $left_type_part->min_bound;
            $min_operand2 = $right_type_part->min_bound;

            $max_operand1 = $left_type_part->max_bound;
            $max_operand2 = $right_type_part->max_bound;
        }

        $calculated_min_type = null;
        if ($min_operand1 !== null && $min_operand2 !== null) {
            // when there are two valid numbers, make any operation
            $calculated_min_type = self::arithmeticOperation(
                $parent,
                $min_operand1,
                $min_operand2,
                false,
            );
        }

        $calculated_max_type = null;
        if ($max_operand1 !== null && $max_operand2 !== null) {
            // when there are two valid numbers, make any operation
            $calculated_max_type = self::arithmeticOperation(
                $parent,
                $max_operand1,
                $max_operand2,
                false,
            );
        }

        $min_value = $calculated_min_type !== null ? $calculated_min_type->getSingleIntLiteral()->value : null;
        $max_value = $calculated_max_type !== null ? $calculated_max_type->getSingleIntLiteral()->value : null;

        // an unbounded operand side is at most PHP_INT_MAX or at least PHP_INT_MIN
        if ($parent instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
            $extreme_min = ($min_operand1 ?? PHP_INT_MIN) - ($min_operand2 ?? PHP_INT_MAX);
            $extreme_max = ($max_operand1 ?? PHP_INT_MAX) - ($max_operand2 ?? PHP_INT_MIN);
        } else {
            $extreme_min = ($min_operand1 ?? PHP_INT_MIN) + ($min_operand2 ?? PHP_INT_MIN);
            $extreme_max = ($max_operand1 ?? PHP_INT_MAX) + ($max_operand2 ?? PHP_INT_MAX);
        }

        $result_type = Type::combineUnionTypes(
            self::getCalculatedIntRange($min_value, $max_value, !is_int($extreme_min) || !is_int($extreme_max)),
            $result_type,
        );
    }

    /**
     * @param TIntRange|TInt $left_type_part
     * @param TIntRange|TInt $right_type_part
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function analyzeOperandsBetweenIntRangeAndInt(
        PhpParser\Node $parent,
        ?Union &$result_type,
        Atomic $left_type_part,
        Atomic $right_type_part,
    ): void {
        if (!$left_type_part instanceof TIntRange) {
            $left_type_part = TIntRange::convertToIntRange($left_type_part);
        }
        if (!$right_type_part instanceof TIntRange) {
            $right_type_part = TIntRange::convertToIntRange($right_type_part);
        }

        self::analyzeOperandsBetweenIntRange($parent, $result_type, $left_type_part, $right_type_part);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function analyzeMulBetweenIntRange(
        ?Union &$result_type,
        TIntRange $left_type_part,
        TIntRange $right_type_part,
    ): void {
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

        $result_type = Type::combineUnionTypes(
            self::getCalculatedIntRange($min_bound, $max_bound, $may_overflow),
            $result_type,
        );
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
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function analyzePowBetweenIntRange(
        ?Union &$result_type,
        TIntRange $left_type_part,
        TIntRange $right_type_part,
    ): void {
        //If Pow first operand is negative, the result could be positive or negative, else it will be positive
        //If Pow second operand is negative, the result will be float, if it's 0, it will be 1, else positive

        $may_overflow = self::powOfIntRangesMayOverflow($left_type_part, $right_type_part);

        if ($left_type_part->isPositive()) {
            if ($right_type_part->isPositive()) {
                $new_result_type = self::getCalculatedIntRange(1, null, $may_overflow);
            } elseif ($right_type_part->isNegative()) {
                $new_result_type = Type::getFloat();
            } elseif ($right_type_part->min_bound === 0 && $right_type_part->max_bound === 0) {
                $new_result_type = Type::getInt(true, 1);
            } else {
                //$right_type_part may be a mix of positive, negative and 0
                $new_result_type = new Union([new TInt(), new TFloat()]);
            }
        } elseif ($left_type_part->isNegative()) {
            if ($right_type_part->isPositive()) {
                if ($right_type_part->min_bound === $right_type_part->max_bound) {
                    if ($right_type_part->max_bound % 2 === 0) {
                        $new_result_type = self::getCalculatedIntRange(1, null, $may_overflow);
                    } else {
                        $new_result_type = self::getCalculatedIntRange(null, -1, $may_overflow);
                    }
                } else {
                    $new_result_type = Type::getInt(true);
                }
            } elseif ($right_type_part->isNegative()) {
                $new_result_type = Type::getFloat();
            } elseif ($right_type_part->min_bound === 0 && $right_type_part->max_bound === 0) {
                $new_result_type = Type::getInt(true, 1);
            } else {
                //$right_type_part may be a mix of positive, negative and 0
                $new_result_type = new Union([new TInt(), new TFloat()]);
            }
        } elseif ($left_type_part->min_bound === 0 && $left_type_part->max_bound === 0) {
            if ($right_type_part->isPositive()) {
                $new_result_type = Type::getInt(true, 0);
            } elseif ($right_type_part->min_bound === 0 && $right_type_part->max_bound === 0) {
                $new_result_type = Type::getInt(true, 1);
            } elseif ($right_type_part->isNegative()) {
                $new_result_type = Type::getFloat();
            } else {
                $new_result_type = new Union(
                    [new TFloat(), new TLiteralInt(0), new TLiteralInt(1)],
                    ['from_calculation' => true],
                );
            }
        } else {
            //$left_type_part may be a mix of positive, negative and 0
            if ($right_type_part->isPositive()) {
                if ($right_type_part->min_bound === $right_type_part->max_bound
                    && $right_type_part->max_bound % 2 === 0
                ) {
                    // an even power is never negative, and is 0 when the left operand is
                    $new_result_type = self::getCalculatedIntRange(0, null, $may_overflow);
                } else {
                    $new_result_type = Type::getInt(true);
                }
            } elseif ($right_type_part->isNegative()) {
                $new_result_type = Type::getFloat();
            } elseif ($right_type_part->min_bound === 0 && $right_type_part->max_bound === 0) {
                $new_result_type = Type::getInt(true, 1);
            } else {
                //$left_type_part may be a mix of positive, negative and 0
                $new_result_type = new Union([new TInt(), new TFloat()]);
            }
        }

        $result_type = Type::combineUnionTypes($new_result_type, $result_type);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function analyzeModBetweenIntRange(
        ?Union &$result_type,
        TIntRange $left_type_part,
        TIntRange $right_type_part,
    ): void {
        //result of Mod is not directly dependant on the bounds of the range
        if ($right_type_part->min_bound !== null && $right_type_part->min_bound === $right_type_part->max_bound) {
            //if the second operand is a literal, we can be pretty detailed
            if ($right_type_part->max_bound === 0) {
                $new_result_type = Type::getNever();
            } else {
                // the result takes the sign of the dividend and is less than the divisor in absolute value
                $max = $right_type_part->min_bound === PHP_INT_MIN
                    ? PHP_INT_MAX
                    : abs($right_type_part->min_bound) - 1;

                if ($left_type_part->isPositiveOrZero()) {
                    $new_result_type = Type::getIntRange(0, $max);
                } elseif ($left_type_part->isNegativeOrZero()) {
                    $new_result_type = Type::getIntRange(-$max, 0);
                } else {
                    $new_result_type = Type::getIntRange(-$max, $max);
                }
            }
        } elseif ($right_type_part->isPositive()) {
            if ($left_type_part->isPositiveOrZero()) {
                if ($right_type_part->max_bound !== null) {
                    //we now that the result will be a range between 0 and $right->max - 1
                    $new_result_type = new Union(
                        [new TIntRange(0, $right_type_part->max_bound - 1)],
                    );
                } else {
                    $new_result_type = Type::getListKey();
                }
            } elseif ($left_type_part->isNegativeOrZero()) {
                $new_result_type = Type::getIntRange(null, 0);
            } else {
                $new_result_type = Type::getInt(true);
            }
        } elseif ($right_type_part->isNegative()) {
            // the result is less than the divisor in absolute value, which is at most the lower bound negated
            $max = $right_type_part->min_bound === null || $right_type_part->min_bound === PHP_INT_MIN
                ? null
                : -$right_type_part->min_bound - 1;

            if ($left_type_part->isPositiveOrZero()) {
                $new_result_type = Type::getIntRange(0, $max);
            } elseif ($left_type_part->isNegativeOrZero()) {
                $new_result_type = Type::getIntRange($max === null ? null : -$max, 0);
            } else {
                $new_result_type = Type::getInt(true);
            }
        } else {
            $new_result_type = Type::getInt(true);
        }

        $result_type = Type::combineUnionTypes(
            $new_result_type,
            $result_type,
        );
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

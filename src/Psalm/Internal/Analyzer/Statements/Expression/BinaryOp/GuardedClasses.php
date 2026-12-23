<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function in_array;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final class GuardedClasses
{
    private const FUNCTIONS = ['class_exists', 'interface_exists', 'enum_exists'];
    private const FUNCTION_CHECKS = ['function_exists'];

    /**
     * Those of the classes that exist when the expression evaluates to the given result that Psalm doesn't know,
     * which are the ones that are not to be reported where they are used
     *
     * @return array<lowercase-string, true>
     */
    public static function unknownWhenResult(PhpParser\Node\Expr $expr, bool $result, Codebase $codebase): array
    {
        return array_filter(
            self::whenResult($expr, $result),
            static fn(bool $_, string $class_name): bool => !$codebase->classOrInterfaceOrEnumExists($class_name),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The functions that exist when the expression evaluates to the given result
     *
     * @return array<lowercase-string, true>
     */
    public static function functionsWhenResult(PhpParser\Node\Expr $expr, bool $result): array
    {
        return self::whenResult($expr, $result, self::FUNCTION_CHECKS);
    }

    /**
     * The classes that are not checked in the expression (see checkedIn())
     *
     * @param array<lowercase-string, true> $classes
     * @return array<lowercase-string, true>
     */
    public static function notCheckedIn(array $classes, PhpParser\Node\Expr $expr): array
    {
        return $classes ? array_diff_key($classes, self::checkedIn($expr)) : [];
    }

    /**
     * The classes of the checks that whenResult() reads in the expression, whatever its result
     *
     * @return array<lowercase-string, true>
     */
    private static function checkedIn(PhpParser\Node\Expr $expr): array
    {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::checkedIn($expr->expr);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return [...self::checkedIn($expr->left), ...self::checkedIn($expr->right)];
        }

        return [...self::whenResult($expr, true), ...self::whenResult($expr, false)];
    }

    /**
     * The classes that exist when the expression evaluates to the given result, because of the
     * class_exists(), interface_exists() and enum_exists() checks it is made of (or the functions, because of its
     * function_exists() checks)
     *
     * @param list<string> $checks
     * @return array<lowercase-string, true>
     */
    public static function whenResult(
        PhpParser\Node\Expr $expr,
        bool $result,
        array $checks = self::FUNCTIONS,
    ): array {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::whenResult($expr->expr, !$result, $checks);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $is_and = $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd;
            $left = self::whenResult($expr->left, $result, $checks);
            $right = self::whenResult($expr->right, $result, $checks);

            // `a && b` is true when both are, false when either is; `a || b` is the other way round
            return $is_and === $result ? [...$left, ...$right] : array_intersect_key($left, $right);
        }

        // `class_exists(A::class) === true`, `false !== class_exists(A::class)`: the functions return a bool
        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotIdentical
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Equal
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
        ) {
            $is_equal = $expr instanceof PhpParser\Node\Expr\BinaryOp\Identical
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\Equal;

            foreach ([[$expr->left, $expr->right], [$expr->right, $expr->left]] as [$operand, $other]) {
                if ($other instanceof PhpParser\Node\Expr\ConstFetch
                    && in_array($other->name->toLowerString(), ['true', 'false'], true)
                ) {
                    $compared_with_true = $other->name->toLowerString() === 'true';

                    return self::whenResult($operand, $result === ($is_equal === $compared_with_true), $checks);
                }
            }

            return [];
        }

        if ($result
            && $expr instanceof PhpParser\Node\Expr\FuncCall
            && $expr->name instanceof PhpParser\Node\Name
            && in_array($expr->name->toLowerString(), $checks, true)
            && isset($expr->getArgs()[0])
        ) {
            $class = AssertionFinder::getLiteralClassName($expr->getArgs()[0]->value);

            if ($class !== null) {
                return [strtolower($class) => true];
            }
        }

        return [];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function count;
use function end;
use function explode;
use function in_array;
use function ltrim;
use function str_contains;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;

/**
 * @internal
 */
final class GuardedClasses
{
    private const FUNCTIONS = ['class_exists', 'interface_exists', 'enum_exists'];
    private const FUNCTION_CHECKS = ['function_exists', 'method_exists', 'is_callable'];

    /**
     * Those of the classes that exist when the expression evaluates to the given result that Psalm doesn't know,
     * which are the ones that are not to be reported where they are used
     *
     * @return array<lowercase-string, true>
     */
    public static function unknownWhenResult(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        bool $result,
    ): array {
        $codebase = $statements_analyzer->codebase;

        return array_filter(
            self::whenResult($statements_analyzer, $expr, $result),
            static fn(bool $_, string $class_name): bool => !$codebase->classOrInterfaceOrEnumExists($class_name),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The functions and methods (see Context::$phantom_functions) that exist when the expression evaluates to the
     * given result, or, for `a || b`, that the code is left to choose from
     *
     * @return array<lowercase-string, true>
     */
    public static function functionsWhenResult(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        bool $result,
    ): array {
        return self::whenResult($statements_analyzer, $expr, $result, self::FUNCTION_CHECKS);
    }

    /**
     * The classes that are not checked in the expression (see checkedIn())
     *
     * @param array<lowercase-string, true> $classes
     * @return array<lowercase-string, true>
     */
    public static function notCheckedIn(
        StatementsAnalyzer $statements_analyzer,
        array $classes,
        PhpParser\Node\Expr $expr,
    ): array {
        return $classes !== [] ? array_diff_key($classes, self::checkedIn($statements_analyzer, $expr)) : [];
    }

    /**
     * The classes of the checks that whenResult() reads in the expression, whatever its result
     *
     * @return array<lowercase-string, true>
     */
    private static function checkedIn(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): array
    {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::checkedIn($statements_analyzer, $expr->expr);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return [
                ...self::checkedIn($statements_analyzer, $expr->left),
                ...self::checkedIn($statements_analyzer, $expr->right),
            ];
        }

        return [
            ...self::whenResult($statements_analyzer, $expr, true),
            ...self::whenResult($statements_analyzer, $expr, false),
        ];
    }

    /**
     * The classes that exist when the expression evaluates to the given result, because of the
     * class_exists(), interface_exists() and enum_exists() checks it is made of (or the functions and
     * methods, because of its function_exists(), method_exists() and is_callable() checks)
     *
     * @param list<lowercase-string> $checks
     * @return array<lowercase-string, true>
     */
    public static function whenResult(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $expr,
        bool $result,
        array $checks = self::FUNCTIONS,
    ): array {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            return self::whenResult($statements_analyzer, $expr->expr, !$result, $checks);
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $is_and = $expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd;
            $left = self::whenResult($statements_analyzer, $expr->left, $result, $checks);
            $right = self::whenResult($statements_analyzer, $expr->right, $result, $checks);

            // `a && b` is true when both are, false when either is; `a || b` is the other way round
            if ($is_and === $result) {
                return [...$left, ...$right];
            }

            // one of the functions exists: the code is left to check which
            if ($checks === self::FUNCTION_CHECKS) {
                return $left && $right ? [...$left, ...$right] : [];
            }

            return array_intersect_key($left, $right);
        }

        // `c ? a : b` has the result where `c` holds and `a` has it, or where `c` doesn't and `b` has it; a branch that
        // is the literal of the other result never has it
        if ($expr instanceof PhpParser\Node\Expr\Ternary && $expr->if !== null) {
            $paths = [];

            foreach ([[true, $expr->if], [false, $expr->else]] as [$cond_result, $branch]) {
                if (!self::isBoolLiteral($branch, !$result)) {
                    $paths[] = [
                        ...self::whenResult($statements_analyzer, $expr->cond, $cond_result, $checks),
                        ...self::whenResult($statements_analyzer, $branch, $result, $checks),
                    ];
                }
            }

            if (count($paths) < 2) {
                return $paths[0] ?? [];
            }

            // as for `a || b`
            if ($checks === self::FUNCTION_CHECKS) {
                return $paths[0] && $paths[1] ? [...$paths[0], ...$paths[1]] : [];
            }

            return array_intersect_key($paths[0], $paths[1]);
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

                    return self::whenResult(
                        $statements_analyzer,
                        $operand,
                        $result === ($is_equal === $compared_with_true),
                        $checks,
                    );
                }
            }

            return [];
        }

        if ($result
            && $expr instanceof PhpParser\Node\Expr\FuncCall
            && $expr->name instanceof PhpParser\Node\Name
            && !$expr->isFirstClassCallable()
            && ($check = $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $expr->name,
                $statements_analyzer,
                $checks,
            )) !== null
            && isset($expr->getArgs()[0])
        ) {
            if ($checks === self::FUNCTION_CHECKS) {
                return self::getCheckedFunctions(
                    $statements_analyzer,
                    $check,
                    ArgumentsAnalyzer::getCallMapArgs($check, $expr->getArgs()),
                );
            }

            $class = AssertionFinder::getLiteralClassName($expr->getArgs()[0]->value);

            if ($class !== null) {
                return [strtolower($class) => true];
            }
        }

        return [];
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isBoolLiteral(PhpParser\Node\Expr $expr, bool $value): bool
    {
        return $expr instanceof PhpParser\Node\Expr\ConstFetch
            && $expr->name->toLowerString() === ($value ? 'true' : 'false');
    }

    /**
     * The functions and methods (see Context::$phantom_functions) that exist where a call of function_exists(),
     * method_exists() or is_callable() is true
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<lowercase-string, true>
     * @psalm-capabilities read-props
     */
    public static function getCheckedFunctions(
        StatementsAnalyzer $statements_analyzer,
        string $check,
        array $args,
    ): array {
        $first_expr = ($args[0] ?? null)?->value;
        $first_type = $first_expr ? $statements_analyzer->node_data->getType($first_expr) : null;

        if ($first_type === null) {
            return [];
        }

        if ($check === 'method_exists') {
            $name_expr = ($args[1] ?? null)?->value;
            $name_type = $name_expr ? $statements_analyzer->node_data->getType($name_expr) : null;

            // the type of a variable holds the method itself (see HasMethod)
            return $name_type === null
                || ($first_expr instanceof PhpParser\Node\Expr\Variable
                    && $name_expr instanceof PhpParser\Node\Scalar\String_)
                    ? []
                    : self::getMethods($name_type, !$name_expr instanceof PhpParser\Node\Scalar\String_);
        }

        $functions = [];

        foreach ($first_type->getAtomicTypes() as $type) {
            if ($type instanceof TLiteralString) {
                $functions += str_contains($type->value, '::')
                    ? self::getMethods(new Union([$type]), false)
                    : [strtolower(ltrim($type->value, '\\')) => true];
            } elseif ($type instanceof TKeyedArray && isset($type->properties[1])) {
                $functions += self::getMethods($type->properties[1], true);
            } elseif (!$type instanceof TString && !$type instanceof TNamedObject) {
                // may be `[$object, $method]`
                $functions['::$'] = true;
            }
        }

        return $functions;
    }

    /**
     * Whether a method_exists() or is_callable() check that holds here is about a method of that name. The class isn't
     * compared: the check may name a parent class, an interface, a class only known when the code runs...
     *
     * @psalm-capabilities read-props
     */
    public static function isMethodChecked(Context $context, PhpParser\Node $name): bool
    {
        return isset($context->phantom_functions[
            '::' . ($name instanceof PhpParser\Node\Identifier ? $name->toLowerString() : '$')
        ]);
    }

    /**
     * @param bool $is_dynamic whether the call of the method may not write its name
     * @return array<lowercase-string, true>
     * @psalm-pure
     */
    private static function getMethods(Union $name_type, bool $is_dynamic): array
    {
        $methods = $is_dynamic ? ['::$' => true] : [];

        foreach ($name_type->getLiteralStrings() as $name) {
            // `A::foo`, `parent::foo`
            $name_parts = explode('::', $name->value);
            $methods['::' . strtolower(end($name_parts))] = true;
        }

        return $methods;
    }
}

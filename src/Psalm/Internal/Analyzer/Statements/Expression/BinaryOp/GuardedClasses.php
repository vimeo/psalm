<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallableStringResolver;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_map;
use function array_values;
use function explode;
use function in_array;
use function is_string;
use function ltrim;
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
     * given result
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
        return $classes ? array_diff_key($classes, self::checkedIn($statements_analyzer, $expr)) : [];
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
     * The functions and methods (see Context::$phantom_functions) that exist where a call of function_exists(),
     * method_exists() or is_callable() is true
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return array<lowercase-string, true>
     */
    public static function getCheckedFunctions(
        StatementsAnalyzer $statements_analyzer,
        string $check,
        array $args,
    ): array {
        $first_expr = ($args[0] ?? null)?->value;
        $first_type = $first_expr ? $statements_analyzer->node_data->getType($first_expr) : null;

        if ($first_expr === null || $first_type === null) {
            return [];
        }

        if ($check === 'method_exists') {
            $name_expr = ($args[1] ?? null)?->value;
            $name_type = $name_expr ? $statements_analyzer->node_data->getType($name_expr) : null;

            return $name_expr === null
                || $name_type === null
                || self::isAssertedOnVariable($first_expr, $name_expr)
                    ? []
                    : self::getMethods($statements_analyzer, $first_type, $name_type, $name_expr);
        }

        if ($check === 'is_callable'
            && $first_expr instanceof PhpParser\Node\Expr\Array_
            && isset($first_expr->items[0], $first_expr->items[1])
            && self::isAssertedOnVariable($first_expr->items[0]->value, $first_expr->items[1]->value)
        ) {
            return [];
        }

        $functions = [];

        foreach ($first_type->getAtomicTypes() as $type) {
            if ($type instanceof TLiteralString) {
                $names = explode('::', ltrim($type->value, '\\'), 2);
                $functions += isset($names[1])
                    ? self::getMethods($statements_analyzer, Type::getString($names[0]), Type::getString($names[1]))
                    : [strtolower($names[0]) => true];
            } elseif ($type instanceof TKeyedArray && isset($type->properties[0], $type->properties[1])) {
                $functions += self::getMethods(
                    $statements_analyzer,
                    $type->properties[0],
                    $type->properties[1],
                    $first_expr instanceof PhpParser\Node\Expr\Array_ ? ($first_expr->items[1] ?? null)?->value : null,
                );
            }
        }

        return $functions;
    }

    /**
     * Whether the type of the variable holds the method where the check is true (see HasMethod)
     *
     * @psalm-pure
     */
    private static function isAssertedOnVariable(PhpParser\Node\Expr $object, PhpParser\Node\Expr $method_name): bool
    {
        return $object instanceof PhpParser\Node\Expr\Variable
            && $method_name instanceof PhpParser\Node\Scalar\String_;
    }

    /**
     * @return array<lowercase-string, true>
     */
    private static function getMethods(
        StatementsAnalyzer $statements_analyzer,
        Union $class_type,
        Union $name_type,
        ?PhpParser\Node\Expr $name_expr = null,
    ): array {
        $methods = [];
        $names = array_map(
            static fn(TLiteralString $name): string => $name->value,
            array_values($name_type->getLiteralStrings()),
        );

        if ($name_expr instanceof PhpParser\Node\Expr\Variable && is_string($name_expr->name)) {
            $names[] = '$' . $name_expr->name;
        }

        foreach ($names as $name) {
            foreach (self::getClassNames($class_type) as $class_name) {
                $class_name = CallableStringResolver::getClassInScope(
                    $statements_analyzer->codebase,
                    $class_name,
                    $statements_analyzer->getFQCLN(),
                );
                $methods[strtolower($class_name . '::' . $name)] = true;
            }
        }

        return $methods;
    }

    /**
     * The classes of the objects and the class names of the type, with an empty name for those that aren't known
     *
     * @return list<string>
     * @psalm-mutation-free
     */
    private static function getClassNames(Union $type): array
    {
        $class_names = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $class_names = [...$class_names, ...self::getClassNames($atomic->as)];
            } elseif ($atomic instanceof TNamedObject) {
                $class_names[] = $atomic->value;

                foreach ($atomic->extra_types as $extra_type) {
                    $class_names = [...$class_names, ...self::getClassNames(new Union([$extra_type]))];
                }
            } elseif ($atomic instanceof TLiteralString) {
                $class_names[] = ltrim($atomic->value, '\\');
            } elseif ($atomic instanceof TClassString && $atomic->as_type !== null) {
                $class_names[] = $atomic->as_type->value;
            } elseif (!$atomic instanceof TNull) {
                $class_names[] = '';
            }
        }

        return $class_names;
    }
}

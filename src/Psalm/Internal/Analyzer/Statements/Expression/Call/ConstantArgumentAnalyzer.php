<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\ParameterConstants;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\InvalidConstantArgument;
use Psalm\IssueBuffer;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_column;
use function array_intersect;
use function array_keys;
use function count;
use function implode;

/**
 * Reports a builtin constant given for a parameter of a builtin function or method that doesn't take it
 * (dictionaries/ParameterConstantsMap.php).
 *
 * Only an argument made of builtin constants and `|` is checked: a constant of the project or an int may hold any
 * value.
 *
 * @internal
 */
final class ConstantArgumentAnalyzer
{
    /**
     * @param array<int, FunctionLikeParameter> $function_params
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?string $cased_method_id,
        ?MethodIdentifier $method_id,
        FunctionLikeParameter $function_param,
        array $function_params,
        PhpParser\Node\Arg $arg,
    ): void {
        // only builtin constants and `|` of them are checked, not a default value checked as an argument, which has
        // no place in the code
        if ((!$arg->value instanceof PhpParser\Node\Expr\ConstFetch
                && !$arg->value instanceof PhpParser\Node\Expr\ClassConstFetch
                && !$arg->value instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr)
            || !$arg->value->hasAttribute('startFilePos')
            || $cased_method_id === null
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        // a method a subclass inherits takes the constants it takes in the class declaring it
        $function_id = $method_id !== null
            ? (string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id)
            : $cased_method_id;

        $parameters = ParameterConstants::getParameters($function_id);

        if ($parameters === null) {
            return;
        }

        // the map names the parameters as the newest PHP version does, which renamed many of them
        $analysed_parameters = [];

        foreach ($parameters as $newest_name => $parameter) {
            $analysed_name = InternalCallMapHandler::getAnalysedParamName($function_id, $newest_name, $function_params);

            if ($analysed_name !== null) {
                $analysed_parameters[$analysed_name] = $parameter;
            }
        }

        $constants = self::getConstants($statements_analyzer, $context, $arg->value);

        if ($constants === null) {
            return;
        }

        $parameter = $analysed_parameters[$function_param->name] ?? null;
        $location = new CodeLocation($statements_analyzer, $arg->value);
        $description = 'Parameter $' . $function_param->name . ' of ' . $cased_method_id;

        if ($parameter === null) {
            if (self::takesConstantsLikeOthers(
                $statements_analyzer,
                $function_param,
                $function_params,
                $analysed_parameters,
                count($parameters),
            )) {
                foreach ($constants as [$name]) {
                    self::report(
                        $statements_analyzer,
                        $description . ' does not take the constant ' . $name,
                        $location,
                        $cased_method_id,
                    );
                }
            }

            return;
        }

        foreach ($constants as [$name, $keys]) {
            if (!array_any($keys, static fn(string $key): bool => isset($parameter['constants'][$key]))) {
                self::report(
                    $statements_analyzer,
                    $description . ' does not take the constant ' . $name,
                    $location,
                    $cased_method_id,
                );
            }
        }

        if (!$parameter['bitmask'] && count($constants) > 1) {
            self::report(
                $statements_analyzer,
                $description . ' takes one constant, not ' . implode(' | ', array_column($constants, 0)),
                $location,
                $cased_method_id,
            );
        }

        foreach ($parameter['exclusive'] as $group) {
            $given = [];

            foreach ($constants as [$name, $keys]) {
                if (array_intersect($keys, $group) !== []) {
                    $given[] = $name;
                }
            }

            if (count($given) > 1) {
                self::report(
                    $statements_analyzer,
                    $description . ' does not take ' . implode(' and ', $given) . ' together',
                    $location,
                    $cased_method_id,
                );
            }
        }
    }

    /**
     * The builtin constants an argument is made of, or null if it is anything else. Each is given by its name and the
     * keys it has in the map (see ParameterConstants::getKey()): a class constant is that of its class, of the
     * parents and of the interfaces that declare it (`RecursiveDirectoryIterator::SKIP_DOTS` is that of
     * FilesystemIterator).
     *
     * @return null|non-empty-list<array{string, non-empty-list<string>}>
     */
    private static function getConstants(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
    ): ?array {
        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr) {
            $left = self::getConstants($statements_analyzer, $context, $expr->left);
            $right = $left === null ? null : self::getConstants($statements_analyzer, $context, $expr->right);

            return $left === null || $right === null ? null : [...$left, ...$right];
        }

        if ($expr instanceof PhpParser\Node\Expr\ConstFetch) {
            [$fq_const_name, $fallback_const_name] = ConstFetchAnalyzer::resolveName(
                $expr->name,
                $statements_analyzer->getAliases(),
            );

            // the global constant, unless the namespace has one of that name
            $name = $fallback_const_name !== null
                && ConstFetchAnalyzer::getConstType($statements_analyzer, $fq_const_name, $context) === null
                ? $fallback_const_name
                : $fq_const_name;

            return ParameterConstants::getName($name) === null ? null : [[$name, [$name]]];
        }

        if (!$expr instanceof PhpParser\Node\Expr\ClassConstFetch
            || !$expr->class instanceof PhpParser\Node\Name
            || $expr->class->isSpecialClassName()
            || !$expr->name instanceof PhpParser\Node\Identifier
        ) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $fq_class_name = $codebase->classlikes->getUnAliasedName(
            ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $statements_analyzer->getAliases()),
        );

        if (!$codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name)) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_class_name);

        if ($storage->user_defined) {
            return null;
        }

        $keys = [];
        $class_names = [
            $storage->name,
            ...array_keys($storage->parent_classes),
            ...array_keys($storage->class_implements),
        ];

        foreach ($class_names as $class_name) {
            $key = ParameterConstants::getKey($class_name . '::' . $expr->name->name);

            if (ParameterConstants::getName($key) !== null) {
                $keys[] = $key;
            }
        }

        return $keys === [] ? null : [[$storage->name . '::' . $expr->name->name, $keys]];
    }

    /**
     * Whether a parameter the map doesn't name takes constants like those it names: true for `$depth` of
     * json_decode(), an int like `$flags`, but not for `$value` of json_encode(), which takes anything.
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @param array<string, mixed> $parameters the parameters the map names, by their names in $function_params
     * @param int $mapped_count how many the map names
     */
    private static function takesConstantsLikeOthers(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $function_param,
        array $function_params,
        array $parameters,
        int $mapped_count,
    ): bool {
        if ($function_param->type === null) {
            return false;
        }

        $types = [];

        foreach ($function_params as $other_param) {
            if (isset($parameters[$other_param->name]) && $other_param->type !== null) {
                $types[] = self::atBounds($other_param->type);
            }
        }

        // a parameter the map names is missing from this signature, such as that of an older PHP version
        if ($types === [] || count($types) !== $mapped_count) {
            return false;
        }

        return UnionTypeComparator::isContainedBy(
            $statements_analyzer->codebase,
            self::atBounds($function_param->type),
            Type::combineUnionTypeArray($types, $statements_analyzer->codebase),
        );
    }

    /**
     * A type with its templates replaced by their bounds: a parameter a conditional return type reads is a template
     * (`$flags` of json_encode())
     *
     * @psalm-pure
     */
    private static function atBounds(Union $type): Union
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                foreach (self::atBounds($atomic_type->as)->getAtomicTypes() as $bound_type) {
                    $atomic_types[] = $bound_type;
                }
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return new Union($atomic_types);
    }

    private static function report(
        StatementsAnalyzer $statements_analyzer,
        string $message,
        CodeLocation $location,
        string $cased_method_id,
    ): void {
        IssueBuffer::maybeAdd(
            new InvalidConstantArgument($message, $location, $cased_method_id),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}

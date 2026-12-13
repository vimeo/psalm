<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider;

use Error;
use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Type;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_all;
use function call_user_func_array;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function preg_match;
use function strlen;

/**
 * The literal a pure function returns when all its arguments are literals
 *
 * @internal
 */
final class LiteralCallEvaluator
{
    /**
     * Only functions whose result depends neither on the locale nor on the PHP version or platform running Psalm. Those
     * depending on the analysed version or able to return a long string are checked in isPredictable().
     *
     * sprintf() and version_compare() have their own provider, which calls evaluate().
     */
    private const FUNCTIONS = [
        'abs' => true,
        'bin2hex' => true,
        'ceil' => true,
        'decbin' => true,
        'dechex' => true,
        'decoct' => true,
        'floor' => true,
        'intdiv' => true,
        'lcfirst' => true,
        'sqrt' => true,
        'str_pad' => true,
        'str_repeat' => true,
        'strrev' => true,
        'substr' => true,
        'ucfirst' => true,
        'ucwords' => true,
    ];

    /**
     * @psalm-pure
     */
    public static function has(string $function_id): bool
    {
        return isset(self::FUNCTIONS[$function_id]);
    }

    public static function evaluate(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $node_type_provider = $event->getStatementsSource()->getNodeTypeProvider();
        $context = $event->getContext();
        $values = [];
        $from_docblock = false;

        foreach ($event->getCallArgs() as $arg) {
            $type = $arg->name !== null ? null : $node_type_provider->getType($arg->value);
            $value = $type === null ? null : self::getLiteralValue($type);

            if ($type === null || $value === null) {
                return null;
            }

            // the passes over a loop may not see every literal it gives a variable
            if ($context->inside_loop && ArithmeticOpAnalyzer::isChangeableByLoop($arg->value, $context, false)) {
                return null;
            }

            $values[] = $value;
            $from_docblock = $from_docblock || $type->from_docblock;
        }

        if (!self::isPredictable($event, $values)) {
            return null;
        }

        try {
            /** @var string|int|float|bool|null $result */
            $result = @call_user_func_array($event->getFunctionId(), $values);
        } catch (Error) {
            // the arguments are invalid
            return null;
        }

        $atomic_type = match (true) {
            is_string($result) => Type::getAtomicStringFromLiteral($result),
            is_int($result) => new TLiteralInt($result),
            // `-0.0 === 0.0`, but they are different literals
            is_float($result) => is_finite($result) && (string) $result !== '-0' ? new TLiteralFloat($result) : null,
            is_bool($result) => $result ? new TTrue() : new TFalse(),
            default => null,
        };

        return $atomic_type === null ? null : new Union([$atomic_type], ['from_docblock' => $from_docblock]);
    }

    /**
     * @psalm-pure
     */
    private static function getLiteralValue(Union $type): string|int|float|bool|null
    {
        if (!$type->isSingleAtomic()) {
            return null;
        }

        $atomic_type = $type->getSingleAtomic();

        // a literal class-string can be the name of a subclass
        return match ($atomic_type::class) {
            TLiteralString::class, TLiteralInt::class, TLiteralFloat::class => $atomic_type->value,
            TTrue::class => true,
            TFalse::class => false,
            default => null,
        };
    }

    /**
     * Whether the call returns the same value on the analysed PHP version, and not a string too long for a literal
     *
     * @param list<string|int|float|bool> $values
     */
    private static function isPredictable(FunctionReturnTypeProviderEvent $event, array $values): bool
    {
        $codebase = $event->getStatementsSource()->getCodebase();
        $php_version_id = $codebase->analysis_php_version_id;
        $first = $values[0] ?? null;
        $second = $values[1] ?? null;

        return match ($event->getFunctionId()) {
            // a negative int has fewer digits on a 32-bit platform
            'decbin', 'dechex', 'decoct' => is_int($first) && $first >= 0,
            // before PHP 8.2 the case of a byte outside ASCII depends on the locale
            'lcfirst', 'ucfirst', 'ucwords' => $php_version_id >= 8_02_00
                || (is_string($first) && preg_match('/[\x80-\xff]/', $first) === 0),
            'str_pad' => is_int($second) && $second < $codebase->config->max_string_length,
            'str_repeat' => is_string($first)
                && is_int($second)
                && strlen($first) * $second < $codebase->config->max_string_length,
            // before PHP 8.0 it returns false where it now returns an empty string
            'substr' => $php_version_id >= 8_00_00,
            'sprintf' => is_string($first) && self::isPredictableFormat($first, $values),
            // the version in a constant is the one installed here, and the code can support others
            'version_compare' => array_all(
                $event->getCallArgs(),
                static fn(PhpParser\Node\Arg $arg): bool => $arg->value instanceof PhpParser\Node\Scalar\String_,
            ),
            default => true,
        };
    }

    /**
     * A float depends on the locale and on the `precision` setting, and a width of more than 3 digits, or given as an
     * argument (`*`), can make a long string. A negative int
     * written as unsigned depends on the platform
     *
     * @param list<string|int|float|bool> $values
     * @psalm-pure
     */
    private static function isPredictableFormat(string $format, array $values): bool
    {
        $unpredictable_specifiers = 'eEfFgGhH';

        foreach ($values as $value) {
            if (is_float($value)) {
                return false;
            }

            if ((int) $value < 0) {
                $unpredictable_specifiers = 'eEfFgGhHbouxX';
            }
        }

        return preg_match(
            '/%(?:\d+\$)?(?:[-+ 0]|\'.)*(?:\d{4}|\d*(?:\.\d*)?(?:\*|l?[' . $unpredictable_specifiers . ']))/s',
            $format,
        ) === 0;
    }
}

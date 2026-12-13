<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Error;
use Override;
use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

use function array_any;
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
final class LiteralArgumentsReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * Only functions whose result depends neither on the locale nor on the PHP version or platform running Psalm. Those
     * depending on the analysed version or able to return a long string are checked in isPredictable().
     *
     * sprintf() and version_compare() have their own provider, which calls evaluate().
     *
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'abs',
            'bin2hex',
            'ceil',
            'decbin',
            'dechex',
            'decoct',
            'floor',
            'intdiv',
            'lcfirst',
            'sqrt',
            'str_pad',
            'str_repeat',
            'strrev',
            'substr',
            'ucfirst',
            'ucwords',
        ];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        return self::evaluate($event);
    }

    public static function evaluate(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $node_type_provider = $event->getStatementsSource()->getNodeTypeProvider();
        $values = [];
        $from_docblock = false;

        foreach ($event->getCallArgs() as $arg) {
            $type = $arg->name !== null ? null : $node_type_provider->getType($arg->value);
            $value = $type === null ? null : self::getLiteralValue($type);

            if ($type === null || $value === null) {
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
            is_float($result) => is_finite($result) ? new TLiteralFloat($result) : null,
            is_bool($result) => $result ? new TTrue() : new TFalse(),
            default => null,
        };

        return $atomic_type === null ? null : new Union([$atomic_type], ['from_docblock' => $from_docblock]);
    }

    /**
     * @psalm-mutation-free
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
            'version_compare' => !array_any(
                $event->getCallArgs(),
                static fn(PhpParser\Node\Arg $arg): bool => (new NodeFinder())->findFirst(
                    $arg,
                    static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\ConstFetch
                        || $node instanceof PhpParser\Node\Expr\ClassConstFetch,
                ) !== null,
            ),
            default => true,
        };
    }

    /**
     * A float depends on the locale and on the `precision` setting, and a width of more than 3 digits, or given as an
     * argument (`*`), can make a long string
     *
     * @param list<string|int|float|bool> $values
     * @psalm-pure
     */
    private static function isPredictableFormat(string $format, array $values): bool
    {
        foreach ($values as $value) {
            if (is_float($value)) {
                return false;
            }
        }

        return preg_match(
            '/%(?:\d+\$)?(?:[-+ 0]|\'.)*(?:\d{4}|\d*(?:\.\d*)?(?:\*|l?[eEfFgGhH]))/s',
            $format,
        ) === 0;
    }
}

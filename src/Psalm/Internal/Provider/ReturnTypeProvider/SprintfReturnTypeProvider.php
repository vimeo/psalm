<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use ArgumentCountError;
use Override;
use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\Statements\Expression\ArrayAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Provider\FunctionCallEffectsInterface;
use Psalm\Internal\Provider\LiteralCallEvaluator;
use Psalm\Internal\Provider\TypeOnlyReturnTypeProviderInterface;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\RedundantFunctionCall;
use Psalm\Issue\TooFewArguments;
use Psalm\Issue\TooManyArguments;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Type;
use Psalm\Type\Union;
use ValueError;

use function array_any;
use function array_fill;
use function array_slice;
use function count;
use function sprintf;
use function strlen;

/**
 * @internal
 */
final class SprintfReturnTypeProvider implements TypeOnlyReturnTypeProviderInterface, FunctionCallEffectsInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'printf',
            'sprintf',
        ];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        $value_args = array_slice($call_args, 1);

        // invalid, or a format in an unpacked array
        if ($call_args === [] || ($value_args === [] && $call_args[0]->unpack)) {
            return null;
        }

        $is_printf = $event->getFunctionId() === 'printf';
        $format_type = $event->getStatementsSource()->getNodeTypeProvider()->getType($call_args[0]->value);

        if ($format_type === null || !$format_type->isSingleStringLiteral()) {
            // if the format does not use the value, this could be a false positive
            return !$is_printf && array_any($value_args, static fn(Arg $arg): bool => self::isNeverEmpty($event, $arg))
                ? Type::getNonEmptyString()
                : null;
        }

        $format = $format_type->getSingleStringLiteral()->value;
        $value_count = self::getValueCount($value_args);

        try {
            [$result, $dummy] = self::formatDummies($format, $value_count);
        } catch (ValueError) {
            return null;
        }

        if ($result === null) {
            return null;
        }

        if ($result === $format) {
            return $is_printf ? Type::getInt(false, strlen($format)) : $format_type->setParentNodes([]);
        }

        if (self::isAlwaysEmpty($format, $result, $dummy, $value_count)) {
            return $is_printf ? Type::getInt(false, 0) : Type::getString('');
        }

        if ($is_printf) {
            return null;
        }

        $literal_type = LiteralCallEvaluator::getFunctionReturnType($event);

        if ($literal_type !== null) {
            return $literal_type;
        }

        // `0` is not empty, so the result says nothing about empty values
        if ($dummy === 0) {
            return null;
        }

        if ($result !== '') {
            return Type::getNonEmptyString();
        }

        foreach ($value_args as $i => $value_arg) {
            if (!self::isNeverEmpty($event, $value_arg)) {
                continue;
            }

            // the format may not use the value, or drop it (`%.0s`)
            $dummies = array_fill(0, $value_count, '');
            $dummies[$i] = 'a';
            if (self::format($format, $dummies) !== '') {
                return Type::getNonEmptyString();
            }
        }

        return Type::getString();
    }

    #[Override]
    public static function applyCallEffects(FunctionReturnTypeProviderEvent $event): array
    {
        $call_args = $event->getCallArgs();

        // invalid - will already report an error for the params anyway
        if ($call_args === []) {
            return [];
        }

        $function_id = $event->getFunctionId();
        $value_args = array_slice($call_args, 1);
        $statements_source = $event->getStatementsSource();
        $format_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value);

        if ($value_args === [] && $call_args[0]->unpack) {
            // vsprintf() does not accept a Traversable
            if ($format_type !== null
                && ArrayAnalyzer::getUnpackedType($statements_source->getCodebase(), $format_type)->isArray()
            ) {
                self::report($event, new RedundantFunctionCall(
                    'Using the splat operator is redundant, as v' . $function_id
                    . ' without splat operator can be used instead of ' . $function_id,
                    $event->getCodeLocation(),
                ));
            }
        } elseif ($format_type !== null && $format_type->isSingleStringLiteral()) {
            self::checkFormat($event, $format_type->getSingleStringLiteral()->value, $value_args);
        } elseif ($value_args === []) {
            self::reportSingleArgument($event);
        }

        return [];
    }

    /**
     * @param list<Arg> $value_args
     */
    private static function checkFormat(
        FunctionReturnTypeProviderEvent $event,
        string $format,
        array $value_args,
    ): void {
        $function_id = $event->getFunctionId();
        $code_location = $event->getCodeLocation();

        if ($format === '') {
            self::report($event, new RedundantFunctionCall(
                'Calling ' . $function_id . ' with an empty first argument does nothing',
                $code_location,
            ));

            return;
        }

        $has_unpacked_args = array_any($value_args, static fn(Arg $arg): bool => $arg->unpack);
        $value_count = self::getValueCount($value_args);

        try {
            [$result, $dummy] = self::formatDummies($format, $value_count);
            $has_unused_value = $result !== null
                && $value_args !== []
                && !$has_unpacked_args
                && self::format($format, array_fill(0, $value_count - 1, $dummy)) !== null;
        } catch (ValueError $value_error) {
            self::report($event, new InvalidArgument(
                'Argument 1 of ' . $function_id . ' is invalid - ' . $value_error->getMessage(),
                $code_location,
                $function_id,
            ));

            return;
        }

        if ($result === null) {
            if (!$has_unpacked_args) {
                self::report($event, new TooFewArguments(
                    'Too few arguments for ' . $function_id,
                    $code_location,
                    $function_id,
                ));
            }

            return;
        }

        if ($result === $format) {
            if ($value_args === []) {
                self::reportSingleArgument($event);
            } else {
                // reported too for those who have suppressed RedundantFunctionCall
                self::reportTooManyArguments($event);
                self::report($event, new RedundantFunctionCall(
                    'Argument 1 of ' . $function_id . ' does not contain any placeholders',
                    $code_location,
                ));
            }

            return;
        }

        if ($has_unused_value) {
            self::reportTooManyArguments($event);
        }

        if (self::isAlwaysEmpty($format, $result, $dummy, $value_count)) {
            self::report($event, new InvalidArgument(
                'The pattern of argument 1 of ' . $function_id . ' will always return an empty string',
                $code_location,
                $function_id,
            ));
        }
    }

    /**
     * An unpacked argument can hold any number of values, so assume a high one
     *
     * @param list<Arg> $value_args
     * @return int<0, max>
     * @psalm-pure
     */
    private static function getValueCount(array $value_args): int
    {
        return array_any($value_args, static fn(Arg $arg): bool => $arg->unpack) ? 100 : count($value_args);
    }

    /**
     * PHP's own sprintf(), called with dummy values, tells whether the format is valid, how many values it needs and
     * whether the result can be empty.
     *
     * @param int<0, max> $value_count
     * @return array{?string, ''|0} the result, null if there are too few values, and the dummy value
     * @throws ValueError if the format is invalid
     * @psalm-pure
     */
    private static function formatDummies(string $format, int $value_count): array
    {
        try {
            return [self::format($format, array_fill(0, $value_count, '')), ''];
        } catch (ValueError) {
            // a width or a precision given as an argument (`*`) must be an int
            return [self::format($format, array_fill(0, $value_count, 0)), 0];
        }
    }

    /**
     * @param int<0, max> $value_count
     * @psalm-pure
     */
    private static function isAlwaysEmpty(string $format, string $result, string|int $dummy, int $value_count): bool
    {
        return $result === ''
            && $dummy === ''
            && self::format($format, array_fill(0, $value_count, 'a')) === '';
    }

    /**
     * @param array<int, string|int> $values
     * @return string|null null if there are too few values
     * @throws ValueError if the format is invalid
     * @psalm-pure
     */
    private static function format(string $format, array $values): ?string
    {
        try {
            // a precision that is too high raises a notice
            return @sprintf($format, ...$values);
        } catch (ArgumentCountError) {
            return null;
        }
    }

    private static function isNeverEmpty(FunctionReturnTypeProviderEvent $event, Arg $arg): bool
    {
        $type = $event->getStatementsSource()->getNodeTypeProvider()->getType($arg->value);

        return $type !== null && CastAnalyzer::isNeverCastToEmptyString($type);
    }

    private static function reportSingleArgument(FunctionReturnTypeProviderEvent $event): void
    {
        self::report($event, new RedundantFunctionCall(
            'Using ' . $event->getFunctionId()
            . ' with a single argument is redundant, since there are no placeholder params to be substituted',
            $event->getCodeLocation(),
        ));
    }

    private static function reportTooManyArguments(FunctionReturnTypeProviderEvent $event): void
    {
        self::report($event, new TooManyArguments(
            'Too many arguments for the number of placeholders in ' . $event->getFunctionId(),
            $event->getCodeLocation(),
            $event->getFunctionId(),
        ));
    }

    private static function report(FunctionReturnTypeProviderEvent $event, CodeIssue $issue): void
    {
        IssueBuffer::maybeAdd($issue, $event->getStatementsSource()->getSuppressedIssues());
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Union;

use function is_numeric;
use function preg_replace;
use function rtrim;

/**
 * @internal
 */
final class DateTimeFormatReturnTypeProvider implements MethodReturnTypeProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['DateTimeInterface', 'DateTime', 'DateTimeImmutable'];
    }

    #[Override]
    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getSource();
        $call_args = $event->getCallArgs();

        if (!$source instanceof StatementsAnalyzer
            || $event->getMethodNameLowercase() !== 'format'
            || !isset($call_args[0])
        ) {
            return null;
        }

        $self_class = $event->getFqClasslikeName();
        $codebase = $source->getCodebase();

        $formatted_type = self::getFormattedType(
            $source->node_data->getType($call_args[0]->value),
            $codebase->getMethodReturnType($event->getFqClasslikeName() . '::format', $self_class),
            $codebase->analysis_php_version_id,
        );

        // as the declared type of an internal method, which Psalm doesn't report the false of
        return $formatted_type !== null && $formatted_type->isFalsable()
            ? $formatted_type->setProperties(['ignore_falsable_issues' => true])
            : $formatted_type;
    }

    /**
     * A numeric string for a format that gives one whatever the date and the time zone formatted are: the sign and
     * the number of digits of a year, a timestamp or an offset change with them. It is false where the declared
     * type is (formatting may fail before PHP 8).
     */
    public static function getFormattedType(
        ?Union $format_type,
        ?Union $declared_type,
        int $analysis_php_version_id,
    ): ?Union {
        if ($format_type === null) {
            return null;
        }

        $formats = [];

        foreach ($format_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return null;
            }

            // PHP < 8.2 has no `x` and `X` formats and prints them as they are
            $format = $analysis_php_version_id < 8_02_00
                ? preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)([xX])/', '$1\\\\$2', $atomic_type->value)
                : $atomic_type->value;

            if ($format === null) {
                return null;
            }

            $formats[] = $format;
        }

        $dates = [
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            (new DateTimeImmutable('now', new DateTimeZone('-09:30')))->setDate(-55, 3, 4)->setTime(5, 6, 7, 89_000),
            (new DateTimeImmutable('now', new DateTimeZone('+14:00')))->setDate(10_000, 11, 22)->setTime(13, 14, 15),
        ];

        foreach ($formats as $format) {
            foreach ($dates as $date) {
                $formatted = $date->format($format);

                // PHP < 8 allows no trailing whitespace in a numeric string
                if (!is_numeric($formatted)
                    || ($analysis_php_version_id < 8_00_00 && rtrim($formatted) !== $formatted)
                ) {
                    return null;
                }
            }
        }

        return $declared_type !== null && $declared_type->isFalsable()
            ? new Union([new TNumericString(), new TFalse()])
            : Type::getNumericString();
    }
}

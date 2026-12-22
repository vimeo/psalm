<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use DateTimeImmutable;
use DateTimeZone;
use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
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
    /** the values of the formats that give one of a few: PHP prints the names in English whatever the locale is */
    private const FORMAT_VALUES = [
        '' => [''],
        'D' => ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'],
        'l' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
        'M' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
        'F' => [
            'January',
            'February',
            'March',
            'April',
            'May',
            'June',
            'July',
            'August',
            'September',
            'October',
            'November',
            'December',
        ],
        'a' => ['am', 'pm'],
        'A' => ['AM', 'PM'],
        'N' => ['1', '2', '3', '4', '5', '6', '7'],
        'w' => ['0', '1', '2', '3', '4', '5', '6'],
        'L' => ['0', '1'],
        'I' => ['0', '1'],
    ];

    /** @var array<int, array<string, bool>> whether a format is numeric, by analysed PHP version and format */
    private static array $numeric_formats = [];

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
     * The type of the dates printed in literal formats, null for other formats. It is false where the declared type
     * is (formatting may fail before PHP 8).
     */
    public static function getFormattedType(
        ?Union $format_type,
        ?Union $declared_type,
        int $analysis_php_version_id,
    ): ?Union {
        if ($format_type === null) {
            return null;
        }

        $formatted_types = [];

        foreach ($format_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return null;
            }

            $format = $atomic_type->value;

            if (isset(self::FORMAT_VALUES[$format])) {
                foreach (self::FORMAT_VALUES[$format] as $value) {
                    $formatted_types[] = Type::getAtomicStringFromLiteral($value);
                }
            } else {
                $is_numeric = self::$numeric_formats[$analysis_php_version_id][$format]
                    ??= self::isNumericFormat($format, $analysis_php_version_id);
                $formatted_types[] = $is_numeric
                    ? new TNumericString()
                    : new TNonEmptyString();
            }
        }

        if ($declared_type !== null && $declared_type->isFalsable()) {
            $formatted_types[] = new TFalse();
        }

        return TypeCombiner::combine($formatted_types);
    }

    /**
     * Whether a format gives a numeric string whatever the date and the time zone formatted are: the sign and the
     * number of digits of a year, a timestamp or an offset change with them.
     */
    private static function isNumericFormat(string $format, int $analysis_php_version_id): bool
    {
        // PHP < 8.2 has no `x` and `X` formats and prints them as they are
        if ($analysis_php_version_id < 8_02_00) {
            $format = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)([xX])/', '$1\\\\$2', $format);

            if ($format === null) {
                return false;
            }
        }

        $dates = [
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            (new DateTimeImmutable('now', new DateTimeZone('-09:30')))->setDate(-55, 3, 4)->setTime(5, 6, 7, 89_000),
            (new DateTimeImmutable('now', new DateTimeZone('+14:00')))->setDate(10_000, 11, 22)->setTime(13, 14, 15),
        ];

        foreach ($dates as $date) {
            $formatted = $date->format($format);

            // PHP < 8 allows no trailing whitespace in a numeric string
            if (!is_numeric($formatted)
                || ($analysis_php_version_id < 8_00_00 && rtrim($formatted) !== $formatted)
            ) {
                return false;
            }
        }

        return true;
    }
}

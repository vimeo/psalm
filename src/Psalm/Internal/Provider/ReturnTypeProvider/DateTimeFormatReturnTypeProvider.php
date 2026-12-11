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

        return self::getFormattedType(
            $source->node_data->getType($call_args[0]->value),
            $source->getCodebase()->getMethodReturnType($event->getFqClasslikeName() . '::format', $self_class),
        );
    }

    /**
     * A numeric string for a format that gives one whatever the date and the time zone formatted are: the sign and
     * the number of digits of a year, a timestamp or an offset change with them. It is false where the declared
     * type is (formatting may fail before PHP 8).
     */
    public static function getFormattedType(?Union $format_type, ?Union $declared_type): ?Union
    {
        if ($format_type === null) {
            return null;
        }

        $dates = [
            new DateTimeImmutable('now', new DateTimeZone('UTC')),
            (new DateTimeImmutable('now', new DateTimeZone('-09:30')))->setDate(-55, 3, 4)->setTime(5, 6, 7, 89_000),
            (new DateTimeImmutable('now', new DateTimeZone('+14:00')))->setDate(10_000, 11, 22)->setTime(13, 14, 15),
        ];

        foreach ($format_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return null;
            }

            foreach ($dates as $date) {
                if (!is_numeric($date->format($atomic_type->value))) {
                    return null;
                }
            }
        }

        return $declared_type !== null && $declared_type->isFalsable()
            ? new Union([new TNumericString(), new TFalse()])
            : Type::getNumericString();
    }
}

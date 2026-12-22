<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use DateTime;
use Exception;
use Override;
use PhpParser\Node\Expr\MethodCall;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function strtolower;

/**
 * @internal
 */
final class DateTimeModifyReturnTypeProvider implements MethodReturnTypeProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['DateTime', 'DateTimeImmutable'];
    }

    #[Override]
    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getSource();
        $call_args = $event->getCallArgs();
        $method_name_lowercase = $event->getMethodNameLowercase();
        if (!$statements_source instanceof StatementsAnalyzer
            || $method_name_lowercase !== 'modify'
            || !isset($call_args[0])
        ) {
            return null;
        }

        $first_arg = $call_args[0]->value;
        $first_arg_type = $statements_source->node_data->getType($first_arg);
        if (!$first_arg_type) {
            return null;
        }

        $has_date_time = false;
        $has_false = false;
        foreach ($first_arg_type->getAtomicTypes() as $type_part) {
            if (!$type_part instanceof TLiteralString) {
                return null;
            }

            try {
                $modified = @(new DateTime())->modify($type_part->value);
            } catch (Exception) {
                // PHP 8.3+ throws instead of returning false
                $modified = false;
            }

            if ($modified === false) {
                $has_false = true;
            } else {
                $has_date_time = true;
            }
        }

        if ($has_false && !$has_date_time) {
            return $statements_source->getCodebase()->analysis_php_version_id >= 8_03_00
                ? Type::getNever()
                : Type::getFalse();
        }
        if ($has_date_time && !$has_false) {
            $class = $event->getCalledFqClasslikeName() ?? $event->getFqClasslikeName();

            return new Union([new TNamedObject($class, self::isCalledOnStatic($event, $statements_source, $class))]);
        }

        return null;
    }

    /**
     * Whether the date is of type `static`, which `modify()` returns then: `$this->modify()`, `parent::modify()`
     *
     * @psalm-capabilities read-props
     */
    private static function isCalledOnStatic(
        MethodReturnTypeProviderEvent $event,
        StatementsAnalyzer $statements_analyzer,
        string $class,
    ): bool {
        $stmt = $event->getStmt();
        $date_type = $stmt instanceof MethodCall
            ? $statements_analyzer->node_data->getType($stmt->var)
            : $event->getContext()->vars_in_scope['$this'] ?? null;

        foreach ($date_type?->getAtomicTypes() ?? [] as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && $atomic_type->is_static
                && strtolower($atomic_type->value) === strtolower($class)
            ) {
                return true;
            }
        }

        return false;
    }
}

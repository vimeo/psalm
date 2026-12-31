<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use PhpParser\Node\Arg;
use Psalm\Config;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Union;

/**
 * @internal
 */
final class PdoStatementReturnTypeProvider implements MethodReturnTypeProviderInterface
{
    // the values of the PDO::FETCH_* constants, which need the pdo extension
    private const FETCH_LAZY = 1;
    private const FETCH_ASSOC = 2;
    private const FETCH_NUM = 3;
    private const FETCH_BOTH = 4;
    private const FETCH_OBJ = 5;
    private const FETCH_BOUND = 6;
    private const FETCH_COLUMN = 7;
    private const FETCH_CLASS = 8;
    private const FETCH_NAMED = 11;
    private const FETCH_KEY_PAIR = 12;
    // its value changed in PHP 8.5
    private const FETCH_PROPS_LATE_FLAGS = 1_048_576 | 256;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['PDOStatement'];
    }

    #[Override]
    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        $config = Config::getInstance();
        $method_name_lowercase = $event->getMethodNameLowercase();

        if ($config->php_extensions["pdo"] === false) {
            return null;
        }

        if ($method_name_lowercase === 'fetch') {
            return self::handleFetch($event);
        }

        if ($method_name_lowercase === 'fetchall') {
            return self::handleFetchAll($event);
        }

        return null;
    }

    private static function handleFetch(MethodReturnTypeProviderEvent $event): ?Union
    {
        $fetch_mode = null;

        foreach ($event->getCallArgs() as $call_arg) {
            if ($call_arg->name === null || $call_arg->name->name === 'mode') {
                $fetch_mode = self::getFetchMode($event, $call_arg);
                break;
            }
        }

        $row_type = self::getRowType($fetch_mode);

        if ($row_type === null || $fetch_mode === self::FETCH_BOUND) {
            return $row_type;
        }

        return new Union([...$row_type->getAtomicTypes(), new TFalse()]);
    }

    private static function handleFetchAll(MethodReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        $fetch_mode = isset($call_args[0]) ? self::getFetchMode($event, $call_args[0]) : null;

        // each row is an entry of the same array
        if ($fetch_mode === self::FETCH_KEY_PAIR) {
            return self::getRowType($fetch_mode);
        }

        if ($fetch_mode === self::FETCH_LAZY) {
            return null;
        }

        $row_type = self::getRowType($fetch_mode);

        if ($fetch_mode === self::FETCH_CLASS
            && isset($call_args[1])
            && ($class_type = $event->getSource()->getNodeTypeProvider()->getType($call_args[1]->value))
            && $class_type->isSingleStringLiteral()
            && ($class_name = $class_type->getSingleStringLiteral()->value)
        ) {
            $row_type = new Union([new TNamedObject($class_name)]);
        }

        return $row_type === null ? null : new Union([Type::getListAtomic($row_type)]);
    }

    /**
     * The mode without PDO::FETCH_PROPS_LATE, which doesn't change what is fetched
     */
    private static function getFetchMode(MethodReturnTypeProviderEvent $event, Arg $arg): ?int
    {
        $type = $event->getSource()->getNodeTypeProvider()->getType($arg->value);

        return $type !== null && $type->isSingleIntLiteral()
            ? $type->getSingleIntLiteral()->value & ~self::FETCH_PROPS_LATE_FLAGS
            : null;
    }

    /**
     * What a fetched row is, null when the mode doesn't tell
     */
    private static function getRowType(?int $fetch_mode): ?Union
    {
        return match ($fetch_mode) {
            self::FETCH_ASSOC => new Union([new TArray([Type::getString(), self::getColumnValueType()])]),
            self::FETCH_BOTH, self::FETCH_KEY_PAIR => new Union([
                new TArray([Type::getArrayKey(), self::getColumnValueType()]),
            ]),
            self::FETCH_NUM => new Union([Type::getListAtomic(self::getColumnValueType())]),
            self::FETCH_NAMED => new Union([
                new TArray([
                    Type::getString(),
                    new Union([
                        new TScalar(),
                        new TNull(),
                        new TResource(),
                        Type::getListAtomic(self::getColumnValueType()),
                    ]),
                ]),
            ]),
            self::FETCH_COLUMN => self::getColumnValueType(),
            self::FETCH_BOUND => Type::getBool(),
            self::FETCH_OBJ => new Union([new TNamedObject('stdClass')]),
            self::FETCH_CLASS, self::FETCH_LAZY => new Union([new TObject()]),
            default => null,
        };
    }

    /**
     * LOB columns are fetched as stream resources by some drivers (pgsql, oci).
     *
     * @psalm-pure
     */
    private static function getColumnValueType(): Union
    {
        return new Union([
            new TScalar(),
            new TNull(),
            new TResource(),
        ]);
    }
}

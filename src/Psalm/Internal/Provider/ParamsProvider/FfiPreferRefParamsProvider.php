<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use Psalm\Plugin\EventHandler\Event\MethodParamsProviderEvent;
use Psalm\Plugin\EventHandler\MethodParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

/**
 * `FFI::memcmp()` and `FFI::cast()` take their pointers by reference only when they are given a variable
 * (`ZEND_SEND_PREFER_REF`)
 *
 * @internal
 */
final class FfiPreferRefParamsProvider implements MethodParamsProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['FFI'];
    }

    /**
     * @return ?array<int, FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    #[Override]
    public static function getMethodParams(MethodParamsProviderEvent $event): ?array
    {
        $call_args = $event->getCallArgs();

        if ($call_args === null) {
            return null;
        }

        switch ($event->getMethodNameLowercase()) {
            case 'memcmp':
                $pointer_type = (new Union([new TString(), new TNamedObject('FFI\\CData')]))->setFromDocblock();

                return [
                    self::getPointerParam($call_args, 0, 'ptr1', $pointer_type),
                    self::getPointerParam($call_args, 1, 'ptr2', $pointer_type),
                    new FunctionLikeParameter(
                        'size',
                        false,
                        new Union([new TIntRange(0, null)]),
                        Type::getInt(),
                        null,
                        null,
                        false,
                    ),
                ];

            case 'cast':
                return [
                    new FunctionLikeParameter(
                        'type',
                        false,
                        new Union([new TNamedObject('FFI\\CType'), new TString()]),
                        null,
                        null,
                        null,
                        false,
                    ),
                    self::getPointerParam(
                        $call_args,
                        1,
                        'ptr',
                        (new Union([
                            new TNamedObject('FFI\\CData'),
                            new TInt(),
                            new TFloat(),
                            new TBool(),
                            new TNull(),
                        ]))->setFromDocblock(),
                    ),
                ];
        }

        return null;
    }

    /**
     * @param list<Arg> $call_args
     * @psalm-capabilities read-props
     */
    private static function getPointerParam(
        array $call_args,
        int $offset,
        string $name,
        Union $type,
    ): FunctionLikeParameter {
        $arg = $call_args[$offset] ?? null;

        foreach ($call_args as $call_arg) {
            if ($call_arg->name !== null && $call_arg->name->name === $name) {
                $arg = $call_arg;
                break;
            }
        }

        if ($arg !== null && $arg->name !== null && $arg->name->name !== $name) {
            $arg = null;
        }

        return new FunctionLikeParameter(
            $name,
            $arg !== null && (
                $arg->value instanceof Variable
                || $arg->value instanceof ArrayDimFetch
                || $arg->value instanceof PropertyFetch
                || $arg->value instanceof StaticPropertyFetch
            ),
            $type,
            null,
            null,
            null,
            false,
        );
    }
}

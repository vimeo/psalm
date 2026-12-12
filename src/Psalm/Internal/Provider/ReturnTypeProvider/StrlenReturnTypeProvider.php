<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function count;
use function strlen;

/**
 * strlen() returns the length of a literal string, or one of the lengths of a few literals
 *
 * @internal
 */
final class StrlenReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    private const MAX_LITERALS = 64;

    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['strlen'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();

        if (count($call_args) !== 1 || $call_args[0]->unpack) {
            return null;
        }

        $statements_source = $event->getStatementsSource();
        $string_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value);

        if ($string_type === null || count($string_type->getAtomicTypes()) > self::MAX_LITERALS) {
            return null;
        }

        $lengths = [];

        foreach ($string_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return null;
            }

            $lengths[] = new TLiteralInt(strlen($atomic_type->value));
        }

        if ($lengths === []) {
            return null;
        }

        return TypeCombiner::combine($lengths, $statements_source->getCodebase());
    }
}

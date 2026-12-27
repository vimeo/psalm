<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Provider\FunctionCallEffectsInterface;
use Psalm\Internal\Provider\TypeOnlyReturnTypeProviderInterface;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;

use function count;
use function str_ireplace;
use function str_replace;

/**
 * @internal
 */
final class StrReplaceReturnTypeProvider implements TypeOnlyReturnTypeProviderInterface, FunctionCallEffectsInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'str_replace',
            'str_ireplace',
        ];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $values = [];

        foreach (self::getArgTypes($event) ?? [] as $type) {
            if (!$type?->isSingleStringLiteral()) {
                return null;
            }

            $values[] = $type->getSingleStringLiteral()->value;
        }

        if (!isset($values[0], $values[1], $values[2])) {
            return null;
        }

        return Type::getString(
            $event->getFunctionId() === 'str_ireplace'
                ? str_ireplace($values[0], $values[1], $values[2])
                : str_replace($values[0], $values[1], $values[2]),
        );
    }

    #[Override]
    public static function applyCallEffects(FunctionReturnTypeProviderEvent $event): array
    {
        [$search_type, $replace_type] = self::getArgTypes($event) ?? [null, null];
        $search_count = self::getElementCount($search_type);
        $replace_count = self::getElementCount($replace_type);

        if ($search_count !== null && $replace_count !== null && $replace_count < $search_count) {
            IssueBuffer::maybeAdd(
                new InvalidArgument(
                    'The replace array has fewer elements than the search array, the remaining searches '
                        . 'are replaced with an empty string',
                    $event->getCodeLocation(),
                    $event->getFunctionId(),
                ),
                $event->getStatementsSource()->getSuppressedIssues(),
            );
        }

        return [];
    }

    /**
     * The types of the search, the replacement and the subject, null if the arguments aren't given in that order
     *
     * @return array{?Union, ?Union, ?Union}|null
     */
    private static function getArgTypes(FunctionReturnTypeProviderEvent $event): ?array
    {
        $call_args = $event->getCallArgs();

        if (count($call_args) < 3) {
            // use the defaults, it will already report an error for the invalid params
            return null;
        }

        foreach ([$call_args[0], $call_args[1], $call_args[2]] as $call_arg) {
            if ($call_arg->unpack || $call_arg->name !== null) {
                return null;
            }
        }

        $types = $event->getStatementsSource()->getNodeTypeProvider();

        return [
            $types->getType($call_args[0]->value),
            $types->getType($call_args[1]->value),
            $types->getType($call_args[2]->value),
        ];
    }

    /**
     * The number of elements of an array with a known size, if it has some
     *
     * @psalm-pure
     */
    private static function getElementCount(?Union $type): ?int
    {
        if (!$type || !$type->isArray()) {
            return null;
        }

        $array = $type->getArray();
        if (!$array instanceof TKeyedArray || $array->fallback_params) {
            return null;
        }

        foreach ($array->properties as $property) {
            if ($property->possibly_undefined) {
                return null;
            }
        }

        return count($array->properties);
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\MethodReturnTypeProviderInterface;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function preg_match;

/**
 * Only the namespace axis selects DOMNameSpaceNode objects
 *
 * @internal
 */
final class DomXPathQueryReturnTypeProvider implements MethodReturnTypeProviderInterface
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function getClassLikeNames(): array
    {
        return ['DOMXPath'];
    }

    /**
     * @psalm-capabilities read-props
     */
    #[Override]
    public static function getMethodReturnType(MethodReturnTypeProviderEvent $event): ?Union
    {
        $source = $event->getSource();
        $call_args = $event->getCallArgs();

        if ($event->getMethodNameLowercase() !== 'query'
            || !$source instanceof StatementsAnalyzer
            || $call_args === []
            || $call_args[0]->unpack
            || !($expression_type = $source->node_data->getType($call_args[0]->value))
        ) {
            return null;
        }

        foreach ($expression_type->getAtomicTypes() as $atomic_type) {
            // the namespace axis, which XPath lets have whitespace before `::`, not `namespace-uri()`
            if (!$atomic_type instanceof TLiteralString || preg_match('/namespace\s*::/', $atomic_type->value) === 1) {
                return null;
            }
        }

        // as the false of the other internal methods is
        return new Union([
            new TGenericObject('DOMNodeList', [new Union([new TNamedObject('DOMNode')])]),
            new TFalse(),
        ], ['ignore_falsable_issues' => true]);
    }
}

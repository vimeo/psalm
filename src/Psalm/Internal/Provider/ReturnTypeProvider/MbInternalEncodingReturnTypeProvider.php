<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeChainState;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;

/**
 * @internal
 */
final class MbInternalEncodingReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['mb_internal_encoding'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $call_args = $event->getCallArgs();
        if ($call_args === []) {
            return Type::getString();
        }

        $source = $event->getStatementsSource();
        // PHP 8.0 made the parameter nullable, and throws for an unknown encoding instead of returning false
        $is_php_8 = $source->getCodebase()->analysis_php_version_id >= 8_00_00;

        if ($call_args[0]->unpack) {
            return new Union([new TString(), $is_php_8 ? new TTrue() : new TBool()]);
        }

        $encoding_type = $source->getNodeTypeProvider()->getType($call_args[0]->value) ?? Type::getMixed();

        if (!$is_php_8) {
            return $encoding_type->isNull() ? Type::getFalse() : Type::getBool();
        }

        if ($encoding_type->isNull()) {
            return Type::getString();
        }

        return NullsafeChainState::canBeNull($encoding_type)
            ? new Union([new TString(), new TTrue()])
            : Type::getTrue();
    }
}

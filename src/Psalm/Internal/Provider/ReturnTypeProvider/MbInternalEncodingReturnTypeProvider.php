<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObjectWithProperties;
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
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $call_args = $event->getCallArgs();
        if (!$call_args) {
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

        $return_types = [];
        foreach ($encoding_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNull) {
                $return_types[] = new TTrue();
            }

            // any other type, such as mixed or a template, may hold null
            if (!$atomic_type instanceof Scalar
                && !$atomic_type instanceof TNamedObject
                && !$atomic_type instanceof TObjectWithProperties
            ) {
                $return_types[] = new TString();
            }
        }

        return TypeCombiner::combine($return_types, $source->getCodebase());
    }
}

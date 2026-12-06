<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

/**
 * @internal
 */
final class GetClassMethodsReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'get_class_methods',
        ];
    }

    /**
     * Before PHP 8.0 the callmap allows null, which only happens for an unknown class name.
     */
    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): ?Union
    {
        $statements_source = $event->getStatementsSource();
        $call_args = $event->getCallArgs();
        if ($statements_source->getCodebase()->analysis_php_version_id >= 8_00_00 || !$call_args) {
            return null;
        }

        $first_arg_type = $statements_source->getNodeTypeProvider()->getType($call_args[0]->value);
        if ($first_arg_type === null) {
            return null;
        }

        foreach ($first_arg_type->getAtomicTypes() as $atomic_type) {
            $is_object = $atomic_type instanceof TTemplateParam
                ? $atomic_type->as->isObjectType()
                : $atomic_type instanceof TObject || $atomic_type instanceof TNamedObject;

            if (!$is_object) {
                return null;
            }
        }

        return Type::getList(Type::getNonFalsyString());
    }
}

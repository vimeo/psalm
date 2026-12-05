<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ParamsProvider;

use Override;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionParamsProviderEvent;
use Psalm\Plugin\EventHandler\FunctionParamsProviderInterface;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TNamedObject;

/**
 * Before PHP 8.0, array_key_exists() also takes an object (the one a check of it narrows a value to)
 *
 * @internal
 */
final class ArrayKeyExistsParamsProvider implements FunctionParamsProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return [
            'array_key_exists',
        ];
    }

    /**
     * @return ?list<FunctionLikeParameter>
     */
    #[Override]
    public static function getFunctionParams(FunctionParamsProviderEvent $event): ?array
    {
        $statements_source = $event->getStatementsSource();
        if (!$statements_source instanceof StatementsAnalyzer) {
            return null;
        }

        $codebase = $statements_source->getCodebase();

        if ($codebase->analysis_php_version_id >= 8_00_00) {
            return null;
        }

        $params = [];

        foreach ($codebase->functions->getStorage($statements_source, 'array_key_exists')->params as $param) {
            if ($param->name === 'array' && $param->type) {
                $param = $param->setType(
                    $param->type->getBuilder()->addType(new TNamedObject('ArrayAccess'))->freeze(),
                );
            }

            $params[] = $param;
        }

        return $params;
    }
}

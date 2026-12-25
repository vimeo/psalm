<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\ReturnTypeProvider;

use Override;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Plugin\EventHandler\Event\FunctionReturnTypeProviderEvent;
use Psalm\Plugin\EventHandler\FunctionReturnTypeProviderInterface;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Union;
use UnexpectedValueException;

/**
 * request_parse_body() gives what $_POST and $_FILES would hold
 *
 * @internal
 */
final class RequestParseBodyReturnTypeProvider implements FunctionReturnTypeProviderInterface
{
    /**
     * @return array<lowercase-string>
     * @psalm-pure
     */
    #[Override]
    public static function getFunctionIds(): array
    {
        return ['request_parse_body'];
    }

    #[Override]
    public static function getFunctionReturnType(FunctionReturnTypeProviderEvent $event): Union
    {
        $statements_analyzer = $event->getStatementsSource();
        if (!$statements_analyzer instanceof StatementsAnalyzer) {
            throw new UnexpectedValueException();
        }

        $php_version_id = $statements_analyzer->codebase->analysis_php_version_id;

        return new Union([
            TKeyedArray::make([
                VariableFetchAnalyzer::getGlobalType('$_POST', $php_version_id),
                VariableFetchAnalyzer::getGlobalType('$_FILES', $php_version_id),
            ], null, null, true),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class ExtSimplexmlStubTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'simplexml_import_dom accepts a node of the Dom namespace on PHP 8.4' => [
                'code' => <<<'PHP'
                    <?php
                    $xml = simplexml_import_dom(Dom\XMLDocument::createFromString('<root/>'));
                    PHP,
                'assertions' => [
                    '$xml' => 'SimpleXMLElement|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'simplexml_import_dom accepts SimpleXMLElement on PHP 8.1' => [
                'code' => <<<'PHP'
                    <?php
                    $xml = simplexml_import_dom(new SimpleXMLElement('<root/>'));
                    PHP,
                'assertions' => ['$xml===' => 'SimpleXMLElement|null'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'SimpleXMLElement implements RecursiveIterator on PHP 8.0' => [
                'code' => <<<'PHP'
                    <?php
                    function useRecursiveIterator(RecursiveIterator $xml): void {}

                    useRecursiveIterator(new SimpleXMLElement('<root/>'));
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'simplexml_import_dom rejects SimpleXMLElement on PHP 8.0' => [
                'code' => <<<'PHP'
                    <?php
                    simplexml_import_dom(new SimpleXMLElement('<root/>'));
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:2:22 - Argument 1 of simplexml_import_dom expects DOMNode',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'SimpleXMLElement exists without RecursiveIterator on PHP 7.4' => [
                'code' => <<<'PHP'
                    <?php
                    function useRecursiveIterator(RecursiveIterator $xml): void {}

                    useRecursiveIterator(new SimpleXMLElement('<root/>'));
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:22 - Argument 1 of useRecursiveIterator expects RecursiveIterator',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
        ];
    }
}

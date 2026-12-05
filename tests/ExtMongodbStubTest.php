<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ExtMongodbStubTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'Document and PackedArray are ArrayAccess' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param MongoDB\BSON\Document<int> $document
                     * @param MongoDB\BSON\PackedArray<string> $list
                     */
                    function f(MongoDB\BSON\Document $document, MongoDB\BSON\PackedArray $list): void {
                        $id = $document['_id'];
                        $first = $list[0];
                        $has_id = isset($document['_id']);
                        /** @psalm-check-type-exact $id = int */
                        /** @psalm-check-type-exact $first = string */
                        /** @psalm-check-type-exact $has_id = bool */
                    }
                    function g(MongoDB\BSON\Document $document): mixed {
                        return $document['_id'];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
        ];
    }
}

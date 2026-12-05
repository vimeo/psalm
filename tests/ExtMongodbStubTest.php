<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class ExtMongodbStubTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'Document supports array access' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return mixed */
                    function f(MongoDB\BSON\Document $document) {
                        if (isset($document['_id'])) {
                            return $document['_id'];
                        }
                        return null;
                    }
                    PHP,
            ],
            'Document array access returns the value type' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param MongoDB\BSON\Document<int> $document */
                    function f(MongoDB\BSON\Document $document): void {
                        $id = $document['_id'];
                        /** @psalm-check-type-exact $id = int */
                    }
                    PHP,
            ],
            'PackedArray array access returns the value type' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param MongoDB\BSON\PackedArray<string> $array */
                    function f(MongoDB\BSON\PackedArray $array): void {
                        $first = $array[0];
                        /** @psalm-check-type-exact $first = string */
                    }
                    PHP,
            ],
            'Document accepts integer keys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return mixed */
                    function f(MongoDB\BSON\Document $document, int $i) {
                        return $document[0] ?? $document[$i];
                    }
                    PHP,
            ],
            'isset accepts any key' => [
                'code' => <<<'PHP'
                    <?php
                    function f(MongoDB\BSON\Document $document, MongoDB\BSON\PackedArray $array): bool {
                        return isset($document[1.5]) || isset($array['_id']);
                    }
                    PHP,
            ],
            'Document and PackedArray are BSON types' => [
                'code' => <<<'PHP'
                    <?php
                    function type(MongoDB\BSON\Type $type): void {}

                    function f(MongoDB\BSON\Document $document, MongoDB\BSON\PackedArray $array): void {
                        type($document);
                        type($array);
                    }
                    PHP,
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
            'Document keys are integers or strings' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return mixed */
                    function f(MongoDB\BSON\Document $document) {
                        return $document[1.5];
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'PackedArray keys are integers' => [
                'code' => <<<'PHP'
                    <?php
                    /** @return mixed */
                    function f(MongoDB\BSON\PackedArray $array) {
                        return $array['_id'];
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'Document is read-only' => [
                'code' => <<<'PHP'
                    <?php
                    function f(MongoDB\BSON\Document $document): void {
                        $document['_id'] = 1;
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'Document keys cannot be unset' => [
                'code' => <<<'PHP'
                    <?php
                    function f(MongoDB\BSON\Document $document): void {
                        unset($document['_id']);
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'PackedArray is read-only' => [
                'code' => <<<'PHP'
                    <?php
                    function f(MongoDB\BSON\PackedArray $array): void {
                        $array[0] = 1;
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
        ];
    }
}

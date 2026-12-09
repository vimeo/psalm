<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class MethodCallArgumentsEvaluatedOnceTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'argumentsOfAMethodOfAReceiverWithAMixedTypeAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x): void {}
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function fooOrMixed(Foo $f, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $f : $m;
                        $r->foo($i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function mixedOrFoo(Foo $f, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $m : $f;
                        $r->foo($i++);
                        return $i;
                    }

                    /** @return 1 */
                    function nullOrFoo(?Foo $f): int {
                        $i = 0;
                        $f->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedAssignment', 'PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfAReceiverWithAClassWithoutTheMethodAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x): void {}
                    }
                    final class Other {}

                    /** @return 1 */
                    function missingFirst(Other|Foo $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }

                    /** @return 1 */
                    function existingFirst(Foo|Other $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod', 'PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
        ];
    }
}

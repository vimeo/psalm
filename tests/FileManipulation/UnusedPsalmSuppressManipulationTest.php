<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;

final class UnusedPsalmSuppressManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'removeADocblockThatOnlySuppressesInVain' => [
                'input' => '<?php
                    /** @psalm-suppress UndefinedFunction */
                    $a = 5;

                    /** @psalm-suppress UndefinedFunction */
                    undefined_function();',
                'output' => '<?php
                    $a = 5;

                    /** @psalm-suppress UndefinedFunction */
                    undefined_function();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeTheIssuesSuppressedInVainFromAList' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress InvalidArgument, UndefinedFunction, MixedAssignment because of the legacy API
                     */
                    undefined_function();',
                'output' => '<?php
                    /**
                     * @psalm-suppress UndefinedFunction because of the legacy API
                     */
                    undefined_function();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeTheTagButKeepTheRestOfTheDocblock' => [
                'input' => '<?php
                    /**
                     * Returns one.
                     *
                     * @psalm-suppress InvalidReturnType
                     *   it used to return a string
                     * @return int
                     */
                    function one(): int {
                        return 1;
                    }

                    /**
                     * Returns two.
                     *
                     * @psalm-suppress InvalidReturnType
                     */
                    function two(): int {
                        return 2;
                    }',
                'output' => '<?php
                    /**
                     * Returns one.
                     *
                     * @return int
                     */
                    function one(): int {
                        return 1;
                    }

                    /**
                     * Returns two.
                     */
                    function two(): int {
                        return 2;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainOfAClassAndOfAnArgument' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress PropertyNotSetInConstructor
                     */
                    final class A {
                        public function f(int $i): int {
                            return $i;
                        }
                    }

                    (new A())->f(/** @psalm-suppress InvalidArgument */ 5);',
                'output' => '<?php
                    final class A {
                        public function f(int $i): int {
                            return $i;
                        }
                    }

                    (new A())->f(5);',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'keepTheSuppressionsOfADocblockThatSuppressesUnusedPsalmSuppress' => [
                'input' => '<?php
                    /** @psalm-suppress UndefinedFunction, UnusedPsalmSuppress */
                    $a = 5;',
                'output' => '<?php
                    /** @psalm-suppress UndefinedFunction, UnusedPsalmSuppress */
                    $a = 5;',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
        ];
    }
}

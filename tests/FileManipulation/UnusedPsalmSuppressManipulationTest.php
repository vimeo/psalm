<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;

use function str_replace;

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
            'keepTheTextAfterTheTagOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     *   it used to return a string
                     *
                     * Important documentation of the function.
                     * Second line.
                     */
                    function one(): int {
                        return 1;
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    /**
                     *
                     * Important documentation of the function.
                     * Second line.
                     */
                    function one(): int {
                        return 1;
                    }'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeTheEmptyLineLeftAtTheEndOfTheDocblockOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /**
                     * Returns one.
                     *
                     * @psalm-suppress InvalidReturnType
                     */
                    function one(): int {
                        return 1;
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    /**
                     * Returns one.
                     */
                    function one(): int {
                        return 1;
                    }'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeADocblockThatOnlySuppressesInVainInACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /** @psalm-suppress InvalidReturnType */
                    function one(): int {
                        return 1;
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     */
                    function two(): int {
                        return 1;
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    function one(): int {
                        return 1;
                    }

                    function two(): int {
                        return 1;
                    }'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'keepTheLineBreakAfterATagOnTheFirstLineOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /** @psalm-suppress InvalidReturnType
                     * Returns one.
                     */
                    function one(): int {
                        return 1;
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    /**
                     * Returns one.
                     */
                    function one(): int {
                        return 1;
                    }'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'keepTheDocblockWhoseTextContainsTheStartOfADocblock' => [
                'input' => '<?php
                    /**
                     * Globs like src/**
                     * @psalm-suppress InvalidReturnType
                     */
                    function six(): int {
                        return 6;
                    }',
                'output' => '<?php
                    /**
                     * Globs like src/**
                     */
                    function six(): int {
                        return 6;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainFromADocblockPsalterRewritesForAReturnType' => [
                'input' => '<?php
                    /**
                     * Returns five.
                     *
                     * @psalm-suppress InvalidReturnType
                     */
                    function five() {
                        return 5;
                    }',
                'output' => '<?php
                    /**
                     * Returns five.
                     *
                     * @psalm-return 5
                     */
                    function five(): int {
                        return 5;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainFromAMethodDocblockPsalterRewrites' => [
                'input' => '<?php
                    final class A {
                        /**
                         * Returns five.
                         *
                         * @psalm-suppress InvalidReturnType
                         */
                        public function five() {
                            return 5;
                        }
                    }',
                'output' => '<?php
                    final class A {
                        /**
                         * Returns five.
                         *
                         * @psalm-return 5
                         */
                        public function five(): int {
                            return 5;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'replaceADocblockLeftWithoutTagsByTheReturnTypePsalterAdds' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     */
                    function five() {
                        return 5;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return 5
                     */
                    function five(): int {
                        return 5;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'removeADocblockLeftEmptyWhenPsalterOnlyAddsANativeReturnType' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     */
                    function same(int $i) {
                        return $i;
                    }',
                'output' => '<?php
                    function same(int $i): int {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainFromADocblockOnTheLineOfTheFunction' => [
                'input' => '<?php
                    /** @psalm-suppress InvalidReturnType */ function five() {
                        return 5;
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return 5
                     */
                    function five(): int {
                        return 5;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainFromAPropertyDocblockPsalterRewrites' => [
                'input' => '<?php
                    final class A {
                        /**
                         * The count.
                         *
                         * @psalm-suppress PropertyNotSetInConstructor
                         */
                        public $count = 5;
                    }',
                'output' => '<?php
                    final class A {
                        /**
                         * The count.
                         *
                         * @var int
                         *
                         * @psalm-var 5
                         */
                        public int $count = 5;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'MissingPropertyType'],
                'safe_types' => true,
            ],
            'removeASuppressionInVainAndFixLegacySyntaxInADocblockPsalterRewrites' => [
                'input' => '<?php
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @param list<empty> $a
                     */
                    function f(array $a) {
                        return $a;
                    }',
                'output' => '<?php
                    /**
                     * @param array{} $a
                     *
                     * @psalm-return array<never, never>
                     */
                    function f(array $a): array {
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedPsalmSuppress', 'LegacySyntax', 'MissingReturnType'],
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
            'keepTheSuppressionOfAPossiblyUndefinedVariable' => [
                'input' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $b): void {
                        if ($b) {
                            $x = 1;
                        }
                        /** @psalm-suppress PossiblyUndefinedVariable */
                        echo $x;
                    }',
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

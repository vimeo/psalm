<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

use function str_replace;

/**
 * @psalm-immutable
 */
final class UnnecessaryVarAnnotationManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'removeSingleLineVarAnnotation' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'dontRemoveUnnecessaryVarAnnotationSuppressedByTheConfig' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('UnnecessaryVarAnnotation', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'keepVarAnnotationALaterDoWhilePassNeeds' => [
                'input' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @return list<string> */
                    function f(Node $source): array {
                        $out = [];
                        do {
                            /** @var Node $source */
                            $previous = $source->previous;
                            $out[] = $source->label;
                            $source = $previous;
                        } while (count($out) < 10);

                        return $out;
                    }',
                'output' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @return list<string> */
                    function f(Node $source): array {
                        $out = [];
                        do {
                            /** @var Node $source */
                            $previous = $source->previous;
                            $out[] = $source->label;
                            $source = $previous;
                        } while (count($out) < 10);

                        return $out;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'keepVarAnnotationALaterLoopPassNeeds' => [
                'input' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @return list<string> */
                    function f(Node $source): array {
                        $out = [];
                        while (count($out) < 10) {
                            /** @var Node $source */
                            $previous = $source->previous;
                            $out[] = $source->label;
                            $source = $previous;
                        }

                        return $out;
                    }',
                'output' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @return list<string> */
                    function f(Node $source): array {
                        $out = [];
                        while (count($out) < 10) {
                            /** @var Node $source */
                            $previous = $source->previous;
                            $out[] = $source->label;
                            $source = $previous;
                        }

                        return $out;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'keepVarAnnotationALaterPassOfTheOuterLoopNeeds' => [
                'input' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @param list<Node> $nodes */
                    function f(Node $source, array $nodes): void {
                        foreach ($nodes as $_) {
                            foreach ($nodes as $node) {
                                /** @var Node $source */
                                $label = $source->label;
                                echo $label;
                            }
                            $source = $source->previous;
                        }
                    }',
                'output' => '<?php
                    final class Node {
                        public ?Node $previous = null;
                        public string $label = "";
                    }

                    /** @param list<Node> $nodes */
                    function f(Node $source, array $nodes): void {
                        foreach ($nodes as $_) {
                            foreach ($nodes as $node) {
                                /** @var Node $source */
                                $label = $source->label;
                                echo $label;
                            }
                            $source = $source->previous;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationEveryLoopPassFindsUnnecessary' => [
                'input' => '<?php
                    function g(): string { return "a"; }
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        $x = 0;
                        do {
                            foreach ($xs as $v) {
                                /** @var string */
                                $w = g();
                                echo $w, $x;
                                $x = $v;
                            }
                        } while ($x !== "a");
                    }',
                'output' => '<?php
                    function g(): string { return "a"; }
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        $x = 0;
                        do {
                            foreach ($xs as $v) {
                                $w = g();
                                echo $w, $x;
                                $x = $v;
                            }
                        } while ($x !== "a");
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeSingleLineVarAnnotationFlipped' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var "a"|"b" */
                    $b = foo();

                    /** @var string */
                    $a = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var "a"|"b" */
                    $b = foo();

                    $a = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeSingleLineVarAnnotationAndType' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /** @var string $a */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeMultipleLineVarAnnotation' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /**
                     * @var string
                     */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeMultipleLineVarAnnotationKeepComment' => [
                'input' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /**
                     * @var string
                     * this comment should stay
                     */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'output' => '<?php
                    function foo() : string {
                        return "hello";
                    }

                    /**
                     * this comment should stay
                     */
                    $a = foo();

                    /** @var "a"|"b" */
                    $b = foo();',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeMultipleLineVarAnnotationOnce' => [
                'input' => '<?php
                    /** @return string[] */
                    function foo() : array {
                        return ["hello"];
                    }

                    /**
                     * @var int $k
                     * @var string $v
                     */
                    foreach (foo() as $k => $v) {}',
                'output' => '<?php
                    /** @return string[] */
                    function foo() : array {
                        return ["hello"];
                    }

                    /**
                     * @var int $k
                     */
                    foreach (foo() as $k => $v) {}',
                'php_version' => '5.6',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removePsalmVarAnnotationAndKeepTheOtherTags' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * The greeting
                     *
                     * @psalm-var string
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * The greeting
                     *
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removePsalmVarAnnotationAndKeepTheVarOfAnotherVariable' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(int|string $b): void {
                        /**
                         * @var int $b needed
                         * @psalm-var string $a
                         * @psalm-suppress MixedAssignment
                         */
                        $a = foo();
                        echo $a, $b;
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(int|string $b): void {
                        /**
                         * @var int $b needed
                         * @psalm-suppress MixedAssignment
                         */
                        $a = foo();
                        echo $a, $b;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeSingleLinePsalmVarAnnotation' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @psalm-var string */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removePsalmVarAnnotationWithTheVarItOverrides' => [
                'input' => '<?php
                    /** @return non-empty-string */
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * The greeting
                     *
                     * @var string $a
                     * @psalm-var non-empty-string $a
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();',
                'output' => '<?php
                    /** @return non-empty-string */
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * The greeting
                     *
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removePsalmVarAnnotationWithTheVarItOverridesInADestructuring' => [
                'input' => '<?php
                    /** @return array{string, int} */
                    function pair(): array {
                        return ["a", 1];
                    }

                    /**
                     * @var array{non-empty-string, int}
                     * @var string $a
                     * @psalm-var non-empty-string $a
                     */
                    [$a, $b] = pair();
                    echo $a, $b;',
                'output' => '<?php
                    /** @return array{string, int} */
                    function pair(): array {
                        return ["a", 1];
                    }

                    /**
                     * @var array{non-empty-string, int}
                     */
                    [$a, $b] = pair();
                    echo $a, $b;',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removePsalmVarAnnotationAndKeepThePhpstanVarItOverrides' => [
                'input' => '<?php
                    /** @return non-empty-string */
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @phpstan-var non-empty-string $a
                     * @psalm-var non-empty-string $a
                     */
                    $a = foo();',
                'output' => '<?php
                    /** @return non-empty-string */
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @phpstan-var non-empty-string $a
                     */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'keepPsalmVarAnnotationThatOverridesAPhpstanVarOfAnotherType' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @phpstan-var non-empty-string $a
                     * @psalm-var string $a
                     */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @phpstan-var non-empty-string $a
                     * @psalm-var string $a
                     */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'keepUnnecessaryPhpstanVarAnnotation' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @phpstan-var string */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @phpstan-var string */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationOnTheLastLineOfTheDocblock' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @psalm-suppress MixedAssignment
                     * @var string $a */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /**
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationOnTheFirstLineOfTheDocblock' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @var string $a
                     * @psalm-suppress MixedAssignment */
                    $a = foo();',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** 
                     * @psalm-suppress MixedAssignment */
                    $a = foo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationOnTheFirstLineOfTheDocblockOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @var string $a
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();'),
                'output' => str_replace("\n", "\r\n", '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** 
                     * @psalm-suppress MixedAssignment
                     */
                    $a = foo();'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeSeveralVarAnnotationsOfADocblock' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $b, int $c, int|string $d): void {
                        /**
                         * @var string $a
                         * @var string $b
                         * @var int $d
                         * @psalm-var int $c
                         */
                        $a = foo();
                        echo $a, $b, $c, $d;
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $b, int $c, int|string $d): void {
                        /**
                         * @var int $d
                         */
                        $a = foo();
                        echo $a, $b, $c, $d;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeADocblockOfWhichEachVarAnnotationIsUnnecessary' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $ab): void {
                        /**
                         * @var string $ab
                         * @var string $a
                         */
                        $a = foo();
                        echo $a, $ab;
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $ab): void {
                        $a = foo();
                        echo $a, $ab;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeSeveralVarAnnotationsOfADocblockInALoop' => [
                'input' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $b, int $n): void {
                        while ($n-- > 0) {
                            /**
                             * @var string $a
                             * @var string $b
                             * @psalm-suppress MixedAssignment
                             */
                            $a = foo();
                            echo $a, $b;
                            $b = $a;
                        }
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }

                    function f(string $b, int $n): void {
                        while ($n-- > 0) {
                            /**
                             * @psalm-suppress MixedAssignment
                             */
                            $a = foo();
                            echo $a, $b;
                            $b = $a;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationWithATypeOnSeveralLines' => [
                'input' => '<?php
                    /** @return array{a: int, b: int, c: int, d: int} */
                    function shape(): array {
                        return ["a" => 1, "b" => 2, "c" => 3, "d" => 4];
                    }

                    /**
                     * @psalm-var array{
                     *     a: int,
                     *     b: int,
                     *     c: int,
                     *     d: int,
                     * } $a
                     * @psalm-suppress MixedAssignment
                     */
                    $a = shape();',
                'output' => '<?php
                    /** @return array{a: int, b: int, c: int, d: int} */
                    function shape(): array {
                        return ["a" => 1, "b" => 2, "c" => 3, "d" => 4];
                    }

                    /**
                     * @psalm-suppress MixedAssignment
                     */
                    $a = shape();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationWithATypeOnSeveralLinesOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /** @return array{a: int, b: int, c: int, d: int} */
                    function shape(): array {
                        return ["a" => 1, "b" => 2, "c" => 3, "d" => 4];
                    }

                    /**
                     * @psalm-var array{
                     *     a: int,
                     *     b: int,
                     *     c: int,
                     *     d: int,
                     * } $a
                     * @psalm-suppress MixedAssignment
                     */
                    $a = shape();'),
                'output' => str_replace("\n", "\r\n", '<?php
                    /** @return array{a: int, b: int, c: int, d: int} */
                    function shape(): array {
                        return ["a" => 1, "b" => 2, "c" => 3, "d" => 4];
                    }

                    /**
                     * @psalm-suppress MixedAssignment
                     */
                    $a = shape();'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
            'removeVarAnnotationsOfACrlfFile' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    function foo(): string {
                        return "hello";
                    }

                    /** @var string */
                    $a = foo();

                    /**
                     * @var string
                     */
                    $b = foo();

                    /**
                     * The greeting
                     * @psalm-var string
                     */
                    $c = foo();'),
                'output' => str_replace("\n", "\r\n", '<?php
                    function foo(): string {
                        return "hello";
                    }

                    $a = foo();

                    $b = foo();

                    /**
                     * The greeting
                     */
                    $c = foo();'),
                'php_version' => '8.0',
                'issues_to_fix' => ['UnnecessaryVarAnnotation'],
                'safe_types' => true,
            ],
        ];
    }
}

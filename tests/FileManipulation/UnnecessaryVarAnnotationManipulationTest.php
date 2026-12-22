<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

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
        ];
    }
}

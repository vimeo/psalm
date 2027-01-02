<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

final class RedundantCastManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'RemoveRedundantCast' => [
                'input' => '<?php
                    $test = 1;
                    (int)$test;
                ',
                'output' => '<?php
                    $test = 1;
                    $test;
                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'dontRemoveRedundantCastSuppressedInTheDocblock' => [
                'input' => '<?php
                    /** @psalm-suppress RedundantCast */
                    function f(int $test): int {
                        return (int)$test;
                    }
                ',
                'output' => '<?php
                    /** @psalm-suppress RedundantCast */
                    function f(int $test): int {
                        return (int)$test;
                    }
                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'dontRemoveRedundantCastSuppressedByTheConfig' => [
                'input' => '<?php
                    $test = 1;
                    (int)$test;
                ',
                'output' => '<?php
                    $test = 1;
                    (int)$test;
                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('RedundantCast', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'RemoveRedundantCastOfParenthesizedOperand' => [
                'input' => '<?php
                    function a(string $first, string $last): string {
                        return (string) ($first . " " . $last);
                    }
                ',
                'output' => '<?php
                    function a(string $first, string $last): string {
                        return ($first . " " . $last);
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'RemoveRedundantCastOfParenthesizedOperandWithoutSpace' => [
                'input' => '<?php
                    function a(bool $a, bool $b): bool {
                        return (bool)($a && $b);
                    }
                ',
                'output' => '<?php
                    function a(bool $a, bool $b): bool {
                        return ($a && $b);
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'RemoveRedundantCastWithSpacesInsideParentheses' => [
                'input' => '<?php
                    function a(int $i): int {
                        return ( int )   ($i);
                    }
                ',
                'output' => '<?php
                    function a(int $i): int {
                        return ($i);
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'RemoveNestedRedundantCasts' => [
                'input' => '<?php
                    function a(int $i): int {
                        return (int) (int) $i;
                    }
                ',
                'output' => '<?php
                    function a(int $i): int {
                        return $i;
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'keepCastALaterLoopPassNeeds' => [
                'input' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        $x = 0;
                        foreach ($xs as $v) {
                            echo (int) $x;
                            $x = $v;
                        }
                    }
                ',
                'output' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        $x = 0;
                        foreach ($xs as $v) {
                            echo (int) $x;
                            $x = $v;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'keepStringCastALaterLoopPassNeeds' => [
                'input' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $x = "";
                        foreach ($xs as $v) {
                            echo (string) $x;
                            $x = $v;
                        }
                    }
                ',
                'output' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $x = "";
                        foreach ($xs as $v) {
                            echo (string) $x;
                            $x = $v;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'keepCastsOfOtherKindsALaterLoopPassNeeds' => [
                'input' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $f = 1.5;
                        $b = true;
                        $o = new stdClass();
                        $a = [];
                        foreach ($xs as $v) {
                            var_dump((float) $f, (bool) $b, (object) $o, (array) $a);
                            $f = $v;
                            $b = $v;
                            $o = $v;
                            $a = $v;
                        }
                    }
                ',
                'output' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $f = 1.5;
                        $b = true;
                        $o = new stdClass();
                        $a = [];
                        foreach ($xs as $v) {
                            var_dump((float) $f, (bool) $b, (object) $o, (array) $a);
                            $f = $v;
                            $b = $v;
                            $o = $v;
                            $a = $v;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast'],
                'safe_types' => true,
            ],
            'RemoveRedundantCastGivenDocblockType' => [
                'input' => '<?php
                    /** @param int $test */
                    function a($test){
                        (int)$test;
                    }

                ',
                'output' => '<?php
                    /** @param int $test */
                    function a($test){
                        $test;
                    }

                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => false,
            ],
            'keepCastGivenDocblockTypeByDefault' => [
                'input' => '<?php
                    final class Cache {
                        /** @var int */
                        private $ttl = 0;

                        /** @param int $ttl */
                        public function setTtl($ttl): void {
                            $this->ttl = (int) $ttl;
                        }
                    }
                ',
                'output' => '<?php
                    final class Cache {
                        /** @var int */
                        private $ttl = 0;

                        /** @param int $ttl */
                        public function setTtl($ttl): void {
                            $this->ttl = (int) $ttl;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => null,
            ],
            'keepCastGivenDocblockTypeWithSafeTypes' => [
                'input' => '<?php
                    final class Cache {
                        /** @var int */
                        private $ttl = 0;

                        /** @param int $ttl */
                        public function setTtl($ttl): void {
                            $this->ttl = (int) $ttl;
                        }
                    }
                ',
                'output' => '<?php
                    final class Cache {
                        /** @var int */
                        private $ttl = 0;

                        /** @param int $ttl */
                        public function setTtl($ttl): void {
                            $this->ttl = (int) $ttl;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => true,
            ],
            'keepCastOfATraitThatADocblockTypesInOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait HasTtl {
                        public function ttl(): int {
                            return (int) $this->ttl;
                        }
                    }

                    final class Native {
                        use HasTtl;

                        private int $ttl = 0;
                    }

                    final class Docblock {
                        use HasTtl;

                        /** @var int */
                        private $ttl = 0;
                    }
                ',
                'output' => '<?php
                    trait HasTtl {
                        public function ttl(): int {
                            return (int) $this->ttl;
                        }
                    }

                    final class Native {
                        use HasTtl;

                        private int $ttl = 0;
                    }

                    final class Docblock {
                        use HasTtl;

                        /** @var int */
                        private $ttl = 0;
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCast', 'RedundantCastGivenDocblockType'],
                'safe_types' => null,
            ],
            'keepCastGivenDocblockTypeALaterLoopPassNeeds' => [
                'input' => '<?php
                    /**
                     * @param int $start
                     * @param list<string> $xs
                     */
                    function f($start, array $xs): void {
                        $x = $start;
                        foreach ($xs as $v) {
                            echo (int) $x;
                            $x = $v;
                        }
                    }
                ',
                'output' => '<?php
                    /**
                     * @param int $start
                     * @param list<string> $xs
                     */
                    function f($start, array $xs): void {
                        $x = $start;
                        foreach ($xs as $v) {
                            echo (int) $x;
                            $x = $v;
                        }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => false,
            ],
            'keepObjectCastOfATemplateThatMayNotBeAnObject' => [
                'input' => '<?php
                    /**
                     * @template T of object|int
                     * @param T $value
                     */
                    function f($value): object {
                        return (object) $value;
                    }
                ',
                'output' => '<?php
                    /**
                     * @template T of object|int
                     * @param T $value
                     */
                    function f($value): object {
                        return (object) $value;
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => false,
            ],
            'dontRemoveRedundantCastGivenDocblockTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    /** @param int $test */
                    function a($test){
                        (int)$test;
                    }

                ',
                'output' => '<?php
                    /** @param int $test */
                    function a($test){
                        (int)$test;
                    }

                ',
                'php_version' => '5.6',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('RedundantCastGivenDocblockType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'RemoveRedundantCastGivenDocblockTypeOfParenthesizedOperand' => [
                'input' => '<?php
                    /** @param int $test */
                    function a($test) {
                        return (int) ($test);
                    }
                ',
                'output' => '<?php
                    /** @param int $test */
                    function a($test) {
                        return ($test);
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['RedundantCastGivenDocblockType'],
                'safe_types' => false,
            ],
        ];
    }
}

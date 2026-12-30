<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\Config\Plugin\ExactReceiverFixer;
use Psalm\Tests\TestConfig;

final class UndefinedVariableManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'possiblyUndefinedVariableInIfElseifOfAFunction' => [
                'input' => '<?php
                    function g(): void {
                        if (rand(0, 1)) {
                            $a = 1;
                        } elseif (rand(0, 1)) {
                            $a = "b";
                        }

                        echo $a;
                    }',
                'output' => '<?php
                    function g(): void {
                        $a = null;
                        if (rand(0, 1)) {
                            $a = 1;
                        } elseif (rand(0, 1)) {
                            $a = "b";
                        }

                        echo $a;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInLoopOfAClosureWithAByRefUse' => [
                'input' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void {
                            foreach ($a as $v) {
                                $x = 1;
                            }

                            echo $x;
                            ++$n;
                        };
                        $c();
                    }',
                'output' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void {
                            $x = null;
                            foreach ($a as $v) {
                                $x = 1;
                            }

                            echo $x;
                            ++$n;
                        };
                        $c();
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInIfOfAClosureWithAByRefUse' => [
                'input' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void {
                            if ($a) {
                                $x = 1;
                            }

                            echo $x;
                            ++$n;
                        };
                        $c();
                    }',
                'output' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void {
                            $x = null;
                            if ($a) {
                                $x = 1;
                            }

                            echo $x;
                            ++$n;
                        };
                        $c();
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInLoopAfterOtherCodeOnItsLine' => [
                'input' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void { foreach ($a as $v) { $x = 1; } echo $x; ++$n; };
                        $c();
                    }',
                'output' => '<?php
                    function f(array $a): void {
                        $n = 0;
                        $c = function () use (&$n, $a): void { $x = null;
                        foreach ($a as $v) { $x = 1; } echo $x; ++$n; };
                        $c();
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInAnAssignedTernary' => [
                'input' => '<?php
                    function f(bool $c): void {
                        $y = $c ? ($x = 1) : 2;
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        $x = null;
                        $y = $c ? ($x = 1) : 2;
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryArgument' => [
                'input' => '<?php
                    function f(bool $c): void {
                        var_dump($c ? ($x = 1) : 2);
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        $x = null;
                        var_dump($c ? ($x = 1) : 2);
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInAnAssignedMatch' => [
                'input' => '<?php
                    function f(bool $c): void {
                        $y = match ($c) { true => ($x = 1), false => 2 };
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        $x = null;
                        $y = match ($c) { true => ($x = 1), false => 2 };
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInAReturnedTernary' => [
                'input' => '<?php
                    function f(bool $c): int {
                        return ($c ? ($x = 1) : 2) + $x;
                    }',
                'output' => '<?php
                    function f(bool $c): int {
                        $x = null;
                        return ($c ? ($x = 1) : 2) + $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfAnIfCondition' => [
                'input' => '<?php
                    function f(bool $c): void {
                        if ($c ? ($x = 1) : 2) {
                        }
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        $x = null;
                        if ($c ? ($x = 1) : 2) {
                        }
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfAnElseifCondition' => [
                'input' => '<?php
                    function f(bool $c, bool $d): void {
                        if ($d) {
                            echo 1;
                        } elseif ($c ? ($x = 1) : 2) {
                            echo 2;
                        }
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c, bool $d): void {
                        $x = null;
                        if ($d) {
                            echo 1;
                        } elseif ($c ? ($x = 1) : 2) {
                            echo 2;
                        }
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryAfterOtherCodeOnItsLine' => [
                'input' => '<?php
                    function f(bool $c): void {
                        echo 1; $y = $c ? ($x = 1) : 2;
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        echo 1; $x = null;
                        $y = $c ? ($x = 1) : 2;
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOnTheSecondLineOfItsStatement' => [
                'input' => '<?php
                    function f(bool $c): void {
                        var_dump(
                            $c ? ($x = 1) : 2,
                        );
                        echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void {
                        $x = null;
                        var_dump(
                            $c ? ($x = 1) : 2,
                        );
                        echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfAnArrowFunction' => [
                'input' => '<?php
                    $f = fn(bool $c): int => ($c ? ($x = 1) : 2) + $x;',
                'output' => '<?php
                    $f = fn(bool $c): int => ($c ? ($x = 1) : 2) + $x;',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfAPropertyHook' => [
                'input' => '<?php
                    class A {
                        public int $p = 0 {
                            get => ($this->q() ? ($x = 1) : 2) + $x;
                        }

                        private function q(): bool {
                            return true;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public int $p = 0 {
                            get => ($this->q() ? ($x = 1) : 2) + $x;
                        }

                        private function q(): bool {
                            return true;
                        }
                    }',
                'php_version' => '8.4',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfASetPropertyHook' => [
                'input' => '<?php
                    class A {
                        public int $p = 0 {
                            set => ($this->q() ? ($x = 1) : 2) + $x;
                        }

                        private function q(): bool {
                            return true;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public int $p = 0 {
                            set => ($this->q() ? ($x = 1) : 2) + $x;
                        }

                        private function q(): bool {
                            return true;
                        }
                    }',
                'php_version' => '8.4',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInATernaryOfAShortEchoTag' => [
                'input' => '<?php
                    function f(bool $c): void { ?>
                        <b><?= $c ? ($x = 1) : 2 ?></b>
                        <?php echo $x;
                    }',
                'output' => '<?php
                    function f(bool $c): void { ?>
                        <b><?= $c ? ($x = 1) : 2 ?></b>
                        <?php echo $x;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariable' => [
                'input' => '<?php
                    $flag = rand(0, 1);
                    $otherflag = rand(0, 1);
                    $yetanotherflag = rand(0, 1);

                    if ($flag) {
                        if ($otherflag) {
                            $a = 5;
                        }

                        echo $a;
                    }

                    if ($flag) {
                        if ($yetanotherflag) {
                            $a = 5;
                        }

                        echo $a;
                    }',
                'output' => '<?php
                    $flag = rand(0, 1);
                    $otherflag = rand(0, 1);
                    $yetanotherflag = rand(0, 1);

                    $a = null;
                    if ($flag) {
                        if ($otherflag) {
                            $a = 5;
                        }

                        echo $a;
                    }

                    if ($flag) {
                        if ($yetanotherflag) {
                            $a = 5;
                        }

                        echo $a;
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'twoPossiblyUndefinedVariables' => [
                'input' => '<?php
                    if (rand(0, 1)) {
                      $a = 1;
                      $b = 2;
                    }

                    echo $a;
                    echo $b;',
                'output' => '<?php
                    $a = null;
                    $b = null;
                    if (rand(0, 1)) {
                      $a = 1;
                      $b = 2;
                    }

                    echo $a;
                    echo $b;',
                'php_version' => '5.6',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableInElse' => [
                'input' => '<?php
                    if (rand(0, 1)) {
                      // do nothing
                    } else {
                        $a = 5;
                    }

                    echo $a;',
                'output' => '<?php
                    $a = null;
                    if (rand(0, 1)) {
                      // do nothing
                    } else {
                        $a = 5;
                    }

                    echo $a;',
                'php_version' => '5.6',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedVariableDefinedByAPreviousIteration' => [
                'input' => '<?php
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x) {
                                echo $a;
                            }
                            $a = "s";
                        }
                    }',
                'output' => '<?php
                    function f(array $xs): void {
                        $a = null;
                        foreach ($xs as $x) {
                            if ($x) {
                                echo $a;
                            }
                            $a = "s";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'possiblyUndefinedGlobalVariableDefinedByAPreviousIteration' => [
                'input' => '<?php
                    foreach ([1, 0] as $x) {
                        if ($x) {
                            echo $a;
                        }
                        $a = "s";
                    }',
                'output' => '<?php
                    $a = null;
                    foreach ([1, 0] as $x) {
                        if ($x) {
                            echo $a;
                        }
                        $a = "s";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'dontInitializeAVariableTheConditionAssignsBeforeReadingIt' => [
                'input' => '<?php
                    /** @param array<string, non-empty-array<string, int>> $map */
                    function f(string $name, array $map): string {
                        if ($name === "a") {
                            $key = "b";
                            echo $key;
                        }

                        if ($name !== "" && isset($map[$key = trim($name)]) && array_key_first($map[$key]) !== "a") {
                            return $key;
                        }

                        return "";
                    }',
                'output' => '<?php
                    /** @param array<string, non-empty-array<string, int>> $map */
                    function f(string $name, array $map): string {
                        if ($name === "a") {
                            $key = "b";
                            echo $key;
                        }

                        if ($name !== "" && isset($map[$key = trim($name)]) && array_key_first($map[$key]) !== "a") {
                            return $key;
                        }

                        return "";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'dontInitializeAVariableTheConditionOfALoopAssignsBeforeReadingIt' => [
                'input' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x !== 0 && isset($xs[$next = $x + 1]) && $xs[$next] > 3) {
                                continue;
                            }
                            echo $x;
                        }
                    }',
                'output' => '<?php
                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x !== 0 && isset($xs[$next = $x + 1]) && $xs[$next] > 3) {
                                continue;
                            }
                            echo $x;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'dropThePluginFixOnlyTheFirstLoopPassMakes' => [
                'input' => '<?php
                    class A { public function m(): void {} public function modern(): void {} }
                    final class B extends A {}

                    /** @param list<B> $bs */
                    function f(array $bs): void {
                        $x = new A();
                        $y = new A();
                        foreach ($bs as $b) {
                            $x->m();
                            $y->m();
                            $x = $b;
                        }
                    }',
                'output' => '<?php
                    class A { public function m(): void {} public function modern(): void {} }
                    final class B extends A {}

                    /** @param list<B> $bs */
                    function f(array $bs): void {
                        $x = new A();
                        $y = new A();
                        foreach ($bs as $b) {
                            $x->m();
                            $y->modern();
                            $x = $b;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->eventDispatcher->registerClass(ExactReceiverFixer::class);
                },
            ],
            'initializeAVariableEveryLoopPassFindsPossiblyUndefined' => [
                'input' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x === "a") {
                                $a = 5;
                            }
                            echo $a;
                        }
                    }',
                'output' => '<?php
                    /** @param list<string> $xs */
                    function f(array $xs): void {
                        $a = null;
                        foreach ($xs as $x) {
                            if ($x === "a") {
                                $a = 5;
                            }
                            echo $a;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'suppressedPossiblyUndefinedVariable' => [
                'input' => '<?php
                    /** @psalm-suppress PossiblyUndefinedVariable */
                    function f(): void {
                        if (rand(0, 1)) {
                            $a = 5;
                        }
                        echo $a;
                    }',
                'output' => '<?php
                    /** @psalm-suppress PossiblyUndefinedVariable */
                    function f(): void {
                        if (rand(0, 1)) {
                            $a = 5;
                        }
                        echo $a;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'suppressedPossiblyUndefinedGlobalVariable' => [
                'input' => '<?php
                    if (rand(0, 1)) {
                        $a = 5;
                    }
                    /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                    echo $a;',
                'output' => '<?php
                    if (rand(0, 1)) {
                        $a = 5;
                    }
                    /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                    echo $a;',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'suppressedPossiblyUndefinedVariableDefinedByAPreviousIteration' => [
                'input' => '<?php
                    /** @psalm-suppress PossiblyUndefinedVariable */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x) {
                                echo $a;
                            }
                            $a = "s";
                        }
                    }',
                'output' => '<?php
                    /** @psalm-suppress PossiblyUndefinedVariable */
                    function f(array $xs): void {
                        foreach ($xs as $x) {
                            if ($x) {
                                echo $a;
                            }
                            $a = "s";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'suppressedPossiblyUndefinedGlobalVariableDefinedByAPreviousIteration' => [
                'input' => '<?php
                    foreach ([1, 0] as $x) {
                        if ($x) {
                            /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                            echo $a;
                        }
                        $a = "s";
                    }',
                'output' => '<?php
                    foreach ([1, 0] as $x) {
                        if ($x) {
                            /** @psalm-suppress PossiblyUndefinedGlobalVariable */
                            echo $a;
                        }
                        $a = "s";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'unsetPossiblyUndefinedVariable' => [
                'input' => '<?php
                    if (rand(0, 1)) {
                      $a = "bar";
                    }
                    unset($a);',
                'output' => '<?php
                    if (rand(0, 1)) {
                      $a = "bar";
                    }
                    unset($a);',
                'php_version' => '5.6',
                'issues_to_fix' => ['PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'useUnqualifierPlugin' => [
                'input' => '<?php
                    namespace A\B\C {
                        class D {}
                    }
                    namespace Foo\Bar {
                        use A\B\C\D;

                        new \A\B\C\D();
                    }',
                'output' => '<?php
                    namespace A\B\C {
                        class D {}
                    }
                    namespace Foo\Bar {
                        use A\B\C\D;

                        new D();
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => [],
                'safe_types' => true,
            ],
            'useUnqualifierPluginInDocblockKeepsSpaces' => [
                'input' => '<?php
                    namespace A\B\C {
                        class D {}
                    }
                    namespace Foo\Bar {
                        use A\B\C\D;

                        /** @param array<int, \A\B\C\D> $ds */
                        function f(array $ds): void {}
                    }',
                'output' => '<?php
                    namespace A\B\C {
                        class D {}
                    }
                    namespace Foo\Bar {
                        use A\B\C\D;

                        /** @param array<int, D> $ds */
                        function f(array $ds): void {}
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => [],
                'safe_types' => true,
            ],
        ];
    }
}

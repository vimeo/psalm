<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;

final class UnusedVariableManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'removeUnusedVariableSimple' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = 5;
                            $b = "hello";
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $b = "hello";
                            echo $b;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemoveVariableReadByTheIncludingFile' => [
                'input' => '<?php // common.php
                    $title = "Home";
                    $unused = 1;',
                'output' => '<?php // common.php
                    $title = "Home";
                    ',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [
                    'page.php' => '<?php
                        require __DIR__ . "/somefile.php";
                        echo $title;',
                ],
            ],
            'dontRemoveAnAssignmentWhoseValueIsStoredInAnUnusedArray' => [
                'input' => '<?php
                    $array = [
                        "foo" => "hello",
                    ];

                    $bar = $array["foo"];
                    unset($array["foo"]);
                    $array["bar"] = $bar;',
                'output' => '<?php
                    $array = [
                        "foo" => "hello",
                    ];

                    $bar = $array["foo"];
                    unset($array["foo"]);
                    $array["bar"] = $bar;',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariablesStoredIntoAnArrayLiteral' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $x = 1;
                            $y = [$x];
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemoveAssignmentReadAfterPossiblyUndefinedFix' => [
                'input' => '<?php
                    function foo(int $i): void {
                        if ($i === 1) {
                            $b = 3;
                        }
                        echo "Hello world\n";

                        if ($i > 0) {
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    function foo(int $i): void {
                        $b = null;
                        if ($i === 1) {
                            $b = 3;
                        }
                        echo "Hello world\n";

                        if ($i > 0) {
                            echo $b;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable', 'PossiblyUndefinedVariable'],
                'safe_types' => true,
            ],
            'dontRemoveGlobalAssignmentReadAfterPossiblyUndefinedFix' => [
                'input' => '<?php
                    if (rand(0, 1)) {
                        $b = 3;
                    }
                    echo "Hello world\n";

                    if (rand(0, 1)) {
                        echo $b;
                    }',
                'output' => '<?php
                    $b = null;
                    if (rand(0, 1)) {
                        $b = 3;
                    }
                    echo "Hello world\n";

                    if (rand(0, 1)) {
                        echo $b;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable', 'PossiblyUndefinedGlobalVariable'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUndefined' => [
                'input' => '<?php
                    function foo(bool $b): void {
                        if ($b) {
                            $v = "hi";
                        }

                        echo $v;
                    }',
                'output' => '<?php
                    function foo(bool $b): void {
                        if ($b) {
                            $v = "hi";
                        }

                        echo $v;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableFromTry' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            try {
                                $c = false;
                                $d = null;
                            } catch (Exception $e) {}
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            try {
                            } catch (Exception $e) {}
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableFromSwitchFinallyAndBlock' => [
                'input' => '<?php
                    function foo(int $i) : void {
                        switch ($i) {
                            case 1:
                                $a = 5;
                                break;
                            default:
                                $b = rand(0, 1);
                        }
                        try {
                            echo "x";
                        } finally {
                            $c = 5;
                        }
                        {
                            $d = 5;
                        }
                    }',
                'output' => '<?php
                    function foo(int $i) : void {
                        switch ($i) {
                            case 1:
                                break;
                            default:
                                rand(0, 1);
                        }
                        try {
                            echo "x";
                        } finally {
                        }
                        {
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableAndFunctionCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = substr("wonderful", 2);
                            $b = "hello";
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $b = "hello";
                            echo $b;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVariableTwoVar' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = "a";
                            $b = "b";
                            $c = "c";
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $b = "b";
                            echo $b;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVariableTwoVarFunctionCalls' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = substr("hello world", 4);
                            $b = "b";
                            $c = file_get_contents("foo.php");
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $b = "b";
                            file_get_contents("foo.php");
                            echo $b;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVariableClassMethod' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a =bar();
                            $b = "b";
                            echo $b;
                        }

                        public function bar() : void {
                            ;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            bar();
                            $b = "b";
                            echo $b;
                        }

                        public function bar() : void {
                            ;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'keepTheCallOfAMethodThatMayHaveAnEffect' => [
                'input' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    final class Without {}
                    final class Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): int { echo $name; return 3; }
                    }

                    function readsFirst(Reads|Writes $o): void { $x = $o->go(); }
                    function writesFirst(Writes|Reads $o): void { $x = $o->go(); }
                    function writes(Writes $o): void { $x = $o->go(); }
                    function magic(Reads|Magic $o): void { $x = $o->go(); }
                    function without(Reads|Without $o): void { $x = $o->go(); }
                    function names(Reads $o, bool $b): void { $name = $b ? "go" : "stop"; $x = $o->$name(); }
                    /** @param class-string<Quiet>|class-string<Loud> $c */
                    function classes(string $c): void { $x = new $c(); }
                    function iterates(iterable $i): void { $x = $i->next(); }
                    class Overridable {
                        private int $i = 1;
                        public function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i; }
                    }
                    function overridable(Overridable $o): void { $x = $o->get(); }
                    class Hookable {
                        public function __construct(protected int $i) {}
                        private function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i; $x = $this->get(); }
                    }',
                'output' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    final class Without {}
                    final class Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): int { echo $name; return 3; }
                    }

                    function readsFirst(Reads|Writes $o): void { $o->go(); }
                    function writesFirst(Writes|Reads $o): void { $o->go(); }
                    function writes(Writes $o): void { $o->go(); }
                    function magic(Reads|Magic $o): void { $o->go(); }
                    function without(Reads|Without $o): void { $o->go(); }
                    function names(Reads $o, bool $b): void { $name = $b ? "go" : "stop"; $o->$name(); }
                    /** @param class-string<Quiet>|class-string<Loud> $c */
                    function classes(string $c): void { new $c(); }
                    function iterates(iterable $i): void { $i->next(); }
                    class Overridable {
                        private int $i = 1;
                        public function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i; }
                    }
                    function overridable(Overridable $o): void { $o->get(); }
                    class Hookable {
                        public function __construct(protected int $i) {}
                        private function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i; $this->get(); }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheCallThatHasAnEffectInOneOfTheAnalysesOfItsBlock' => [
                'input' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    function method(): void {
                        $o = new Reads();
                        foreach ([1, 2] as $_) { $x = $o->go(); $o = new Writes(); }
                    }
                    function constructor(): void {
                        $c = Quiet::class;
                        foreach ([1, 2] as $_) { $x = new $c(); $c = Loud::class; }
                    }
                    function named(string $s): void {
                        $f = "strlen";
                        foreach ([1, 2] as $_) { $x = $f($s); $f = "printf"; }
                    }
                    function closure(string $s): void {
                        $f = "strlen";
                        foreach ([1, 2] as $_) {
                            $x = $f($s);
                            $f = static function (string $s): int { echo $s; return 1; };
                        }
                    }
                    function callback(): void {
                        $f = static fn(string $s): int => strlen($s);
                        foreach ([1, 2] as $_) {
                            $x = array_map($f, ["a"]);
                            $f = static function (string $s): int { echo $s; return 1; };
                        }
                    }
                    function finallyBlock(bool $b): void {
                        $o = new Writes();
                        try { if ($b) { return; } $o = new Reads(); } finally { $x = $o->go(); }
                        echo 1;
                    }',
                'output' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    function method(): void {
                        $o = new Reads();
                        foreach ([1, 2] as $_) { $o->go(); $o = new Writes(); }
                    }
                    function constructor(): void {
                        $c = Quiet::class;
                        foreach ([1, 2] as $_) { new $c(); $c = Loud::class; }
                    }
                    function named(string $s): void {
                        $f = "strlen";
                        foreach ([1, 2] as $_) { $f($s); $f = "printf"; }
                    }
                    function closure(string $s): void {
                        $f = "strlen";
                        foreach ([1, 2] as $_) {
                            $f($s);
                            $f = static function (string $s): int { echo $s; return 1; };
                        }
                    }
                    function callback(): void {
                        $f = static fn(string $s): int => strlen($s);
                        foreach ([1, 2] as $_) {
                            array_map($f, ["a"]);
                            $f = static function (string $s): int { echo $s; return 1; };
                        }
                    }
                    function finallyBlock(bool $b): void {
                        $o = new Writes();
                        try { if ($b) { return; } $o = new Reads(); } finally { $o->go(); }
                        echo 1;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheCallThatHasAnEffectInAClassUsingATrait' => [
                'input' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    trait Runs {
                        private function run(): void { $x = $this->o->go(); }
                    }
                    final class WithWrites {
                        use Runs;
                        public function __construct(private Writes $o) { $this->run(); }
                    }
                    final class WithReads {
                        use Runs;
                        public function __construct(private Reads $o) { $this->run(); }
                    }
                    trait RunsLater {
                        private function run(): void { $x = $this->o->go(); }
                    }
                    final class ReadsFirst {
                        use RunsLater;
                        public function __construct(private Reads $o) { $this->run(); }
                    }
                    final class WritesLater {
                        use RunsLater;
                        public function __construct(private Writes $o) { $this->run(); }
                    }',
                'output' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    trait Runs {
                        private function run(): void { $this->o->go(); }
                    }
                    final class WithWrites {
                        use Runs;
                        public function __construct(private Writes $o) { $this->run(); }
                    }
                    final class WithReads {
                        use Runs;
                        public function __construct(private Reads $o) { $this->run(); }
                    }
                    trait RunsLater {
                        private function run(): void { $this->o->go(); }
                    }
                    final class ReadsFirst {
                        use RunsLater;
                        public function __construct(private Reads $o) { $this->run(); }
                    }
                    final class WritesLater {
                        use RunsLater;
                        public function __construct(private Writes $o) { $this->run(); }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheCallThatWritesAnArgumentPassedByReference' => [
                'input' => '<?php
                    final class Getter {
                        /** @psalm-mutation-free */
                        public function get(int &$out): int { $out = 5; return 1; }
                    }
                    /** @psalm-immutable */
                    final class Filler { public function __construct(int &$out) { $out = 4; } }

                    function method(Getter $o): void { $x = $o->get($i); echo $i; }
                    function constructor(): void { $x = new Filler($i); echo $i; }
                    function named(string $s): void { $x = preg_match("/a/", $s, $m); echo count($m); }
                    final class LaterGetter {
                        /** @psalm-mutation-free */
                        public function get(int $in, int &$out): int { $out = $in; return 1; }
                    }
                    /** @psalm-immutable */
                    final class LaterFiller { public function __construct(int $in, int &$out) { $out = $in; } }
                    /** @psalm-pure */
                    function fill(int $in, int &$out): int { $out = $in; return 1; }

                    function unpackedInMethod(LaterGetter $o): void { $args = [1, 2]; $x = $o->get(...$args); echo $args[1]; }
                    function unpackedInConstructor(): void { $args = [1, 2]; $x = new LaterFiller(...$args); echo $args[1]; }
                    function unpacked(): void { $args = [1, 2]; $x = fill(...$args); echo $args[1]; }',
                'output' => '<?php
                    final class Getter {
                        /** @psalm-mutation-free */
                        public function get(int &$out): int { $out = 5; return 1; }
                    }
                    /** @psalm-immutable */
                    final class Filler { public function __construct(int &$out) { $out = 4; } }

                    function method(Getter $o): void { $o->get($i); echo $i; }
                    function constructor(): void { new Filler($i); echo $i; }
                    function named(string $s): void { preg_match("/a/", $s, $m); echo count($m); }
                    final class LaterGetter {
                        /** @psalm-mutation-free */
                        public function get(int $in, int &$out): int { $out = $in; return 1; }
                    }
                    /** @psalm-immutable */
                    final class LaterFiller { public function __construct(int $in, int &$out) { $out = $in; } }
                    /** @psalm-pure */
                    function fill(int $in, int &$out): int { $out = $in; return 1; }

                    function unpackedInMethod(LaterGetter $o): void { $args = [1, 2]; $o->get(...$args); echo $args[1]; }
                    function unpackedInConstructor(): void { $args = [1, 2]; new LaterFiller(...$args); echo $args[1]; }
                    function unpacked(): void { $args = [1, 2]; fill(...$args); echo $args[1]; }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheCallThatMayStopTheExecution' => [
                'input' => '<?php
                    final class Fails {
                        /** @psalm-mutation-free */
                        public function fail(): never { throw new LogicException(); }
                    }
                    /** @psalm-pure */
                    function fail(): never { throw new LogicException(); }

                    function method(Fails $o): void { $x = $o->fail(); }
                    function named(): void { $x = fail(); }
                    final class FailsToRead {
                        /**
                         * @psalm-mutation-free
                         * @return string
                         */
                        public function read(): never { throw new LogicException(); }
                    }
                    /**
                     * @psalm-pure
                     * @return string
                     */
                    function failToRead(): never { throw new LogicException(); }
                    function neverInSignature(FailsToRead $o): void { $x = $o->read(); }
                    function neverInFunctionSignature(): void { $x = failToRead(); }
                    interface Checks {
                        /**
                         * @psalm-mutation-free
                         * @psalm-assert string $value
                         */
                        public function check(mixed $value): bool;
                    }
                    abstract class Guard implements Checks {
                        /** @psalm-mutation-free */
                        abstract public function check(mixed $value): bool;
                    }
                    function asserts(Guard $guard, mixed $value): void { $x = $guard->check($value) ? 1 : 2; echo $value; }
                    function assertsAlone(Guard $guard, mixed $value): void { $x = $guard->check($value); echo $value; }

                    class Validator {
                        /**
                         * @psalm-mutation-free
                         * @throws InvalidArgumentException
                         */
                        public function validate(string $value): string { return $value === "" ? throw new InvalidArgumentException() : $value; }
                    }
                    final class ChildValidator extends Validator {
                        /** @psalm-mutation-free */
                        public function validate(string $value): string { return parent::validate($value); }
                    }
                    function throwsInMethod(Validator $o): void { $x = $o->validate("a"); }
                    function throwsInParentMethod(ChildValidator $o): void { $x = $o->validate("a"); }

                    /** @psalm-immutable */
                    class ThrowingEmail {
                        /** @throws InvalidArgumentException */
                        public function __construct(string $value) { if ($value === "") { throw new InvalidArgumentException(); } }
                    }
                    /** @psalm-immutable */
                    final class InheritingEmail extends ThrowingEmail {}
                    function throwsInConstructor(): void { $x = new ThrowingEmail("a"); }
                    function throwsInInheritedConstructor(): void { $x = new InheritingEmail("a"); }

                    /** @psalm-immutable */
                    class AssertingEmail {
                        /** @psalm-assert non-empty-string $value */
                        public function __construct(string $value) { if ($value === "") { throw new InvalidArgumentException(); } }
                    }
                    /** @psalm-immutable */
                    final class InheritingAssertingEmail extends AssertingEmail {}
                    function assertsInConstructor(string $value): void { $x = new AssertingEmail($value); echo $value; }
                    function assertsInInheritedConstructor(string $value): void { $x = new InheritingAssertingEmail($value); echo $value; }

                    /**
                     * @psalm-pure
                     * @throws InvalidArgumentException
                     */
                    function throws(string $value): string { return $value === "" ? throw new InvalidArgumentException() : $value; }
                    /**
                     * @psalm-pure
                     * @psalm-assert non-empty-string $value
                     */
                    function assertsText(string $value): bool { return $value === "" ? throw new InvalidArgumentException() : true; }
                    function throwsInFunction(): void { $x = throws("a"); }
                    function assertsInFunction(string $value): void { $x = assertsText($value); echo $value; }',
                'output' => '<?php
                    final class Fails {
                        /** @psalm-mutation-free */
                        public function fail(): never { throw new LogicException(); }
                    }
                    /** @psalm-pure */
                    function fail(): never { throw new LogicException(); }

                    function method(Fails $o): void { $o->fail(); }
                    function named(): void { fail(); }
                    final class FailsToRead {
                        /**
                         * @psalm-mutation-free
                         * @return string
                         */
                        public function read(): never { throw new LogicException(); }
                    }
                    /**
                     * @psalm-pure
                     * @return string
                     */
                    function failToRead(): never { throw new LogicException(); }
                    function neverInSignature(FailsToRead $o): void { $o->read(); }
                    function neverInFunctionSignature(): void { failToRead(); }
                    interface Checks {
                        /**
                         * @psalm-mutation-free
                         * @psalm-assert string $value
                         */
                        public function check(mixed $value): bool;
                    }
                    abstract class Guard implements Checks {
                        /** @psalm-mutation-free */
                        abstract public function check(mixed $value): bool;
                    }
                    function asserts(Guard $guard, mixed $value): void { $guard->check($value) ? 1 : 2; echo $value; }
                    function assertsAlone(Guard $guard, mixed $value): void { $guard->check($value); echo $value; }

                    class Validator {
                        /**
                         * @psalm-mutation-free
                         * @throws InvalidArgumentException
                         */
                        public function validate(string $value): string { return $value === "" ? throw new InvalidArgumentException() : $value; }
                    }
                    final class ChildValidator extends Validator {
                        /** @psalm-mutation-free */
                        public function validate(string $value): string { return parent::validate($value); }
                    }
                    function throwsInMethod(Validator $o): void { $o->validate("a"); }
                    function throwsInParentMethod(ChildValidator $o): void { $o->validate("a"); }

                    /** @psalm-immutable */
                    class ThrowingEmail {
                        /** @throws InvalidArgumentException */
                        public function __construct(string $value) { if ($value === "") { throw new InvalidArgumentException(); } }
                    }
                    /** @psalm-immutable */
                    final class InheritingEmail extends ThrowingEmail {}
                    function throwsInConstructor(): void { new ThrowingEmail("a"); }
                    function throwsInInheritedConstructor(): void { new InheritingEmail("a"); }

                    /** @psalm-immutable */
                    class AssertingEmail {
                        /** @psalm-assert non-empty-string $value */
                        public function __construct(string $value) { if ($value === "") { throw new InvalidArgumentException(); } }
                    }
                    /** @psalm-immutable */
                    final class InheritingAssertingEmail extends AssertingEmail {}
                    function assertsInConstructor(string $value): void { new AssertingEmail($value); echo $value; }
                    function assertsInInheritedConstructor(string $value): void { new InheritingAssertingEmail($value); echo $value; }

                    /**
                     * @psalm-pure
                     * @throws InvalidArgumentException
                     */
                    function throws(string $value): string { return $value === "" ? throw new InvalidArgumentException() : $value; }
                    /**
                     * @psalm-pure
                     * @psalm-assert non-empty-string $value
                     */
                    function assertsText(string $value): bool { return $value === "" ? throw new InvalidArgumentException() : true; }
                    function throwsInFunction(): void { throws("a"); }
                    function assertsInFunction(string $value): void { assertsText($value); echo $value; }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeTheCallThatDoesNothingForAnyTypeOfItsReceiver' => [
                'input' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    interface Go {
                        /** @psalm-mutation-free */
                        public function go(): int;
                    }
                    interface Other {}

                    function reads(Reads $o): void { $x = $o->go(); }
                    function union(Reads|Go $o): void { $x = $o->go(); }
                    function nullable(?Reads $o): void { $x = $o->go(); }
                    function invalid(Reads|int $o): void { $x = $o->go(); }
                    function first(Go&Other $o): void { $x = $o->go(); }
                    function last(Other&Go $o): void { $x = $o->go(); }
                    function condition(Reads $o): void { $x = $o->go() ? 1 : 2; }
                    final class Getter {
                        private int $i = 1;
                        private function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i; $x = $this->get(); }
                    }',
                'output' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    interface Go {
                        /** @psalm-mutation-free */
                        public function go(): int;
                    }
                    interface Other {}

                    function reads(Reads $o): void {  }
                    function union(Reads|Go $o): void {  }
                    function nullable(?Reads $o): void {  }
                    function invalid(Reads|int $o): void {  }
                    function first(Go&Other $o): void {  }
                    function last(Other&Go $o): void {  }
                    function condition(Reads $o): void {  }
                    final class Getter {
                        private int $i = 1;
                        private function get(): int { return $this->i; }
                        public function increment(): void { ++$this->i;  }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeTheCallThatDoesNothingInAnyPassOfALoop' => [
                'input' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    function same(): void {
                        $o = new Reads();
                        foreach ([1, 2] as $_) { $x = $o->go(); $o = new Reads(); }
                    }
                    function method(): void {
                        $o = null;
                        foreach ([1, 2] as $_) { if ($o !== null) { $x = $o->go(); } $o = new Reads(); }
                    }
                    function constructor(): void {
                        $c = null;
                        foreach ([1, 2] as $_) { if ($c !== null) { $x = new $c(); } $c = Quiet::class; }
                    }
                    function named(string $s): void {
                        $f = null;
                        foreach ([1, 2] as $_) { if ($f !== null) { $x = $f($s); } $f = "strlen"; }
                    }',
                'output' => '<?php
                    final class Reads {
                        /** @psalm-mutation-free */
                        public function go(): int { return 1; }
                    }
                    final class Writes {
                        public function go(): int { echo "effect"; return 2; }
                    }
                    /** @psalm-immutable */
                    final class Quiet { public function __construct() {} }
                    final class Loud { public function __construct() { echo "effect"; } }
                    function same(): void {
                        $o = new Reads();
                        foreach ([1, 2] as $_) {  $o = new Reads(); }
                    }
                    function method(): void {
                        $o = null;
                        foreach ([1, 2] as $_) { if ($o !== null) {  } $o = new Reads(); }
                    }
                    function constructor(): void {
                        $c = null;
                        foreach ([1, 2] as $_) { if ($c !== null) {  } $c = Quiet::class; }
                    }
                    function named(string $s): void {
                        $f = null;
                        foreach ([1, 2] as $_) { if ($f !== null) {  } $f = "strlen"; }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeTheCallOfAPureFunctionWhateverItsForm' => [
                'input' => '<?php
                    function plain(string $s): void { $x = strlen($s); }
                    function condition(string $s): void { $x = strlen($s) ? 1 : 2; }
                    function namedArgument(string $s): void { $x = strlen(string: $s); }
                    function callUserFunc(string $s): void { $x = call_user_func("strlen", $s); }
                    trait Initializes {
                        private int $i;
                        public function __construct() { $this->init(); echo $this->i; }
                        private function init(): void { $x = strlen("a"); $this->i = 1; }
                    }
                    /** @psalm-suppress UnusedVariable */
                    final class First { use Initializes; }
                    final class Second { use Initializes; }',
                'output' => '<?php
                    function plain(string $s): void {  }
                    function condition(string $s): void {  }
                    function namedArgument(string $s): void {  }
                    function callUserFunc(string $s): void {  }
                    trait Initializes {
                        private int $i;
                        public function __construct() { $this->init(); echo $this->i; }
                        private function init(): void {  $this->i = 1; }
                    }
                    /** @psalm-suppress UnusedVariable */
                    final class First { use Initializes; }
                    final class Second { use Initializes; }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableFunctionCallAndStrLiteral' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = "hello".bar();
                            $b = "world";
                            echo $b;
                        }

                        public function bar() : string {
                            return "bar";
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            "hello".bar();
                            $b = "world";
                            echo $b;
                        }

                        public function bar() : string {
                            return "bar";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVariableChainAssignment' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = $b = $c = $d = $e = "";
                            echo $a.$b.$d.$e;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $a = $b = $d = $e = "";
                            echo $a.$b.$d.$e;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeTwoUnusedVariableChainAssignment' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = $b = $c = $d = $e = "hello";
                            echo $a.$d.$e;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $a = $d = $e = "hello";
                            echo $a.$d.$e;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeAllUnusedVariableChainAssignment' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = $b = $c = $d = $e = "hello";
                            echo "hello";
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            echo "hello";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheReadVariableOfAnUnusedChainAssignment' => [
                'input' => '<?php
                    function foo() : void {
                        $a = $b = 5;
                        echo $b;
                    }',
                'output' => '<?php
                    function foo() : void {
                        $b = 5;
                        echo $b;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheByRefParamOfAnUnusedChainAssignment' => [
                'input' => '<?php
                    function foo(int &$i) : void {
                        $a = $i = 5;
                    }',
                'output' => '<?php
                    function foo(int &$i) : void {
                        $i = 5;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheVariableOfAnUnusedChainAssignmentStoredInAnUnusedArray' => [
                'input' => '<?php
                    function foo() : void {
                        $a = $b = 5;
                        $array["key"] = $b;
                    }',
                'output' => '<?php
                    function foo() : void {
                        $b = 5;
                        $array["key"] = $b;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeAnUnusedChainAssignmentWrittenAgainLater' => [
                'input' => '<?php
                    function foo() : void {
                        $a = $b = 5;
                        $b = 6;
                        echo $b;
                    }',
                'output' => '<?php
                    function foo() : void {
                        $b = 6;
                        echo $b;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableOfAChainAssignmentInsideIf' => [
                'input' => '<?php
                    function foo(bool $x) : void {
                        if ($x) {
                            $a = $b = rand(0, 1);
                            echo $a;
                        }
                    }',
                'output' => '<?php
                    function foo(bool $x) : void {
                        if ($x) {
                            $a = rand(0, 1);
                            echo $a;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedArrayAccess' => [
                'input' => '<?php
                    function foo($b) : void {
                        $a = $b[1];
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        $b[1];
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeEmptyArrayAssign' => [
                'input' => '<?php
                    function foo($b) : void {
                        $a = [];
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedArrayAssignInt' => [
                'input' => '<?php
                    function foo($b) : void {
                        $a = [5];
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedArrayAssignCallable' => [
                'input' => '<?php
                    function foo($b) : void {
                        $a = [foo()];
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        [foo()];
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarShellExec' => [
                'input' => '<?php
                    function foo() : void {
                        $a = shell_exec("ls");
                    }',
                'output' => '<?php
                    function foo() : void {
                        shell_exec("ls");
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarExit' => [
                'input' => '<?php
                    function foo() : void {
                        $a = exit(1);
                    }',
                'output' => '<?php
                    function foo() : void {
                        exit(1);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheClosingTagAfterAnUnusedAssignment' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5 ?>
                    <p>Hello</p>
                        <?php
                    }',
                'output' => '<?php
                    function foo() : void {
                        ?>
                    <p>Hello</p>
                        <?php
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheClosingTagRightAfterAnUnusedChainAssignment' => [
                'input' => '<?php
                    function foo() : void {
                        $a = $b ??= 1 + 2?>
                    <?php
                    }',
                'output' => '<?php
                    function foo() : void {
                        ?>
                    <?php
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepIncrementOfUnusedAssignment' => [
                'input' => '<?php
                    function foo(int $i) : int {
                        $a = $i++;
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i) : int {
                        $i++;
                        return $i;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeIncrementOfAnUnusedCounter' => [
                'input' => '<?php
                    function countTrue(array $xs): int
                    {
                        $n = 0;
                        foreach ($xs as $x) {
                            if ($x) {
                                $n++;
                            }
                        }

                        return count($xs);
                    }',
                'output' => '<?php
                    function countTrue(array $xs): int
                    {
                        foreach ($xs as $x) {
                            if ($x) {
                            }
                        }

                        return count($xs);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeIncrementsAndDecrementsOfUnusedVariables' => [
                'input' => '<?php
                    function run(array $xs): int
                    {
                        $n = 0;
                        ++$n;
                        $m = 5;
                        --$m;
                        $k = 5;
                        $k--;
                        $i = 0;
                        if ($xs) $i++;

                        return count($xs);
                    }',
                'output' => '<?php
                    function run(array $xs): int
                    {
                        if ($xs) {}

                        return count($xs);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepNestedAssignmentOfUnusedAssignment' => [
                'input' => '<?php
                    function foo() : int {
                        $a = [$j = 5];
                        return $j;
                    }',
                'output' => '<?php
                    function foo() : int {
                        [$j = 5];
                        return $j;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepCompoundAssignmentOfUnusedAssignment' => [
                'input' => '<?php
                    function foo(string $s) : string {
                        $a = "x" . ($s .= "y");
                        return $s;
                    }',
                'output' => '<?php
                    function foo(string $s) : string {
                        "x" . ($s .= "y");
                        return $s;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheOperatorOfAnUnusedCompoundAssignmentWhoseValueIsRead' => [
                'input' => '<?php
                    function foo(int $a, int $b, int $c, string $s) : string {
                        $w = $a += 5;
                        $x = $b *= $w + 1;
                        $y=$c-=-5;
                        $z = $s .= "x";
                        return $x . $y . $z;
                    }',
                'output' => '<?php
                    function foo(int $a, int $b, int $c, string $s) : string {
                        $w = $a + 5;
                        $x = $b * ($w + 1);
                        $y=$c- -5;
                        $z = $s . "x";
                        return $x . $y . $z;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheOperatorsOfNestedCompoundAssignmentsWhoseValueIsRead' => [
                'input' => '<?php
                    function foo(int $a, int $b) : int {
                        $x = $a -= $b -= 1;
                        return $x;
                    }',
                'output' => '<?php
                    function foo(int $a, int $b) : int {
                        $x = $a -= $b - 1;
                        return $x;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheOperatorOfAnUnusedCompoundAssignmentStoredInAProperty' => [
                'input' => '<?php
                    function foo(stdClass $o, int $a, int $b, int $c, bool $d) : void {
                        $o->a = $a += 5;
                        $o->b = $b -= ($d ? 1 : 2);
                        $o->c = $c **= $o instanceof Countable;
                    }',
                'output' => '<?php
                    function foo(stdClass $o, int $a, int $b, int $c, bool $d) : void {
                        $o->a = $a + 5;
                        $o->b = $b - ($d ? 1 : 2);
                        $o->c = $c ** ($o instanceof Countable);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepIncrementOfUnusedChainAssignment' => [
                'input' => '<?php
                    function foo(int $i) : int {
                        $a = $b = $i++;
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i) : int {
                        $i++;
                        return $i;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepPrintOfUnusedAssignment' => [
                'input' => '<?php
                    function foo() : void {
                        $a = print "x";
                    }',
                'output' => '<?php
                    function foo() : void {
                        print "x";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeCloneWithTheAssignmentOfItsSource' => [
                'input' => '<?php
                    function foo() : void {
                        $o = new stdClass();
                        $a = clone $o;
                    }',
                'output' => '<?php
                    function foo() : void {
                        new stdClass();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeIncrementOfAVariableNotReadAfterwards' => [
                'input' => '<?php
                    function foo() : void {
                        $i = 0;
                        $a = $i++;
                        $s = "a";
                        $b = "x" . ($s .= "y");
                    }',
                'output' => '<?php
                    function foo() : void {
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepIncrementOfAStaticVariable' => [
                'input' => '<?php
                    function foo() : void {
                        static $n = 0;
                        $a = $n++;
                    }',
                'output' => '<?php
                    function foo() : void {
                        static $n = 0;
                        $n++;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepPropertyWriteOfUnusedAssignment' => [
                'input' => '<?php
                    function foo(stdClass $o) : void {
                        $a = ($o->p = 1);
                    }',
                'output' => '<?php
                    function foo(stdClass $o) : void {
                        ($o->p = 1);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheGuardOfAnUnusedCoalesceAssignment' => [
                'input' => '<?php
                    function foo(?int $x, int $i) : int {
                        $x ??= $i++;
                        $y = null;
                        $y ??= rand(0, 1);
                        return $i;
                    }',
                'output' => '<?php
                    function foo(?int $x, int $i) : int {
                        $x ?? $i++;
                        $y = null;
                        $y ?? rand(0, 1);
                        return $i;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheGuardOfAnUnusedCoalesceAssignmentOfATernary' => [
                'input' => '<?php
                    function foo(?int $x) : void {
                        $x ??= rand(0, 1) ? 1 : 2;
                    }',
                'output' => '<?php
                    function foo(?int $x) : void {
                        $x ?? (rand(0, 1) ? 1 : 2);
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheGuardOfAnUnusedCoalesceAssignmentOfAChainEndingWithATernary' => [
                'input' => '<?php
                    function foo(?int $x, ?int $y, bool $c) : void {
                        $x ??= $a = $c ? rand(0, 1) : 2;
                        $y ??= $b ??= $c ? rand(0, 1) : 2;
                    }',
                'output' => '<?php
                    function foo(?int $x, ?int $y, bool $c) : void {
                        $x ?? ($c ? rand(0, 1) : 2);
                        $y ?? $b ?? ($c ? rand(0, 1) : 2);
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableWithACommentBeforeTheOperator' => [
                'input' => '<?php
                    function foo(?int $x) : void {
                        $a /* = */ = rand(0, 1);
                        $b // =
                            = rand(0, 1);
                        $c = /* kept */ rand(0, 1);
                        $x /* kept */ ??= rand(0, 1);
                    }',
                'output' => '<?php
                    function foo(?int $x) : void {
                        rand(0, 1);
                        rand(0, 1);
                        /* kept */ rand(0, 1);
                        $x /* kept */ ?? rand(0, 1);
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepThrowOfUnusedAssignment' => [
                'input' => '<?php
                    function foo(?int $x, Exception $e) : void {
                        $a = $x ?? throw $e;
                    }',
                'output' => '<?php
                    function foo(?int $x, Exception $e) : void {
                        $x ?? throw $e;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepNullsafeMethodCallOfUnusedAssignment' => [
                'input' => '<?php
                    final class O {
                        public function run(): int {
                            echo "run";
                            return 1;
                        }
                    }

                    function foo(?O $o) : void {
                        $a = $o?->run();
                    }',
                'output' => '<?php
                    final class O {
                        public function run(): int {
                            echo "run";
                            return 1;
                        }
                    }

                    function foo(?O $o) : void {
                        $o?->run();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarTwoPass' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $a += 1;
                    }',
                'output' => '<?php
                    function foo() : void {
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'SKIPPED-removeUnusedVarAssignByRefToSubsequentlyUsedVariable' => [ // #13916
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $b = &$a;
                        echo $a;
                    }',
                'output' => '<?php
                    function foo() : void {
                        $a = 5;
                        echo $a;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarAssignByRef' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $b = &$a;
                    }',
                'output' => '<?php
                    function foo() : void {
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarAssignByRefPartial' => [
                'input' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $b = &$a[1];
                        print_r($a);
                    }',
                'output' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $a[1];
                        print_r($a);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarAssignByRefPartialWithSpaceAfter' => [
                'input' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $b = & $a[1];
                        print_r($a);
                    }',
                'output' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $a[1];
                        print_r($a);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVarAssignByRefPartialWithACommentBefore' => [
                'input' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $b = /* comment */ &$a[1];
                        print_r($a);
                    }',
                'output' => '<?php
                    function foo() : void {
                        $a = [1, 2, 3];
                        $a[1];
                        print_r($a);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedVarNewObject' => [
                'input' => '<?php
                    class B {}

                    function foo() : void {
                        $a = 5;
                        $b = new B();
                        echo $a;
                    }',
                'output' => '<?php
                    class B {}

                    function foo() : void {
                        $a = 5;
                        new B();
                        echo $a;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeUnusedChainMixedAssign' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $b = 6;
                        $c = $b += $a -= intval("4");
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo() : void {
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedUnchainedAssign' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $b = 6;
                        $a -= intval("4");
                        $b += $a;
                        $c = $b;
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo() : void {
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableBinaryOp' => [
                'input' => '<?php
                    function foo() : void {
                        $a = 5;
                        $b = 6;
                        $c = $a + $b;
                        echo "foo";
                    }',
                'output' => '<?php
                    function foo() : void {
                        echo "foo";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'dontremoveUnusedVariableFor' => [
                'input' => '<?php
                    function foo($b) : void {
                        for($i = 5; $j<5; $j++){
                            echo "abc";
                        }
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        for($i = 5; $j<5; $j++){
                            echo "abc";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'dontremoveUnusedVariableWhile' => [
                'input' => '<?php
                    function foo($b) : void {
                        while($i=5){
                            echo "abc";
                        }
                    }',
                'output' => '<?php
                    function foo($b) : void {
                        while($i=5){
                            echo "abc";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'dontRemoveUnusedVariableInsideIf' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {
                            $a = "hello";
                            if($b = 5) {
                                echo $a;
                            }
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {
                            $a = "hello";
                            if($b = 5) {
                                echo $a;
                            }
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepABodyWithoutBraces' => [
                'input' => '<?php
                    function foo(bool $x, array $list) : void {
                        if ($x) $a = 5;
                        echo "a";
                        if ($x) /* comment */ $b = 5; else $c = 5;
                        echo "b";
                        foreach ($list as $_)
                            $d = 5;
                        echo "c";
                        do $e = 5; while (rand(0, 1));
                    }',
                'output' => '<?php
                    function foo(bool $x, array $list) : void {
                        if ($x) {}
                        echo "a";
                        if ($x) /* comment */ {} else {}
                        echo "b";
                        foreach ($list as $_)
                            {}
                        echo "c";
                        do {} while (rand(0, 1));
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedVariableFromABodyWithBraces' => [
                'input' => '<?php
                    function foo(bool $x) : void {
                        if ($x) { // (comment)
                            $a = 5;
                        }
                        if ($x):
                            $b = 5;
                        endif;
                    }',
                'output' => '<?php
                    function foo(bool $x) : void {
                        if ($x) { // (comment)
                        }
                        if ($x):
                        endif;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'donRemoveSuppressedUnusedVariable' => [
                'input' => '<?php
                    /** @psalm-suppress UnusedVariable */
                    function foo() : void {
                        $a = 5;
                        $b = "hello";
                        echo $b;
                    }',
                'output' => '<?php
                    /** @psalm-suppress UnusedVariable */
                    function foo() : void {
                        $a = 5;
                        $b = "hello";
                        echo $b;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],

            'removeLongUnusedAssignment' => [
                'input' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     */
                    class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        /** @psalm-mutation-free */
                        public function getFoo() : void {
                            return "abular" . $this->foo;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function makeA(string $s) : A {
                        return new A($s);
                    }

                    function foo() : void {
                        $a = makeA("hello")->getFoo();
                    }',
                'output' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     */
                    class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        /** @psalm-mutation-free */
                        public function getFoo() : void {
                            return "abular" . $this->foo;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function makeA(string $s) : A {
                        return new A($s);
                    }

                    function foo() : void {
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemoveUsedToStringCall' => [
                'input' => '<?php
                    class S {
                        /**
                         * @throws Exception
                         */
                        public function __toString() {
                            if(rand(0,1)){
                                throw new exception();
                            }
                            return "";
                        }
                    }

                    function foo(S $a) {
                        try {
                            $b = (string) $a;
                        } catch(Exception $e){
                            // this class is not stringable
                        }
                    }',
                'output' => '<?php
                    class S {
                        /**
                         * @throws Exception
                         */
                        public function __toString() {
                            if(rand(0,1)){
                                throw new exception();
                            }
                            return "";
                        }
                    }

                    function foo(S $a) {
                        try {
                            (string) $a;
                        } catch(Exception $e){
                            // this class is not stringable
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheExpressionsThatRunAMagicMethodThatMayChangeSomething' => [
                'input' => '<?php
                    final class Connection
                    {
                        public function __clone() { echo "cloned "; }
                        public function __get(string $name): string { echo "read $name "; return $name; }
                        public function __isset(string $name): bool { echo "isset "; return true; }
                        public function __toString(): string { echo "string "; return "a"; }
                    }

                    function copyIt(Connection $c): void { $copy = clone $c; }
                    function readIt(Connection $c): void { $value = $c->name; }
                    function issetIt(Connection $c): void { $value = isset($c->name); }
                    function defaultIt(Connection $c): void { $value = $c->name ?? "x"; }
                    function interpolateIt(Connection $c): void { $value = "a $c"; }
                    function concatIt(Connection $c): void { $value = "a" . $c; }',
                'output' => '<?php
                    final class Connection
                    {
                        public function __clone() { echo "cloned "; }
                        public function __get(string $name): string { echo "read $name "; return $name; }
                        public function __isset(string $name): bool { echo "isset "; return true; }
                        public function __toString(): string { echo "string "; return "a"; }
                    }

                    function copyIt(Connection $c): void { clone $c; }
                    function readIt(Connection $c): void { $c->name; }
                    function issetIt(Connection $c): void { isset($c->name); }
                    function defaultIt(Connection $c): void { $c->name ?? "x"; }
                    function interpolateIt(Connection $c): void { "a $c"; }
                    function concatIt(Connection $c): void { "a" . $c; }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepTheUnpackingOfAGenerator' => [
                'input' => '<?php
                    /** @param Generator<int, int, mixed, void> $g */
                    function unpackIt(Generator $g): void { $values = [...$g]; }

                    /** @param Generator<int, int, mixed, void> $g */
                    function unpackArgumentsOf(Generator $g): void { $max = max(0, ...$g); }',
                'output' => '<?php
                    /** @param Generator<int, int, mixed, void> $g */
                    function unpackIt(Generator $g): void { [...$g]; }

                    /** @param Generator<int, int, mixed, void> $g */
                    function unpackArgumentsOf(Generator $g): void { max(0, ...$g); }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeTheExpressionsThatRunNoMagicMethodThatMayChangeSomething' => [
                'input' => '<?php
                    final class Plain
                    {
                        public string $name = "";

                        /** @psalm-pure */
                        public function __toString(): string { return "a"; }
                    }

                    function copyIt(Plain $p): void { $copy = clone $p; }
                    function readIt(Plain $p): void { $value = $p->name; }
                    function issetIt(Plain $p): void { $value = isset($p->name); }
                    function interpolateIt(Plain $p): void { $value = "a $p"; }

                    /** @param list<int> $l */
                    function unpackIt(array $l): void { $values = [...$l]; }',
                'output' => '<?php
                    final class Plain
                    {
                        public string $name = "";

                        /** @psalm-pure */
                        public function __toString(): string { return "a"; }
                    }

                    function copyIt(Plain $p): void {  }
                    function readIt(Plain $p): void {  }
                    function issetIt(Plain $p): void {  }
                    function interpolateIt(Plain $p): void {  }

                    /** @param list<int> $l */
                    function unpackIt(array $l): void {  }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedClosureUse' => [
                'input' => '<?php
                    $b = 5;
                    echo $b;
                    $a = function() use ($b) : void {
                        echo 4;
                    };
                    $a();',
                'output' => '<?php
                    $b = 5;
                    echo $b;
                    $a = function() use ($b) : void {
                        echo 4;
                    };
                    $a();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemovePipeCall' => [
                'input' => '<?php
                    function foo(string $x, Closure $f): void {
                        $a = $x |> $f;
                    }',
                'output' => '<?php
                    function foo(string $x, Closure $f): void {
                        $x |> $f;
                    }',
                'php_version' => '8.5',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'dontRemovePipeWithImpureOperand' => [
                'input' => '<?php
                    function sideEffect(): string { echo "side effect"; return "b"; }

                    final class K {
                        public string $x = "a";

                        public function run(): void {
                            $unused = $this->x |> str_replace("a", sideEffect(), ?);
                        }
                    }',
                'output' => '<?php
                    function sideEffect(): string { echo "side effect"; return "b"; }

                    final class K {
                        public string $x = "a";

                        public function run(): void {
                            $this->x |> str_replace("a", sideEffect(), ?);
                        }
                    }',
                'php_version' => '8.6',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepSideEffectAfterPropertyFetch' => [
                'input' => '<?php
                    function sideEffect(): string { echo "SIDE EFFECT"; return "b"; }

                    final class K {
                        public string $x = "a";

                        public function run(): void {
                            $a = str_replace($this->x, sideEffect(), "a");
                        }
                    }',
                'output' => '<?php
                    function sideEffect(): string { echo "SIDE EFFECT"; return "b"; }

                    final class K {
                        public string $x = "a";

                        public function run(): void {
                            str_replace($this->x, sideEffect(), "a");
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepSideEffectInsidePropertyFetchObject' => [
                'input' => '<?php
                    final class O {
                        public string $x = "a";
                    }

                    function getObj(): O { echo "SIDE EFFECT"; return new O(); }

                    function foo(): void {
                        $a = getObj()->x;
                    }',
                'output' => '<?php
                    final class O {
                        public string $x = "a";
                    }

                    function getObj(): O { echo "SIDE EFFECT"; return new O(); }

                    function foo(): void {
                        getObj()->x;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'keepSideEffectAfterStaticPropertyFetch' => [
                'input' => '<?php
                    function sideEffect(): string { echo "SIDE EFFECT"; return "b"; }

                    final class K {
                        public static string $x = "a";

                        public function run(): void {
                            $a = str_replace(self::$x, sideEffect(), "a");
                        }
                    }',
                'output' => '<?php
                    function sideEffect(): string { echo "SIDE EFFECT"; return "b"; }

                    final class K {
                        public static string $x = "a";

                        public function run(): void {
                            str_replace(self::$x, sideEffect(), "a");
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
            'removeUnusedPropertyFetchOnly' => [
                'input' => '<?php
                    final class K {
                        public string $x = "a";

                        public function run(): void {
                            $a = $this->x;
                        }
                    }',
                'output' => '<?php
                    final class K {
                        public string $x = "a";

                        public function run(): void {
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedVariable'],
                'safe_types' => true,
            ],
        ];
    }
}

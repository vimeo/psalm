<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;

/**
 * @psalm-immutable
 */
final class UnusedCodeManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'addFinalToUnusedClassAfterUseStatements' => [
                'input' => '<?php
                    namespace Foo;

                    use DateTimeImmutable;
                    use RuntimeException;

                    class A {
                        public function foo(DateTimeImmutable $date) : void {
                            throw new RuntimeException($date->format("c"));
                        }
                    }',
                'output' => '<?php
                    namespace Foo;

                    use DateTimeImmutable;
                    use RuntimeException;

                    final class A {
                        public function foo(DateTimeImmutable $date) : void {
                            throw new RuntimeException($date->format("c"));
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['ClassMustBeFinal'],
                'safe_types' => true,
            ],
            'addFinalToReadonlyUnusedClass' => [
                'input' => '<?php
                    readonly class A {
                        public function __construct(public string $name) {}
                    }',
                'output' => '<?php
                    final readonly class A {
                        public function __construct(public string $name) {}
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['ClassMustBeFinal'],
                'safe_types' => true,
            ],
            'addFinalAfterAttributeOnUnusedClass' => [
                'input' => '<?php
                    #[Attribute]
                    class A {}',
                'output' => '<?php
                    #[Attribute]
                    final class A {}',
                'php_version' => '8.1',
                'issues_to_fix' => ['ClassMustBeFinal'],
                'safe_types' => true,
            ],
            'dontAddFinalToSuppressedUnusedClass' => [
                'input' => '<?php
                    /** @psalm-suppress ClassMustBeFinal */
                    class A {}',
                'output' => '<?php
                    /** @psalm-suppress ClassMustBeFinal */
                    class A {}',
                'php_version' => '8.1',
                'issues_to_fix' => ['ClassMustBeFinal'],
                'safe_types' => true,
            ],
            'addFinalAfterDocblockThatMentionsClass' => [
                'input' => '<?php
                    /**
                     * Example: class A is documented here.
                     */
                    class A {}',
                'output' => '<?php
                    /**
                     * Example: class A is documented here.
                     */
                    final class A {}',
                'php_version' => '8.1',
                'issues_to_fix' => ['ClassMustBeFinal'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedMethod' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        public function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedMethodInMiddle' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        public function bar() : void {}

                        public function bat() : void {}
                    }

                    (new A)->foo();
                    (new A)->bat();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}

                        public function bat() : void {}
                    }

                    (new A)->foo();
                    (new A)->bat();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'removeAllPossiblyUnusedMethods' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        public function bar() : void {}

                        public function bat() : void {}
                    }

                    new A();',
                'output' => '<?php
                    class A {

                    }

                    new A();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithMixedUse' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo($a) {
                        $a->foo();
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo($a) {
                        $a->foo();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithSuppression' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @psalm-suppress PossiblyUnusedMethod */
                        public function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @psalm-suppress PossiblyUnusedMethod */
                        public function bar() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedMethodWithSuppression' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @psalm-suppress UnusedMethod */
                        private function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @psalm-suppress UnusedMethod */
                        private function bar() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedMethodOnTheLineOfAUsedMethod' => [
                'input' => '<?php
                    final class A {
                        public function foo() : void {} private function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    final class A {
                        public function foo() : void {} private function bar() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'removeUnusedMethod' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        private function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'removeUnusedMethodAtBeginning' => [
                'input' => '<?php
                    class A {
                        private function foo() : void {}

                        public function bar() : void {}
                    }

                    (new A)->bar();',
                'output' => '<?php
                    class A {


                        public function bar() : void {}
                    }

                    (new A)->bar();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedMethodWithDocblock' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @return void */
                        public function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'removeUnusedMethodWithDocblock' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}

                        /** @return void */
                        private function bar() : void {}
                    }

                    (new A)->foo();',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    (new A)->foo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'unusedMethodKeepsUnusedConstructor' => [
                'input' => '<?php
                    final class H {
                        private function __construct(int $x) { echo $x; }

                        private function hidden() : void {}

                        public static function make() : void {}
                    }

                    H::make();',
                'output' => '<?php
                    final class H {
                        private function __construct(int $x) { echo $x; }

                        public static function make() : void {}
                    }

                    H::make();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedMethod'],
                'safe_types' => true,
            ],
            'possiblyUnusedMethodKeepsConstructorThatPromotesProperties' => [
                'input' => '<?php
                    interface Task
                    {
                        public function run(): string;
                    }

                    final class FileTask implements Task
                    {
                        public function __construct(private string $file) {}

                        public function unused(): void {}

                        public function run(): string
                        {
                            return $this->file;
                        }
                    }

                    /** @param class-string<Task> $class */
                    function start(string $class): Task
                    {
                        return new $class("a.php");
                    }

                    echo start(FileTask::class)->run();',
                'output' => '<?php
                    interface Task
                    {
                        public function run(): string;
                    }

                    final class FileTask implements Task
                    {
                        public function __construct(private string $file) {}

                        public function run(): string
                        {
                            return $this->file;
                        }
                    }

                    /** @param class-string<Task> $class */
                    function start(string $class): Task
                    {
                        return new $class("a.php");
                    }

                    echo start(FileTask::class)->run();',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'possiblyUnusedMethodKeepsConstructorThatInitializesProperties' => [
                'input' => '<?php
                    interface Task
                    {
                        public function run(): string;
                    }

                    final class FileTask implements Task
                    {
                        private string $file;

                        public function __construct(string $file)
                        {
                            $this->file = $file;
                        }

                        public function unused(): void {}

                        public function run(): string
                        {
                            return $this->file;
                        }
                    }

                    /** @param class-string<Task> $class */
                    function start(string $class): Task
                    {
                        return new $class("a.php");
                    }

                    echo start(FileTask::class)->run();',
                'output' => '<?php
                    interface Task
                    {
                        public function run(): string;
                    }

                    final class FileTask implements Task
                    {
                        private string $file;

                        public function __construct(string $file)
                        {
                            $this->file = $file;
                        }

                        public function run(): string
                        {
                            return $this->file;
                        }
                    }

                    /** @param class-string<Task> $class */
                    function start(string $class): Task
                    {
                        return new $class("a.php");
                    }

                    echo start(FileTask::class)->run();',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'possiblyUnusedMethodKeepsProtectedConstructor' => [
                'input' => '<?php
                    class H {
                        protected function __construct(int $x) { echo $x; }

                        protected function hidden() : void {}

                        public static function make() : void {}
                    }

                    H::make();',
                'output' => '<?php
                    class H {
                        protected function __construct(int $x) { echo $x; }

                        public static function make() : void {}
                    }

                    H::make();',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithVariableCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var();
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithVariableCallableCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function takeCallable(callable $c) : void {}

                    function foo(A $a, string $var) {
                        takeCallable([$a, $var]);
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function takeCallable(callable $c) : void {}

                    function foo(A $a, string $var) {
                        takeCallable([$a, $var]);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithCallUserFuncCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        call_user_func([$a, $var]);
                    }',
                'output' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        call_user_func([$a, $var]);
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithVariableCallableLhsCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                        public function bar() : void {}
                    }

                    function takeCallable(callable $c) : void {}

                    function foo($a) {
                        takeCallable([$a, "foo"]);
                    }

                    foo(new A);',
                'output' => '<?php
                    class A {
                        public function foo() : void {}

                    }

                    function takeCallable(callable $c) : void {}

                    function foo($a) {
                        takeCallable([$a, "foo"]);
                    }

                    foo(new A);',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedMethodWithVariableCallOnParent' => [
                'input' => '<?php
                    class A { }

                    class B extends A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var();
                    }

                    foo(new B);',
                'output' => '<?php
                    class A { }

                    class B extends A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var();
                    }

                    foo(new B);',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedMethodWithVariableCall' => [
                'input' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a, string $var) {
                        /** @psalm-ignore-variable-method */
                        echo $a->$var();
                    }',
                'output' => '<?php
                    class A {

                    }

                    function foo(A $a, string $var) {
                        /** @psalm-ignore-variable-method */
                        echo $a->$var();
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedMethodAndMissingReturnType' => [
                'input' => '<?php
                    class A {
                        public function foo() {}
                    }

                    new A();',
                'output' => '<?php
                    class A {

                    }

                    new A();',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedMethod', 'MissingReturnType'],
                'safe_types' => true,
            ],
            'removeAMultiPropertyDeclarationOfUnusedProperties' => [
                'input' => '<?php
                    class A {
                        private $foo, $bar;
                    }

                    new A();',
                'output' => '<?php
                    class A {

                    }

                    new A();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedPropertyOfAMultiPropertyDeclaration' => [
                'input' => '<?php
                    class A {
                        private $foo, $bar;

                        public function getFoo() { return $this->foo; }
                    }

                    echo (new A)->getFoo();',
                'output' => '<?php
                    class A {
                        private $foo, $bar;

                        public function getFoo() { return $this->foo; }
                    }

                    echo (new A)->getFoo();',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyOfAMultiPropertyDeclaration' => [
                'input' => '<?php
                    class A {
                        public $foo = "a", $bar = "b";
                    }

                    echo (new A)->foo;',
                'output' => '<?php
                    class A {
                        public $foo = "a", $bar = "b";
                    }

                    echo (new A)->foo;',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyOnTheLineOfAUsedProperty' => [
                'input' => '<?php
                    final class A {
                        public int $foo = 0; public int $bar = 0;
                    }

                    echo (new A)->foo;',
                'output' => '<?php
                    final class A {
                        public int $foo = 0; public int $bar = 0;
                    }

                    echo (new A)->foo;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyOnTheLineOfAUsedMethod' => [
                'input' => '<?php
                    final class A {
                        public int $foo = 0; public function bar(): int { return 1; }
                    }

                    echo (new A)->bar();',
                'output' => '<?php
                    final class A {
                        public int $foo = 0; public function bar(): int { return 1; }
                    }

                    echo (new A)->bar();',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyOfAOneLineClass' => [
                'input' => '<?php
                    final class A { public int $foo = 0; }

                    new A();',
                'output' => '<?php
                    final class A { public int $foo = 0; }

                    new A();',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyBeforeAMultiLineComment' => [
                'input' => '<?php
                    final class A {
                        public int $foo = 0; /* starts here
                        and ends here */
                    }

                    new A();',
                'output' => '<?php
                    final class A {
                        public int $foo = 0; /* starts here
                        and ends here */
                    }

                    new A();',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedPropertyWithATrailingComment' => [
                'input' => '<?php
                    final class A {
                        public int $foo = 0;

                        public int $bar = 0; // unused
                    }

                    echo (new A)->foo;',
                'output' => '<?php
                    final class A {
                        public int $foo = 0;
                    }

                    echo (new A)->foo;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPromotedProperty' => [
                'input' => '<?php
                    final class A {
                        public function __construct(public int $foo, public int $bar) {}
                    }

                    echo (new A(1, 2))->foo;',
                'output' => '<?php
                    final class A {
                        public function __construct(public int $foo, public int $bar) {}
                    }

                    echo (new A(1, 2))->foo;',
                'php_version' => '8.0',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedPromotedProperty' => [
                'input' => '<?php
                    final class A {
                        public function __construct(private int $foo, private int $bar) {}

                        public function getFoo(): int {
                            return $this->foo;
                        }
                    }

                    echo (new A(1, 2))->getFoo();',
                'output' => '<?php
                    final class A {
                        public function __construct(private int $foo, private int $bar) {}

                        public function getFoo(): int {
                            return $this->foo;
                        }
                    }

                    echo (new A(1, 2))->getFoo();',
                'php_version' => '8.0',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedPropertyWithDocblock' => [
                'input' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";

                        /** @var string */
                        public $bar = "hello";
                    }

                    echo (new A)->foo;',
                'output' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    echo (new A)->foo;',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithMixedUse' => [
                'input' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo($a) {
                        echo $a->foo;
                    }',
                'output' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo($a) {
                        echo $a->foo;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithSuppression' => [
                'input' => '<?php
                    /** @psalm-suppress PossiblyUnusedProperty */
                    class A {
                        public $foo = "hello";
                    }',
                'output' => '<?php
                    /** @psalm-suppress PossiblyUnusedProperty */
                    class A {
                        public $foo = "hello";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithItsOwnSuppression' => [
                'input' => '<?php
                    final class A {
                        /** @psalm-suppress PossiblyUnusedProperty */
                        public int $x = 0;
                    }

                    new A();',
                'output' => '<?php
                    final class A {
                        /** @psalm-suppress PossiblyUnusedProperty */
                        public int $x = 0;
                    }

                    new A();',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedPropertyWithItsOwnSuppression' => [
                'input' => '<?php
                    final class A {
                        /** @psalm-suppress UnusedProperty */
                        private int $x = 0;
                    }

                    new A();',
                'output' => '<?php
                    final class A {
                        /** @psalm-suppress UnusedProperty */
                        private int $x = 0;
                    }

                    new A();',
                'php_version' => '7.4',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableFetch' => [
                'input' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var;
                    }',
                'output' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'removePossiblyUnusedPropertyWithVariableFetch' => [
                'input' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        /** @psalm-ignore-variable-property */
                        echo $a->$var;
                    }',
                'output' => '<?php
                    class A {

                    }

                    function foo(A $a, string $var) {
                        /** @psalm-ignore-variable-property */
                        echo $a->$var;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableFetchInParent' => [
                'input' => '<?php
                    class A {
                        public function __set(string $k, $v) {
                            $this->$k = $v;
                        }
                    }

                    class B extends A {
                        public $foo = "hello";
                    }

                    (new B())->__set("foo", "bar");',
                'output' => '<?php
                    class A {
                        public function __set(string $k, $v) {
                            $this->$k = $v;
                        }
                    }

                    class B extends A {
                        public $foo = "hello";
                    }

                    (new B())->__set("foo", "bar");',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableOnParent' => [
                'input' => '<?php
                    class A {}

                    class B extends A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var;
                    }

                    foo(new A(), "foo");',
                'output' => '<?php
                    class A {}

                    class B extends A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        echo $a->$var;
                    }

                    foo(new A(), "foo");',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableFetchImplementedInterface' => [
                'input' => '<?php
                    interface I {}

                    class A implements I {
                        public $foo = "hello";
                    }

                    function foo(I $i, string $var) {
                        echo $i->$var;
                    }

                    foo(new A(), "foo");',
                'output' => '<?php
                    interface I {}

                    class A implements I {
                        public $foo = "hello";
                    }

                    function foo(I $i, string $var) {
                        echo $i->$var;
                    }

                    foo(new A(), "foo");',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithStaticVariableFetch' => [
                'input' => '<?php
                    class A {
                        public static $foo = "hello";
                    }

                    function foo(string $var) {
                        echo A::$$var;
                    }',
                'output' => '<?php
                    class A {
                        public static $foo = "hello";
                    }

                    function foo(string $var) {
                        echo A::$$var;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableAssignment' => [
                'input' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        $a->$var = "hello";
                    }',
                'output' => '<?php
                    class A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        $a->$var = "hello";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithVariableAssignmentOnParent' => [
                'input' => '<?php
                    class A {}

                    class B extends A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        $a->$var = "hello";
                    }

                    foo(new B);',
                'output' => '<?php
                    class A {}

                    class B extends A {
                        public $foo = "hello";
                    }

                    function foo(A $a, string $var) {
                        $a->$var = "hello";
                    }

                    foo(new B);',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithStaticVariableAssignment' => [
                'input' => '<?php
                    class A {
                        public static $foo = "hello";
                    }

                    function foo(string $var) {
                        A::$$var = "hello";
                    }',
                'output' => '<?php
                    class A {
                        public static $foo = "hello";
                    }

                    function foo(string $var) {
                        A::$$var = "hello";
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithConstructorAssignment' => [
                'input' => '<?php
                    final readonly class A {
                        public int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'output' => '<?php
                    final readonly class A {
                        public int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'php_version' => '8.2',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedProtectedPropertyWithAssignment' => [
                'input' => '<?php
                    class A {
                        protected int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'output' => '<?php
                    class A {
                        protected int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithExternalAssignment' => [
                'input' => '<?php
                    final class A {
                        public int $x = 0;
                    }

                    $a = new A();
                    $a->x = 1;
                    echo $a::class;',
                'output' => '<?php
                    final class A {
                        public int $x = 0;
                    }

                    $a = new A();
                    $a->x = 1;
                    echo $a::class;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertyWithArrayAppend' => [
                'input' => '<?php
                    final class A {
                        /** @var list<string> */
                        public array $x = [];
                    }

                    $a = new A();
                    $a->x[] = "bar";
                    echo $a::class;',
                'output' => '<?php
                    final class A {
                        /** @var list<string> */
                        public array $x = [];
                    }

                    $a = new A();
                    $a->x[] = "bar";
                    echo $a::class;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemovePossiblyUnusedPropertySharingAStatementWithAWrittenProperty' => [
                'input' => '<?php
                    final class A {
                        public int $x = 0, $y = 0;

                        public function __construct() { $this->y = 1; }
                    }

                    echo (new A())::class;',
                'output' => '<?php
                    final class A {
                        public int $x = 0, $y = 0;

                        public function __construct() { $this->y = 1; }
                    }

                    echo (new A())::class;',
                'php_version' => '7.4',
                'issues_to_fix' => ['PossiblyUnusedProperty'],
                'safe_types' => true,
            ],
            'dontRemoveUnusedPropertyWithConstructorAssignment' => [
                'input' => '<?php
                    final readonly class A {
                        private int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'output' => '<?php
                    final readonly class A {
                        private int $x;

                        public function __construct(int $x) { $this->x = $x; }
                    }

                    echo (new A(1))::class;',
                'php_version' => '8.2',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
            'removeUnusedPropertyWithDocblock' => [
                'input' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";

                        /** @var string */
                        private $bar = "hello";
                    }

                    echo (new A)->foo;',
                'output' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    echo (new A)->foo;',
                'php_version' => '7.1',
                'issues_to_fix' => ['UnusedProperty'],
                'safe_types' => true,
            ],
        ];
    }
}

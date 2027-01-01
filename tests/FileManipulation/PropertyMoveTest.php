<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function str_contains;

final class PropertyMoveTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    /**
     * @param array<string, string> $migrations
     */
    #[DataProvider('providerValidCodeParse')]
    public function testValidCode(
        string $input,
        string $output,
        array $migrations,
        ?string $php_version = null,
    ): void {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $config = new TestConfig();

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        if ($php_version !== null) {
            $this->project_analyzer->setPhpVersion($php_version, 'tests');
        }

        $context = new Context();

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            $input,
        );

        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->refactorCodeAfterCompletion($migrations);

        $this->analyzeFile($file_path, $context);

        $this->project_analyzer->prepareMigration();

        $codebase->analyzer->updateFile($file_path, false);

        $this->project_analyzer->migrateCode();

        $this->assertSame($output, $codebase->getFileContents($file_path));
    }


    /**
     * @return array<string,array{input:string,output:string,migrations:array<string, string>, php_version?: string}>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'moveSimpleStaticProperty' => [
                'input' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        /** @var ArrayObject<int, int> */
                        public static $foo;
                    }

                    class B {
                        public static function bar() : void {
                            foreach (A::$foo as $f) {}
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {

                    }

                    class B {
                        public static function bar() : void {
                            foreach (B::$fooBar as $f) {}
                        }

                        /** @var ArrayObject<int, int> */
                        public static $fooBar;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'renameInstanceProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $foo;
                    }

                    function foo(A $a) {
                        echo $a->foo;
                        $a->foo = 10;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $fooBar;
                    }

                    function foo(A $a) {
                        echo $a->fooBar;
                        $a->fooBar = 10;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameInstancePropertyOfCloneWith' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $foo;
                    }

                    function foo(A $a): A {
                        return clone($a, ["foo" => 10]);
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $fooBar;
                    }

                    function foo(A $a): A {
                        return clone($a, [\'fooBar\' => 10]);
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameInstancePropertyReadTwiceAndOnThis' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $foo;

                        public function get(): ?int {
                            return $this->foo;
                        }

                        public function set(): void {
                            $this->foo = 10;
                            $this->foo++;
                            $name = "foo";
                            echo $this->{"foo"}, $this->$name;
                            unset($this->foo);
                        }
                    }

                    class B extends A {
                        public function read(): ?int {
                            return $this->foo;
                        }
                    }

                    function foo(A $a): void {
                        echo $a->foo;
                        echo $a->foo;
                        if (isset($a->foo)) {
                            echo $a->foo;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $fooBar;

                        public function get(): ?int {
                            return $this->fooBar;
                        }

                        public function set(): void {
                            $this->fooBar = 10;
                            $this->fooBar++;
                            $name = "foo";
                            echo $this->{\'fooBar\'}, $this->fooBar;
                            unset($this->fooBar);
                        }
                    }

                    class B extends A {
                        public function read(): ?int {
                            return $this->fooBar;
                        }
                    }

                    function foo(A $a): void {
                        echo $a->fooBar;
                        echo $a->fooBar;
                        if (isset($a->fooBar)) {
                            echo $a->fooBar;
                        }
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameInstancePropertyRedeclaredInAChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public int $x = 1;
                    }

                    class Middle extends A {}

                    class B extends Middle {
                        public int $x = 2;

                        public function get(): int {
                            return $this->x;
                        }
                    }

                    class C extends B {}

                    function f(A $a, B $b, C $c): int {
                        return $a->x + $b->x + $c->x;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public int $y = 1;
                    }

                    class Middle extends A {}

                    class B extends Middle {
                        public int $y = 2;

                        public function get(): int {
                            return $this->y;
                        }
                    }

                    class C extends B {}

                    function f(A $a, B $b, C $c): int {
                        return $a->y + $b->y + $c->y;
                    }',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
            ],
            'renameInstancePropertyFromTheChildClassThatRedeclaresIt' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public int $x = 1;
                    }

                    class Middle extends A {}

                    class B extends Middle {
                        public int $x = 2;

                        public function get(): int {
                            return $this->x;
                        }
                    }

                    class C extends B {}

                    function f(A $a, B $b, C $c): int {
                        return $a->x + $b->x + $c->x;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public int $y = 1;
                    }

                    class Middle extends A {}

                    class B extends Middle {
                        public int $y = 2;

                        public function get(): int {
                            return $this->y;
                        }
                    }

                    class C extends B {}

                    function f(A $a, B $b, C $c): int {
                        return $a->y + $b->y + $c->y;
                    }',
                'migrations' => [
                    'Ns\B::$x' => 'Ns\B::$y',
                ],
            ],
            'renamePropertyRedeclaredInAnAnonymousClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public int $x = 1;
                    }

                    $o = new class extends A {
                        public int $x = 2;
                    };
                    echo $o->x;',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public int $y = 1;
                    }

                    $o = new class extends A {
                        public int $y = 2;
                    };
                    echo $o->y;',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
            ],
            'renamePropertyThatTheHooksOfTheChildClassReadAndWrite' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public int $x = 1;
                    }

                    class B extends A {
                        public int $x = 5 {
                            get => parent::$x::get() + 1;
                            set(int $value) {
                                parent::$x::set($value);
                            }
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public int $y = 1;
                    }

                    class B extends A {
                        public int $y = 5 {
                            get => parent::$y::get() + 1;
                            set(int $value) {
                                parent::$y::set($value);
                            }
                        }
                    }',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
                'php_version' => '8.4',
            ],
            'renamePropertyOfAnInterface' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        public int $x { get; }
                    }

                    function f(I $i): int {
                        return $i->x;
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        public int $y { get; }
                    }

                    function f(I $i): int {
                        return $i->y;
                    }',
                'migrations' => [
                    'Ns\I::$x' => 'Ns\I::$y',
                ],
                'php_version' => '8.4',
            ],
            'renamePrivatePropertyLeavesTheOneOfTheChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        private int $x = 1;

                        public function get(): int {
                            return $this->x;
                        }
                    }

                    class B extends A {
                        public int $x = 2;

                        public function getOwn(): int {
                            return $this->x;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        private int $y = 1;

                        public function get(): int {
                            return $this->y;
                        }
                    }

                    class B extends A {
                        public int $x = 2;

                        public function getOwn(): int {
                            return $this->x;
                        }
                    }',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
            ],
            'renamePropertyOfAnInterfaceAndOfTheClassesImplementingIt' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        public int $x { get; }
                    }

                    class A implements I {
                        public int $x = 1;
                    }

                    class B implements I {
                        public int $x { get => 2; }
                    }

                    function f(I $i, A $a, B $b): int {
                        return $i->x + $a->x + $b->x;
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        public int $y { get; }
                    }

                    class A implements I {
                        public int $y = 1;
                    }

                    class B implements I {
                        public int $y { get => 2; }
                    }

                    function f(I $i, A $a, B $b): int {
                        return $i->y + $a->y + $b->y;
                    }',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
                'php_version' => '8.4',
            ],
            'renameInstancePropertyLeavesTheMagicPropertyThatHidesIt' => [
                'input' => '<?php
                    namespace Ns;

                    /** @property int $foo */
                    final class Doc {
                        private int $foo = 1;

                        public function __get(string $name): int {
                            return $name === "foo" ? $this->foo : 0;
                        }
                    }

                    function f(Doc $d): int {
                        return $d->foo + $d->foo;
                    }',
                'output' => '<?php
                    namespace Ns;

                    /** @property int $foo */
                    final class Doc {
                        private int $fooBar = 1;

                        public function __get(string $name): int {
                            return $name === "foo" ? $this->fooBar : 0;
                        }
                    }

                    function f(Doc $d): int {
                        return $d->foo + $d->foo;
                    }',
                'migrations' => [
                    'Ns\Doc::$foo' => 'Ns\Doc::$fooBar',
                ],
            ],
            'renameInstancePropertyLeavesAWriteUnderOneOfSeveralNames' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $foo;
                        /** @var ?int */
                        public $bar;
                    }

                    /** @param "foo"|"bar" $n */
                    function foo(A $a, string $n) {
                        $a->$n = 10;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public $fooBar;
                        /** @var ?int */
                        public $bar;
                    }

                    /** @param "foo"|"bar" $n */
                    function foo(A $a, string $n) {
                        $a->$n = 10;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameStaticProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;
                    }

                    function foo() {
                        echo A::$foo;
                        A::$foo = 10;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $fooBar;
                    }

                    function foo() {
                        echo A::$fooBar;
                        A::$fooBar = 10;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameStaticPropertyRedeclaredInAChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public static int $x = 1;

                        public static function get(): int {
                            return static::$x;
                        }
                    }

                    class B extends A {
                        public static int $x = 2;
                    }

                    echo A::$x + B::$x;',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public static int $y = 1;

                        public static function get(): int {
                            return static::$y;
                        }
                    }

                    class B extends A {
                        public static int $y = 2;
                    }

                    echo A::$y + B::$y;',
                'migrations' => [
                    'Ns\A::$x' => 'Ns\A::$y',
                ],
            ],
            'moveStaticProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;
                    }

                    class B {

                    }

                    function foo() {
                        echo A::$foo;
                        A::$foo = 10;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {

                    }

                    class B {


                        /** @var int|null */
                        public static $fooBar;
                    }

                    function foo() {
                        echo B::$fooBar;
                        B::$fooBar = 10;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'movePropertyOutOfAClassDeclaredOnOneLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { public static int $foo = 1; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  }
                    final class B {
public static int $fooBar = 1;
}',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'movePropertyWithADocblockOnItsLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { /** @var int */ public static $foo = 1; public $p = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  public $p = 2; }
                    final class B {
/** @var int */ public static $fooBar = 1;
}',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'movePropertyWithATrailingComment' => [
                'input' => '<?php
                    namespace Ns;

                    final class A {
                        public static int $foo = 1; // the foo
                        public $p = 2;
                    }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {

                        public $p = 2;
                    }
                    final class B {
                        public static int $fooBar = 1; // the foo
}',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'moveStaticPropertyFetchedTwice' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;
                    }

                    class B {

                    }

                    function foo() {
                        echo A::$foo;
                        echo A::$foo;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {

                    }

                    class B {


                        /** @var int|null */
                        public static $fooBar;
                    }

                    function foo() {
                        echo B::$fooBar;
                        echo B::$fooBar;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\B::$fooBar',
                ],
            ],
            'renameStaticPropertyReadAfterAssignment' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;
                    }

                    function foo() {
                        A::$foo = 10;
                        echo A::$foo;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $fooBar;
                    }

                    function foo() {
                        A::$fooBar = 10;
                        echo A::$fooBar;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameStaticPropertyReadByALiteralName' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;
                    }

                    function foo(A $a): void {
                        $name = "foo";
                        echo A::${"foo"}, A::$$name, A::${$name}, $a::$foo;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $fooBar;
                    }

                    function foo(A $a): void {
                        $name = "foo";
                        echo A::${\'fooBar\'}, A::$fooBar, A::${\'fooBar\'}, $a::$fooBar;
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
            'renameStaticPropertyInsideDeclaringAndChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $foo;

                        public static function bar(): void {
                            echo self::$foo;
                            echo A::$foo;
                            echo static::$foo;
                        }
                    }

                    class C extends A {
                        public static function baz(): void {
                            echo parent::$foo;
                            echo C::$foo;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var ?int */
                        public static $fooBar;

                        public static function bar(): void {
                            echo self::$fooBar;
                            echo A::$fooBar;
                            echo static::$fooBar;
                        }
                    }

                    class C extends A {
                        public static function baz(): void {
                            echo parent::$fooBar;
                            echo C::$fooBar;
                        }
                    }',
                'migrations' => [
                    'Ns\A::$foo' => 'Ns\A::$fooBar',
                ],
            ],
        ];
    }
}

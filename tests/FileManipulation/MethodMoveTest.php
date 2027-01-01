<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\RefactorException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function str_contains;

final class MethodMoveTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    /**
     * @param array<string, string> $migrations
     * @param array<string, string> $other_files
     */
    #[DataProvider('providerValidCodeParse')]
    public function testValidCode(
        string $input,
        string $output,
        array $migrations,
        array $other_files = [],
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

        $context = new Context();

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            $input,
        );

        foreach ($other_files as $other_file_name => $other_file_contents) {
            $this->addFile(self::$src_dir_path . $other_file_name, $other_file_contents);
        }

        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->refactorCodeAfterCompletion($migrations);

        $this->analyzeFile($file_path, $context);

        $this->project_analyzer->prepareMigration();

        $codebase->analyzer->updateFile($file_path, false);

        $this->project_analyzer->migrateCode();

        $this->assertSame($output, $codebase->getFileContents($file_path));
    }


    public function testMigrationAloneMarksTheFileAsChanged(): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $input = '<?php
            namespace Ns;

            class A {
                public static function Foo() : void {}
            }

            class B {
            }';

        $this->addFile($file_path, $input);

        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->refactorCodeAfterCompletion(['Ns\A::Foo' => 'Ns\B::Fedcba']);
        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->prepareMigration();

        $this->assertSame(0, $codebase->analyzer->getChangedFilesCount());

        $this->project_analyzer->migrateCode();

        $this->assertNotSame($input, $codebase->getFileContents($file_path));
        $this->assertSame(1, $codebase->analyzer->getChangedFilesCount());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     * @psalm-pure
     */
    public static function providerRefusedRefactorings(): iterable
    {
        $count_to_total = ['Ns\A::count' => 'Ns\A::total'];

        yield 'implements a method outside the project' => [
            'class A implements \Countable {
                public function foo(): int { return $this->count(); }
                public function count(): int { return 0; }
            }',
            $count_to_total,
            'Cannot rename Ns\A::count: Countable::count, which is not in the project files, has to be renamed with it',
        ];
        yield 'an inherited method' => [
            'class Base { public function count(): int { return 0; } }
            class A extends Base {}',
            $count_to_total,
            'Ns\A::count is declared in Ns\Base: refactor it there',
        ];
        yield 'an inherited static method to another class' => [
            'class Base { public static function count(): int { return 0; } }
            class A extends Base {}
            class B {}',
            ['Ns\A::count' => 'Ns\B::count'],
            'Ns\A::count is declared in Ns\Base: refactor it there',
        ];
        yield 'an inherited property' => [
            'class Base { public int $count = 0; }
            class A extends Base {}',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Ns\A::$count is declared in Ns\Base: refactor it there',
        ];
        yield 'an inherited constant' => [
            'interface I { const COUNT = 0; }
            class A implements I {}',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Ns\A::COUNT is declared in Ns\I: refactor it there',
        ];
        yield 'a constant inherited through another class' => [
            'class Base { const COUNT = 0; }
            class Middle extends Base {}
            class A extends Middle {}',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Ns\A::COUNT is declared in Ns\Base: refactor it there',
        ];
        yield 'a constant of a trait' => [
            'trait T { const COUNT = 0; }
            class A { use T; }',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Cannot refactor Ns\A::COUNT: it is declared in the trait Ns\T',
        ];
        yield 'a constant of a trait, from the trait' => [
            'trait T { const COUNT = 0; }
            class A { use T; }',
            ['Ns\T::COUNT' => 'Ns\T::TOTAL'],
            'Cannot refactor Ns\T::COUNT: it is declared in the trait Ns\T',
        ];
        yield 'a constant of a trait used by a trait of the parent class' => [
            'trait U { const COUNT = 0; }
            trait T { use U; }
            class Base { use T; }
            class A extends Base {}',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Cannot refactor Ns\A::COUNT: it is declared in the trait Ns\U',
        ];
        yield 'a constant of a trait using itself' => [
            'trait T { use T; const COUNT = 0; }
            class A { use T; }',
            ['Ns\T::COUNT' => 'Ns\T::TOTAL'],
            'Cannot refactor Ns\T::COUNT: it is declared in the trait Ns\T',
        ];
        yield 'a constant of a trait used by the trait it uses' => [
            'trait T { use U; const COUNT = 0; }
            trait U { use T; }
            class A { use T; }',
            ['Ns\T::COUNT' => 'Ns\T::TOTAL'],
            'Cannot refactor Ns\T::COUNT: it is declared in the trait Ns\T',
        ];
        yield 'a constant of a class using a missing trait' => [
            'class A { use Missing; const COUNT = 0; }',
            ['Ns\A::COUNT' => 'Ns\A::class'],
            'A class constant must not be called class',
        ];
        yield 'a method into a class name' => [
            'class A { public static function count(): int { return 0; } }',
            ['Ns\A::count' => 'Ns\B'],
            'Cannot refactor Ns\A::count into Ns\B',
        ];
        yield 'a promoted property' => [
            'class A {
                public function __construct(private int $count) {}
                public function get(): int { return $this->count; }
            }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Cannot rename promoted property Ns\A::$count',
        ];
        yield 'a property redeclared as a promoted one' => [
            'class A { public int $count = 0; }
            class B extends A {
                public function __construct(public int $count) {}
            }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Cannot rename promoted property Ns\B::$count',
        ];
        yield 'a property of a class outside the project' => [
            'class A extends \Exception { protected $message = "a"; }',
            ['Ns\A::$message' => 'Ns\A::$text'],
            'Cannot rename Ns\A::$message: Exception::$message, which is not in the project files, has to be renamed',
        ];
        yield 'a property redeclared by the trait of a child class' => [
            'class A { public int $count = 0; }
            trait T { public int $count = 0; }
            class B extends A { use T; }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Cannot rename Ns\A::$count: the trait Ns\T declares it',
        ];
        yield 'a property also declared by a trait of the class' => [
            'trait T { private int $count = 0; }
            class A { use T; private int $count = 0; }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Cannot rename Ns\A::$count: the trait Ns\T declares it',
        ];
        yield 'a child class redeclaring the property has the new name' => [
            'class A { public int $count = 0; }
            class B extends A { public int $count = 1; public int $total = 2; }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Destination property Ns\B::$total already exists',
        ];
        yield 'a constant of an interface outside the project' => [
            'class A extends \DateTime { const ATOM = "Y"; }',
            ['Ns\A::ATOM' => 'Ns\A::YEAR'],
            'which is not in the project files, has to be renamed with it',
        ];
        yield 'a constant overridden by the trait of a child class' => [
            'class A { const COUNT = 0; }
            trait T { const COUNT = 1; }
            class B extends A { use T; }',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Cannot rename Ns\A::COUNT: the trait Ns\T declares it',
        ];
        yield 'a child class overriding the constant has the new name' => [
            'class A { const COUNT = 0; }
            class B extends A { const COUNT = 1; const TOTAL = 2; }',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Destination constant Ns\B::TOTAL already exists',
        ];
        yield 'a property of a trait' => [
            'trait T { public int $count = 0; }',
            ['Ns\T::$count' => 'Ns\T::$total'],
            'Cannot rename Ns\T::$count: the trait Ns\T declares it',
        ];
        yield 'a child class inheriting the property has the new name' => [
            'class A { public int $count = 0; }
            class B extends A { public int $total = 2; }',
            ['Ns\A::$count' => 'Ns\A::$total'],
            'Destination property Ns\B::$total already exists',
        ];
        yield 'a child class inheriting the constant has the new name' => [
            'class A { const COUNT = 0; }
            class B extends A { const TOTAL = 2; }',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL'],
            'Destination constant Ns\B::TOTAL already exists',
        ];
        yield 'a case of an enum has the new name of the constant' => [
            'interface I { const COUNT = 0; }
            enum E implements I { const COUNT = 1; case TOTAL; }',
            ['Ns\I::COUNT' => 'Ns\I::TOTAL'],
            'Destination constant Ns\E::TOTAL already exists',
        ];
        yield 'a constant that a case of an enum overrides' => [
            'interface I { const COUNT = 0; }
            enum E implements I { case COUNT; }',
            ['Ns\I::COUNT' => 'Ns\I::TOTAL'],
            'Cannot rename Ns\I::COUNT: the enum Ns\E has a case of that name',
        ];
        yield 'a property and the one overriding it to different names' => [
            'class A { public int $count = 0; }
            class B extends A { public int $count = 1; }',
            ['Ns\A::$count' => 'Ns\A::$total', 'Ns\B::$count' => 'Ns\B::$sum'],
            'to both total and sum',
        ];
        yield 'a constant and the one overriding it to different names' => [
            'class A { const COUNT = 0; }
            class B extends A { const COUNT = 1; }',
            ['Ns\A::COUNT' => 'Ns\A::TOTAL', 'Ns\B::COUNT' => 'Ns\B::SUM'],
            'to both TOTAL and SUM',
        ];
        yield 'a method and the one overriding it to different names' => [
            'class A { public function count(): int { return 0; } }
            class B extends A { public function count(): int { return 1; } }',
            ['Ns\A::count' => 'Ns\A::total', 'Ns\B::count' => 'Ns\B::sum'],
            'to both total and sum',
        ];
        yield 'a class with the name of an interface' => [
            'class A {}
            interface I {}',
            ['Ns\A' => 'Ns\I'],
            'Destination class Ns\I already exists',
        ];
        yield 'a class with the name of an import of its file' => [
            'use Other\Client;
            class A extends Client {}',
            ['Ns\A' => 'Ns\Client'],
            'Cannot rename Ns\A into Ns\Client: its file imports Other\Client as Client',
        ];
        yield 'a class with the name of an import that is renamed too' => [
            'use Other\Client;
            class A extends Client {}
            namespace Other;
            class Client {}',
            ['Other\Client' => 'Other\A', 'Ns\A' => 'Ns\Client'],
            'Cannot rename Ns\A into Ns\Client: its file imports Other\Client as Client',
        ];
        yield 'two classes with the same destination' => [
            'class A {}
            class B {}',
            ['Ns\A' => 'Ns\C', 'Ns\B' => 'Ns\C'],
            'Destination class Ns\C already exists',
        ];
        yield 'an override has the new name' => [
            'class A { public function count(): int { return 0; } }
            class B extends A {
                public function count(): int { return 1; }
                public function total(): int { return 2; }
            }',
            $count_to_total,
            'Destination method Ns\B::total already exists',
        ];
        yield 'a child class inheriting the method has the new name' => [
            'class A { public function count(): int { return 0; } }
            class B extends A { public function total(): int { return 2; } }',
            $count_to_total,
            'Destination method Ns\B::total already exists',
        ];
        yield 'the trait of a child class has a method of the new name' => [
            'class A { public function count(): int { return 0; } }
            trait T { public function total(): int { return 2; } }
            class B extends A { use T; }',
            $count_to_total,
            'Destination method Ns\B::total already exists',
        ];
        yield 'the class using a trait has the new name of its private method' => [
            'trait T { private function count(): int { return 0; } }
            class A { use T; public function total(): int { return 2; } }',
            ['Ns\T::count' => 'Ns\T::total'],
            'Destination method Ns\A::total already exists',
        ];
        yield 'a class outside the project' => [
            'echo \count(new \ArrayObject());',
            ['ArrayObject' => 'Ns\Items'],
            'Class ArrayObject is not in the project files',
        ];
        yield 'a method of a class outside the project' => [
            'class A {}
            echo \DateTime::createFromFormat("Y", "2026");',
            ['DateTime::createFromFormat' => 'Ns\A::createFromFormat'],
            'Class DateTime is not in the project files',
        ];
        yield 'a constant of a class outside the project' => [
            'class A {}
            echo \DateTime::ATOM;',
            ['DateTime::ATOM' => 'Ns\A::ATOM'],
            'Class DateTime is not in the project files',
        ];
        yield 'a method into a class outside the project' => [
            'class A { public static function count(): int { return 0; } }
            echo \count(new \ArrayObject());',
            ['Ns\A::count' => 'ArrayObject::total'],
            'Class ArrayObject is not in the project files',
        ];
    }

    /**
     * @param array<string, string> $refactorings
     */
    #[DataProvider('providerRefusedRefactorings')]
    public function testRefactoringIsRefused(string $code, array $refactorings, string $message): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php namespace Ns; ' . $code);
        $this->project_analyzer->refactorCodeAfterCompletion($refactorings);

        $this->expectException(RefactorException::class);
        $this->expectExceptionMessage($message);

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string,array{
     *     input:string,
     *     output:string,
     *     migrations:array<string, string>,
     *     other_files?:array<string, string>
     * }>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'moveSimpleStaticMethodWithForeachIterator' => [
                'input' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    A::Foo();

                    class A {
                        /**
                         * @return ArrayObject<int, int>
                         */
                        public static function Foo() {
                            return new ArrayObject([1, 2, 3]);
                        }
                    }

                    class B {
                        public static function bar() : void {
                            A::Foo();
                            foreach (A::Foo() as $f) {}
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    B::Fe();

                    class A {

                    }

                    class B {
                        public static function bar() : void {
                            B::Fe();
                            foreach (B::Fe() as $f) {}
                        }

                        /**
                         * @return ArrayObject<int, int>
                         */
                        public static function Fe() {
                            return new ArrayObject([1, 2, 3]);
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fe',
                ],
            ],
            'moveSimpleStaticMethodWithConstant' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;

                        public static function Foo() : void {
                            echo self::C;
                        }
                    }

                    class B {

                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;


                    }

                    class B {


                        public static function Fe() : void {
                            echo A::C;
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fe',
                ],
            ],
            'moveSimpleStaticMethodWithProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /** @var int */
                        public static $baz;

                        public static function Foo() : void {
                            echo self::$baz;
                            echo A::$baz . " ";
                            self::$baz = 12;
                            A::$baz = 14;
                        }
                    }

                    class B {

                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        /** @var int */
                        public static $baz;


                    }

                    class B {


                        public static function Fe() : void {
                            echo A::$baz;
                            echo A::$baz . " ";
                            A::$baz = 12;
                            A::$baz = 14;
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fe',
                ],
            ],
            'moveStaticMethodReadingAStaticPropertyOfAnObject' => [
                'input' => '<?php
                    namespace Ns;

                    class C {
                        public static int $p = 1;
                    }

                    class A {
                        public static function foo(C $c): int {
                            return $c::$p;
                        }
                    }

                    class B {
                    }',
                'output' => '<?php
                    namespace Ns;

                    class C {
                        public static int $p = 1;
                    }

                    class A {

                    }

                    class B {

                        public static function foo(C $c): int {
                            return $c::$p;
                        }
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::foo',
                ],
            ],
            'moveStaticMethodIntoNamespaceWithExistingUse' => [
                'input' => '<?php
                    namespace {
                        class A {
                            public static function Foo() : void {}
                        }
                    }

                    namespace Ns {
                        use A;

                        class C {
                            public static function Bar() : void {
                                A::Foo();
                            }
                        }
                    }

                    namespace Ns\A {
                        class B {

                        }
                    }',
                'output' => '<?php
                    namespace {
                        class A {

                        }
                    }

                    namespace Ns {
                        use A;

                        class C {
                            public static function Bar() : void {
                                \Ns\A\B::Fedcba();
                            }
                        }
                    }

                    namespace Ns\A {
                        class B {


                            public static function Fedcba() : void {}
                        }
                    }',
                'migrations' => [
                    'A::Foo' => 'Ns\A\B::Fedcba',
                ],
            ],
            'moveEmptyStaticMethodOnly' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /**
                         * @return void
                         */
                        public static function Foo() : void {}
                    }

                    class B {
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {

                    }

                    class B {

                        /**
                         * @return void
                         */
                        public static function Fedcba() : void {}
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fedcba',
                ],
            ],
            'moveMethodOutOfAClassDeclaredOnOneLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { public static function foo() : int { return 1; } }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  }
                    final class B {
public static function bar() : int { return 1; }
}',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::bar',
                ],
            ],
            'moveMethodOutOfAClassWithOtherMembersOnTheSameLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { const C = 1; public static function foo() : int { return 1; } public $p = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A { const C = 1;  public $p = 2; }
                    final class B {
public static function bar() : int { return 1; }
}',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::bar',
                ],
            ],
            'moveMethodWithADocblockOnItsLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { /** @return int */ public static function foo() : int { return 1; } public $p = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  public $p = 2; }
                    final class B {
/** @return int */ public static function bar() : int { return 1; }
}',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::bar',
                ],
            ],
            'moveMethodWithADocblockStartingOnTheClassLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { /** doc
                     * more */
                    public static function foo() : int { return 1; } }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  }
                    final class B {
/** doc
                     * more */
                    public static function bar() : int { return 1; }
}',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::bar',
                ],
            ],
            'moveMethodWithATrailingComment' => [
                'input' => '<?php
                    namespace Ns;

                    final class A {
                        public static function foo() : int { return 1; } // the foo
                        public $p = 2;
                    }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {

                        public $p = 2;
                    }
                    final class B {
                        public static function bar() : int { return 1; } // the foo
}',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\B::bar',
                ],
            ],
            'moveStaticMethodOnly' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;

                        /**
                         * @param self $a1
                         * Some description
                         * @param ?self
                         *        $a2
                         * @param array<
                         *     int,
                         *     self
                         * > $a3
                         * @return self
                         */
                        public static function Foo(self $a1, ?self $a2, array $a3) : self {
                            echo self::C;
                            echo A::C;
                            self::Bar();
                            A::Bar();
                            echo \Ns\B::D;
                            new A();
                            /** @var self */
                            $a = new self();
                            new B();

                            return $a;
                        }

                        public static function Bar() : void {}
                    }

                    class B {
                        const D = 5;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;



                        public static function Bar() : void {}
                    }

                    class B {
                        const D = 5;

                        /**
                         * @param A $a1
                         * Some description
                         * @param A|null
                         *        $a2
                         * @param array<int, A> $a3
                         * @return A
                         */
                        public static function Fedbca(A $a1, ?A $a2, array $a3) : A {
                            echo A::C;
                            echo A::C;
                            A::Bar();
                            A::Bar();
                            echo B::D;
                            new A();
                            /** @var A */
                            $a = new A();
                            new B();

                            return $a;
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fedbca',
                ],
            ],
            'moveTwoStaticMethods' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;

                        /**
                         * @param self $a1
                         * Some description
                         * @param ?self
                         *        $a2
                         * @param array<
                         *     int,
                         *     self
                         * > $a3
                         * @return self
                         */
                        public static function Foo(self $a1, ?self $a2, array $a3) : self {
                            echo self::C;
                            echo A::C;
                            self::Bar();
                            A::Bar();
                            echo \Ns\B::D;
                            new A();
                            /** @var self */
                            $a = new self();
                            new B();

                            return $a;
                        }

                        public static function Bar() : void {}
                    }

                    class B {
                        const D = 5;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;




                    }

                    class B {
                        const D = 5;

                        /**
                         * @param A $a1
                         * Some description
                         * @param A|null
                         *        $a2
                         * @param array<int, A> $a3
                         * @return A
                         */
                        public static function Fedbca(A $a1, ?A $a2, array $a3) : A {
                            echo A::C;
                            echo A::C;
                            self::Blacksheep();
                            B::Blacksheep();
                            echo B::D;
                            new A();
                            /** @var A */
                            $a = new A();
                            new B();

                            return $a;
                        }

                        public static function Blacksheep() : void {}
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fedbca',
                    'Ns\A::Bar' => 'Ns\B::Blacksheep',
                ],
            ],
            'moveInstanceMethodIntoSubclassOnly' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;

                        /**
                         * @param self $a1
                         * Some description
                         * @param ?self
                         *        $a2
                         * @param array<
                         *     int,
                         *     self
                         * > $a3
                         * @return self
                         */
                        public function Foo(self $a1, ?self $a2, array $a3) : self {
                            echo self::C;
                            echo A::C;
                            $this->Bar();
                            A::Bar();
                            echo \Ns\AChild::D;
                            new A();
                            /** @var self */
                            $a = new self();
                            new AChild();

                            return $a;
                        }

                        public function Bar() : void {}
                    }

                    class AChild extends A {
                        const D = 5;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;



                        public function Bar() : void {}
                    }

                    class AChild extends A {
                        const D = 5;

                        /**
                         * @param A $a1
                         * Some description
                         * @param A|null
                         *        $a2
                         * @param array<int, A> $a3
                         * @return A
                         */
                        public function Fedbca(A $a1, ?A $a2, array $a3) : A {
                            echo A::C;
                            echo A::C;
                            $this->Bar();
                            A::Bar();
                            echo AChild::D;
                            new A();
                            /** @var A */
                            $a = new A();
                            new AChild();

                            return $a;
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\AChild::Fedbca',
                ],
            ],
            'moveStaticMethodAndReferencesFromAbove' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;

                        /**
                         * @return void
                         */
                        public static function Foo() : void {
                            echo self::C;
                        }
                    }

                    class B {
                        public static function bar() : void {
                            A::Foo();
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const C = 5;


                    }

                    class B {
                        public static function bar() : void {
                            B::Fe();
                        }

                        /**
                         * @return void
                         */
                        public static function Fe() : void {
                            echo A::C;
                        }
                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fe',
                ],
            ],
            'moveStaticMethodAndReferencesFromBelow' => [
                'input' => '<?php
                    namespace Ns;

                    class B {
                        public static function bar() : void {
                            A::Foo();
                        }
                    }

                    class A {
                        const C = 5;

                        /**
                         * @return void
                         */
                        public static function Foo() : void {
                            echo self::C;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        public static function bar() : void {
                            B::Fe();
                        }

                        /**
                         * @return void
                         */
                        public static function Fe() : void {
                            echo A::C;
                        }
                    }

                    class A {
                        const C = 5;


                    }',
                'migrations' => [
                    'Ns\A::Foo' => 'Ns\B::Fe',
                ],
            ],
            'moveStaticMethodAndReferencesAcrossNamespaces' => [
                'input' => '<?php
                    namespace Ns1 {
                        class A {
                            const C = 5;

                            /**
                             * @return void
                             */
                            public static function Foo() : void {
                                echo self::C;
                            }
                        }
                    }

                    namespace Ns2\Ns3 {
                        class B {
                            public static function bar() : void {
                                \Ns1\A::Foo();
                            }
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class A {
                            const C = 5;


                        }
                    }

                    namespace Ns2\Ns3 {
                        class B {
                            public static function bar() : void {
                                B::Fe();
                            }

                            /**
                             * @return void
                             */
                            public static function Fe() : void {
                                echo \Ns1\A::C;
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::Foo' => 'Ns2\Ns3\B::Fe',
                ],
            ],
            'moveStaticMethodWithAnAnonymousClassAcrossNamespaces' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {
                            public static int $p = 1;
                            const C = 1;
                            public static function dm(): void {}
                        }

                        class A {
                            public static function make(): object {
                                return new class extends D {
                                    const Q = "q";
                                    public static function helper(): void {}
                                    /** @return D */
                                    public function same(D $d, string $name): D {
                                        echo self::class;
                                        self::$p = 2;
                                        echo static::$p;
                                        echo self::Q . static::Q;
                                        static::helper();
                                        echo parent::$p;
                                        echo parent::C;
                                        parent::dm();
                                        echo isset(D::${$name}) ? "set" : "unset";
                                        return new D();
                                    }
                                };
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {
                            public static int $p = 1;
                            const C = 1;
                            public static function dm(): void {}
                        }

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new class extends \Ns1\D {
                                    const Q = "q";
                                    public static function helper(): void {}
                                    /** @return \Ns1\D */
                                    public function same(\Ns1\D $d, string $name): \Ns1\D {
                                        echo self::class;
                                        self::$p = 2;
                                        echo static::$p;
                                        echo self::Q . static::Q;
                                        static::helper();
                                        echo parent::$p;
                                        echo parent::C;
                                        parent::dm();
                                        echo isset(\Ns1\D::${$name}) ? "set" : "unset";
                                        return new \Ns1\D();
                                    }
                                };
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns2\B::make',
                ],
            ],
            'moveStaticMethodWithAnAnonymousClassTraitAndPropertyAcrossNamespaces' => [
                'input' => '<?php
                    namespace Ns1 {
                        trait T {
                            public function foo(): void {}
                        }
                        trait U {
                            public function foo(): void {}
                        }
                        class D {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @property D $magic
                                     * @property-read ?D $other
                                     * @psalm-property-write list<D> $items
                                     * @property D $twice
                                     * @property ?D $twice
                                     */
                                    class extends D {
                                        use T, U {
                                            T::foo insteadof U;
                                        }
                                    };
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        trait T {
                            public function foo(): void {}
                        }
                        trait U {
                            public function foo(): void {}
                        }
                        class D {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @property \Ns1\D $magic
                                     * @property-read \Ns1\D|null $other
                                     * @psalm-property-write list<\Ns1\D> $items
                                     * @property \Ns1\D $twice
                                     * @property \Ns1\D|null $twice
                                     */
                                    class extends \Ns1\D {
                                        use \Ns1\T, \Ns1\U {
                                            \Ns1\T::foo insteadof \Ns1\U;
                                        }
                                    };
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns2\B::make',
                ],
            ],
            'moveAnonymousClassKeepsReservedDocblockTypes' => [
                'input' => '<?php
                    namespace Ns1 {
                        class Resource {}
                        class Numeric {}
                        class Scalar {}
                        class Integer {}
                        class Boolean {}
                        class Double {}
                        class Real {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method resource open(numeric $n, scalar $s, integer $i, boolean $b, double $d, real $r)
                                     * @method Resource realResource(\Ns1\Resource $r)
                                     */
                                    class {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class Resource {}
                        class Numeric {}
                        class Scalar {}
                        class Integer {}
                        class Boolean {}
                        class Double {}
                        class Real {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method resource open(numeric $n, scalar $s, integer $i, boolean $b, double $d, real $r)
                                     * @method \Ns1\Resource realResource(\Ns1\Resource $r)
                                     */
                                    class {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassImplementsAndImportsType' => [
                'input' => '<?php
                    namespace Ns1 {
                        /** @psalm-type X = int */
                        class D {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @implements \IteratorAggregate<int, D>
                                     * @psalm-import-type X from D as Imported
                                     * @method Imported item(D $d)
                                     * @see D::class
                                     */
                                    class implements \IteratorAggregate {
                                        public function getIterator(): \Traversable {
                                            yield new D;
                                        }
                                    };
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        /** @psalm-type X = int */
                        class D {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @implements \IteratorAggregate<int, \Ns1\D>
                                     * @psalm-import-type X from \Ns1\D as Imported
                                     * @method Imported item(\Ns1\D $d)
                                     * @see \Ns1\D::class
                                     */
                                    class implements \IteratorAggregate {
                                        public function getIterator(): \Traversable {
                                            yield new \Ns1\D;
                                        }
                                    };
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassDocblockAcrossNamespaces' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Covariant {}
                        class Min {}
                        class Max {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @mixin D describes a D
                                     * @mixin Box<
                                     *     covariant D
                                     * > describes a box
                                     * @mixin Box<int<min, max>>
                                     * @extends Box<D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Covariant {}
                        class Min {}
                        class Max {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method \Ns1\D build(\Ns1\D $d)
                                     * @mixin \Ns1\D describes a D
                                     * @mixin \Ns1\Box<
                                     *     covariant \Ns1\D
                                     * > describes a box
                                     * @mixin \Ns1\Box<int<min, max>>
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassKeepsImportedConstantAndRenamesClass' => [
                'input' => '<?php
                    namespace Options {
                        const Bound = 1;
                        class Bound {}
                    }

                    namespace Ns1 {
                        use const Options\Bound as FLAG;

                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin Box<int-mask<FLAG>>
                                     * @method \Options\Bound value()
                                     */
                                    class {};
                            }
                        }
                    }

                    namespace Ns2 {
                        use const Options\Bound as FLAG;

                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Options {
                        const Bound = 1;
                        class Renamed {}
                    }

                    namespace Ns1 {
                        use const Options\Bound as FLAG;

                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        use const Options\Bound as FLAG;

                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin \Ns1\Box<int-mask<FLAG>>
                                     * @method \Options\Renamed value()
                                     */
                                    class {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make', 'Options\Bound' => 'Options\Renamed'],
            ],
            'moveAnonymousClassMethodTagUsingDestinationImport' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method static ?D create(array<int, D> $ds, string $hint = "D, )") describes D
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        use Ns1\D as ImportedD;
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        use Ns1\D as ImportedD;
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method static ?ImportedD create(array<int, ImportedD> $ds, string $hint = "D, )") describes D
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassMixinTagPastShadowingImport' => [
                'input' => '<?php
                    namespace Ns1 {
                        use Ns2\Imported as DType;
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin DType
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class Imported {}
                    }

                    namespace Ns2 {
                        use Ns1\D as Imported;
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        use Ns2\Imported as DType;
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class Imported {}
                    }

                    namespace Ns2 {
                        use Ns1\D as Imported;
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin \Ns2\Imported
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassDocblockWithinNamespace' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @extends Box<D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns1 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns1 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @extends Box<D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns1\B::make'],
            ],
            'moveAnonymousClassDocblockAndRenameItsReferencedClass' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class Renamed {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method \Ns1\Renamed build(\Ns1\Renamed $d)
                                     * @extends \Ns1\Box<\Ns1\Renamed>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make', 'Ns1\D' => 'Ns1\Renamed'],
            ],
            'moveAnonymousClassDocblockUsingAnAliasForARenamedClass' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        use Ns1\Renamed as D;
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class Renamed {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        use Ns1\Renamed as D;
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method D build(D $d)
                                     * @extends \Ns1\Box<\Ns1\Renamed>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make', 'Ns1\D' => 'Ns1\Renamed'],
            ],
            'moveAnonymousClassMethodTagWithIntegerRangeBounds' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Min {}
                        class Max {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method list<int<min, 0>> build(integer<1, max> $n, min $lower, Max $upper)
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Min {}
                        class Max {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method list<int<min, 0>> build(integer<1, max> $n, \Ns1\min $lower, \Ns1\Max $upper)
                                     * @extends \Ns1\Box<\Ns1\D>
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassMethodTagWithConditionalTypes' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Is {}
                        class Not {}
                        /** @template T */
                        class Box {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @method ($value is
                                     * not D ? Is : Not) build(D $value)
                                     * @method ($value is D ? Not : Is) choose(D $value)
                                     */
                                    class extends Box {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        class Is {}
                        class Not {}
                        /** @template T */
                        class Box {}

                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @method ($value is
                                     * not \Ns1\D ? \Ns1\Is : \Ns1\Not) build(\Ns1\D $value)
                                     * @method ($value is \Ns1\D ? \Ns1\Not : \Ns1\Is) choose(\Ns1\D $value)
                                     */
                                    class extends \Ns1\Box {};
                            }
                        }
                    }',
                'migrations' => ['Ns1\A::make' => 'Ns2\B::make'],
            ],
            'moveAnonymousClassDocblockAndItsReferencedNamespace' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}

                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin D
                                     * @method \Ns1\D build(D $d, OtherFile $f, OtherBlock $b)
                                     */
                                    class {};
                            }
                        }
                    }

                    namespace Ns1 {
                        class OtherBlock {}
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns2 {
                        class D {}

                        class A {

                        }
                    }

                    namespace Ns1 {
                        class OtherBlock {}
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @mixin D
                                     * @method \Ns2\D build(D $d, \Ns1\OtherFile $f, \Ns1\OtherBlock $b)
                                     */
                                    class {};
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns2\B::make',
                    'Ns1\A' => 'Ns2\A',
                    'Ns1\D' => 'Ns2\D',
                ],
                'other_files' => ['otherfile.php' => '<?php namespace Ns1; class OtherFile {}'],
            ],
            'moveAnonymousClassDocblockWithinItsMovedNamespaceBlock' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}

                        class A {
                            public static function make(): object {
                                return new
                                    /** @method D build(\Ns1\D $d, OtherFile $f) */
                                    class {};
                            }
                        }

                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns2 {
                        class D {}

                        class A {

                        }

                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /** @method D build(\Ns2\D $d, \Ns1\OtherFile $f) */
                                    class {};
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns1\B::make',
                    'Ns1\A' => 'Ns2\A',
                    'Ns1\B' => 'Ns2\B',
                    'Ns1\D' => 'Ns2\D',
                ],
                'other_files' => ['otherfile.php' => '<?php namespace Ns1; class OtherFile {}'],
            ],
            'moveStaticMethodWithAnAnonymousClassAndAnEmptyTemplateAcrossNamespaces' => [
                'input' => '<?php
                    namespace Ns1 {
                        class D {}
                        class A {
                            public static function make(): object {
                                return new
                                    /**
                                     * @template
                                     * @property D $magic
                                     */
                                    class extends D {};
                            }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class D {}
                        class A {

                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new
                                    /**
                                     * @template
                                     * @property \Ns1\D $magic
                                     */
                                    class extends \Ns1\D {};
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns2\B::make',
                ],
            ],
            'moveStaticMethodWithAnonymousClassUsingTraitFromAnotherFile' => [
                'input' => '<?php
                    namespace Ns1 {
                        class A {
                            public static function make(): object {
                                return new class {
                                    use T;
                                };
                            }
                            public static function keep(): string { return ""; }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class A {

                            public static function keep(): string { return ""; }
                        }
                    }

                    namespace Ns2 {
                        class B {
                            const X = 1;

                            public static function make(): object {
                                return new class {
                                    use \Ns1\T;
                                };
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::make' => 'Ns2\B::make',
                ],
                'other_files' => [
                    'T.php' => '<?php
                        namespace Ns1;
                        trait V {}
                        trait T { use V; }',
                ],
            ],
            'moveStaticMethodAndReferencesAcrossNamespacesWithExistingUse' => [
                'input' => '<?php
                    namespace Ns1 {
                        class A {
                            const C = 5;

                            /**
                             * @return void
                             */
                            public static function Foo() : void {
                                echo self::C;
                            }
                        }
                    }

                    namespace Ns2\Ns3 {
                        use Ns1\A;

                        class B {
                            public static function bar() : void {
                                \Ns1\A::Foo();
                            }
                        }
                    }',
                'output' => '<?php
                    namespace Ns1 {
                        class A {
                            const C = 5;


                        }
                    }

                    namespace Ns2\Ns3 {
                        use Ns1\A;

                        class B {
                            public static function bar() : void {
                                B::Fedcba();
                            }

                            /**
                             * @return void
                             */
                            public static function Fedcba() : void {
                                echo A::C;
                            }
                        }
                    }',
                'migrations' => [
                    'Ns1\A::Foo' => 'Ns2\Ns3\B::Fedcba',
                ],
            ],
            'renameInstanceMethod' => [
                'input' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        /**
                         * @return ArrayObject<int, int>
                         */
                        public function Foo() {
                            return new ArrayObject([self::C]);
                        }

                        public function bat() {
                            $this->foo();
                        }
                    }

                    class B extends A {
                        public static function bar(A $a) : void {
                            $a->Foo();

                            $this->foo();
                            parent::foo();

                            foreach ($a->Foo() as $f) {}
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        /**
                         * @return ArrayObject<int, int>
                         */
                        public function Fedcba() {
                            return new ArrayObject([self::C]);
                        }

                        public function bat() {
                            $this->Fedcba();
                        }
                    }

                    class B extends A {
                        public static function bar(A $a) : void {
                            $a->Fedcba();

                            $this->Fedcba();
                            parent::Fedcba();

                            foreach ($a->Fedcba() as $f) {}
                        }
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::Fedcba',
                ],
            ],
            'renameMethodWithItsOverrides' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        public function foo(): string;
                    }

                    class A implements I {
                        public function foo(): string { return "a"; }
                    }

                    final class B extends A {
                        public function foo(): string { return parent::foo(); }
                    }

                    final class Other {
                        public function foo(): string { return "other"; }
                    }

                    function bar(I $i, A $a, B $b, Other $other): string {
                        return $i->foo() . $a->foo() . $b->foo() . $other->foo();
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        public function renamed(): string;
                    }

                    class A implements I {
                        public function renamed(): string { return "a"; }
                    }

                    final class B extends A {
                        public function renamed(): string { return parent::renamed(); }
                    }

                    final class Other {
                        public function foo(): string { return "other"; }
                    }

                    function bar(I $i, A $a, B $b, Other $other): string {
                        return $i->renamed() . $a->renamed() . $b->renamed() . $other->foo();
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::renamed',
                ],
            ],
            'renameMethodOverriddenInAnAnonymousClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public function x(): int { return 1; }
                    }

                    $o = new class extends A {
                        public function x(): int { return 2; }
                    };
                    echo $o->x();',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public function y(): int { return 1; }
                    }

                    $o = new class extends A {
                        public function y(): int { return 2; }
                    };
                    echo $o->y();',
                'migrations' => [
                    'Ns\A::x' => 'Ns\A::y',
                ],
            ],
            'renameStaticMethodWithItsOverrides' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public static function foo(): string { return "a"; }
                    }

                    final class B extends A {
                        public static function foo(): string { return "b" . parent::foo(); }
                    }

                    echo A::foo() . B::foo();',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        public static function renamed(): string { return "a"; }
                    }

                    final class B extends A {
                        public static function renamed(): string { return "b" . parent::renamed(); }
                    }

                    echo A::renamed() . B::renamed();',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::renamed',
                ],
            ],
            'renameStaticMethodCalledOnAnObjectOrAsACallable' => [
                'input' => '<?php
                    class A {
                        public static function foo(): string { return "a"; }

                        public static function own(): Closure { return self::foo(...); }
                    }

                    final class B extends A {
                    }

                    /** @param class-string<A> $class */
                    function f(A $a, string $class): void {
                        echo $a::foo() . $class::foo() . (A::foo(...))() . (B::foo(...))() . ($a::foo(...))();
                    }',
                'output' => '<?php
                    class A {
                        public static function renamed(): string { return "a"; }

                        public static function own(): Closure { return self::renamed(...); }
                    }

                    final class B extends A {
                    }

                    /** @param class-string<A> $class */
                    function f(A $a, string $class): void {
                        echo $a::renamed() . $class::renamed() . (A::renamed(...))() . (B::renamed(...))() . ($a::renamed(...))();
                    }',
                'migrations' => [
                    'A::foo' => 'A::renamed',
                ],
            ],
            'renameInstanceMethodUsedAsACallable' => [
                'input' => '<?php
                    class A {
                        public function foo(): string { return "a"; }

                        public function own(): Closure { return $this->foo(...); }
                    }

                    final class B extends A {
                    }

                    function f(A $a, B $b): void {
                        echo $a->foo() . ($a->foo(...))() . ($b->foo(...))();
                    }',
                'output' => '<?php
                    class A {
                        public function renamed(): string { return "a"; }

                        public function own(): Closure { return $this->renamed(...); }
                    }

                    final class B extends A {
                    }

                    function f(A $a, B $b): void {
                        echo $a->renamed() . ($a->renamed(...))() . ($b->renamed(...))();
                    }',
                'migrations' => [
                    'A::foo' => 'A::renamed',
                ],
            ],
            'renameMethodThatAnInheritedMethodImplements' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        public function foo(): string;
                    }

                    class A {
                        public function foo(): string { return "a"; }
                    }

                    final class B extends A implements I {
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        public function renamed(): string;
                    }

                    class A {
                        public function renamed(): string { return "a"; }
                    }

                    final class B extends A implements I {
                    }',
                'migrations' => [
                    'Ns\I::foo' => 'Ns\I::renamed',
                ],
            ],
            'renamePrivateMethodWithoutTheMethodsOfItsName' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        private function foo(): string { return "a"; }

                        public function bar(): string { return $this->foo(); }
                    }

                    final class B extends A {
                        public function foo(): string { return "b"; }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        private function renamed(): string { return "a"; }

                        public function bar(): string { return $this->renamed(); }
                    }

                    final class B extends A {
                        public function foo(): string { return "b"; }
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::renamed',
                ],
            ],
            'renamePrivateMethodToTheNameOfAMethodOfTheChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        private function foo(): void {}
                    }

                    class B extends A {
                        public function bar(): void {}
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        private function bar(): void {}
                    }

                    class B extends A {
                        public function bar(): void {}
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::bar',
                ],
            ],
            'renameMethodThatATraitImplements' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        public function foo(): string;
                    }

                    trait T {
                        public function foo(): string { return "t"; }
                    }

                    final class A implements I {
                        use T;
                    }

                    function bar(I $i, A $a): string {
                        return $i->foo() . $a->foo();
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        public function renamed(): string;
                    }

                    trait T {
                        public function renamed(): string { return "t"; }
                    }

                    final class A implements I {
                        use T;
                    }

                    function bar(I $i, A $a): string {
                        return $i->renamed() . $a->renamed();
                    }',
                'migrations' => [
                    'Ns\I::foo' => 'Ns\I::renamed',
                ],
            ],
            'renameMethodsLeavesCallsByAVariableName' => [
                'input' => '<?php
                    namespace Ns;

                    final class A {
                        public function foo(): void {}

                        public function bar(): void {}

                        public static function sfoo(): void {}

                        public static function sbar(): void {}

                        public function run(): void {
                            $m = random_int(0, 1) ? "foo" : "bar";
                            $this->$m();
                            $this->foo();

                            $s = random_int(0, 1) ? "sfoo" : "sbar";
                            self::$s();
                            self::sfoo();
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    final class A {
                        public function baz(): void {}

                        public function bar(): void {}

                        public static function sbaz(): void {}

                        public static function sbar(): void {}

                        public function run(): void {
                            $m = random_int(0, 1) ? "foo" : "bar";
                            $this->$m();
                            $this->baz();

                            $s = random_int(0, 1) ? "sfoo" : "sbar";
                            self::$s();
                            self::sbaz();
                        }
                    }',
                'migrations' => [
                    'Ns\A::foo' => 'Ns\A::baz',
                    'Ns\A::sfoo' => 'Ns\A::sbaz',
                ],
            ],
        ];
    }
}

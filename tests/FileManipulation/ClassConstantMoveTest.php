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

final class ClassConstantMoveTest extends DeferredAnalyzerTestCase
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

        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->refactorCodeAfterCompletion($migrations);

        $this->analyzeFile($file_path, $context);

        $this->project_analyzer->prepareMigration();

        $codebase->analyzer->updateFile($file_path, false);

        $this->project_analyzer->migrateCode();

        $this->assertSame($output, $codebase->getFileContents($file_path));
    }


    /**
     * @return array<string,array{input:string,output:string,migrations:array<string, string>}>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'renameInterfaceConstant' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        const C = 5;
                    }

                    echo I::C;',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        const D = 5;
                    }

                    echo I::D;',
                'migrations' => [
                    'Ns\I::C' => 'Ns\I::D',
                ],
            ],
            'moveSimpleClassConstant' => [
                'input' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        const FOO = 15;
                        const FAA = self::FOO;
                    }

                    class B {
                        public static function bar() : void {
                            echo A::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {

                        const FAA = B::FOO_BAR;
                    }

                    class B {
                        public static function bar() : void {
                            echo B::FOO_BAR;
                        }

                        const FOO_BAR = 15;
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantOutOfAClassDeclaredOnOneLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { const FOO = 15; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  }
                    final class B {
const FOO_BAR = 15;
}',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantWithModifiersOutOfAClassWithOtherMembersOnTheSameLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { const X = 1; final public const FOO = 15; const Y = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A { const X = 1;  const Y = 2; }
                    final class B {
final public const FOO_BAR = 15;
}',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantWithADocblockOnItsLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { /** @var int */ const FOO = 15; const Y = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  const Y = 2; }
                    final class B {
/** @var int */ const FOO_BAR = 15;
}',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantWithATrailingComment' => [
                'input' => '<?php
                    namespace Ns;

                    final class A {
                        const FOO = 15; // the foo
                        const Y = 2;
                    }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {

                        const Y = 2;
                    }
                    final class B {
                        const FOO_BAR = 15; // the foo
}',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantWithAttributesOnItsLine' => [
                'input' => '<?php
                    namespace Ns;

                    final class A { #[\Deprecated] #[\Foo([1, 2])] public const FOO = 15; const Y = 2; }
                    final class B {}',
                'output' => '<?php
                    namespace Ns;

                    final class A {  const Y = 2; }
                    final class B {
#[\Deprecated] #[\Foo([1, 2])] public const FOO_BAR = 15;
}',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'moveClassConstantFetchedOnACallResultLeavesTheCall' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const FOO = 15;
                    }

                    class B {
                        public function get() : A {
                            return new A();
                        }

                        public function bar() : void {
                            echo $this->get()::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {

                    }

                    class B {
                        public function get() : A {
                            return new A();
                        }

                        public function bar() : void {
                            echo $this->get()::FOO;
                        }

                        const FOO_BAR = 15;
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'renameClassConstantFetchedOnACallResult' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const FOO = 15;

                        public function get() : A {
                            return new A();
                        }

                        public function bar() : void {
                            echo $this->get()::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const BAR = 15;

                        public function get() : A {
                            return new A();
                        }

                        public function bar() : void {
                            echo $this->get()::BAR;
                        }
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::BAR',
                ],
            ],
            'renameClassConstantFetchedThroughASubclass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const FOO = 15;
                    }

                    class B extends A {
                        public function bar() : void {
                            echo self::FOO . static::FOO . B::FOO;
                        }
                    }

                    class C extends A {
                        const FOO = 16;

                        public function bar() : void {
                            echo self::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const BAR = 15;
                    }

                    class B extends A {
                        public function bar() : void {
                            echo self::BAR . static::BAR . B::BAR;
                        }
                    }

                    class C extends A {
                        const BAR = 16;

                        public function bar() : void {
                            echo self::BAR;
                        }
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::BAR',
                ],
            ],
            'renameClassConstantOverriddenThroughInterfaces' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {
                        const FOO = 1;
                    }

                    interface J extends I {
                        const FOO = 2;
                    }

                    class A implements J {
                        const FOO = 3;
                    }

                    enum E: int implements I {
                        const FOO = 4;
                        case One = 1;
                    }

                    echo I::FOO . J::FOO . A::FOO . E::FOO;',
                'output' => '<?php
                    namespace Ns;

                    interface I {
                        const BAR = 1;
                    }

                    interface J extends I {
                        const BAR = 2;
                    }

                    class A implements J {
                        const BAR = 3;
                    }

                    enum E: int implements I {
                        const BAR = 4;
                        case One = 1;
                    }

                    echo I::BAR . J::BAR . A::BAR . E::BAR;',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::BAR',
                ],
            ],
            'renameClassConstantOverriddenInAnAnonymousClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const FOO = 1;
                    }

                    echo (new class extends A {
                        const FOO = 2;
                    })::FOO;',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        const BAR = 1;
                    }

                    echo (new class extends A {
                        const BAR = 2;
                    })::BAR;',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::BAR',
                ],
            ],
            'renamePrivateClassConstantLeavesTheOneOfTheChildClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        private const FOO = 1;

                        public function get(): int {
                            return self::FOO;
                        }
                    }

                    class B extends A {
                        const FOO = 2;

                        public function getOwn(): int {
                            return self::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {
                        private const BAR = 1;

                        public function get(): int {
                            return self::BAR;
                        }
                    }

                    class B extends A {
                        const FOO = 2;

                        public function getOwn(): int {
                            return self::FOO;
                        }
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::BAR',
                ],
            ],
            'moveClassConstantFetchedOnAnInstance' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const FOO = 15;
                    }

                    class B {
                        public static function bar(A $a) : void {
                            echo $a::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class A {

                    }

                    class B {
                        public static function bar(A $a) : void {
                            echo B::FOO_BAR;
                        }

                        const FOO_BAR = 15;
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\B::FOO_BAR',
                ],
            ],
            'renameSimpleClassConstant' => [
                'input' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        const FOO = 15;
                        const FAA = self::FOO;
                    }

                    class B {
                        public static function bar() : void {
                            echo A::FOO;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    use ArrayObject;

                    class A {
                        const FOO_BAR = 15;
                        const FAA = self::FOO_BAR;
                    }

                    class B {
                        public static function bar() : void {
                            echo A::FOO_BAR;
                        }
                    }',
                'migrations' => [
                    'Ns\A::FOO' => 'Ns\A::FOO_BAR',
                ],
            ],
        ];
    }
}

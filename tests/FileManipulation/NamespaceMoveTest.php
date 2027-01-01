<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Context;
use Psalm\Exception\RefactorException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function dirname;
use function str_contains;

use const DIRECTORY_SEPARATOR;

final class NamespaceMoveTest extends DeferredAnalyzerTestCase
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


    public function testAClassOutsideTheProjectIsNotMovedWithItsNamespace(): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $dependency_path = dirname(self::$src_dir_path) . DIRECTORY_SEPARATOR . 'dependency.php';
        $this->addFile($dependency_path, '<?php namespace Ns1; class Dependency {}');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php namespace Ns1; class A { public function f(Dependency $_): void {} }');
        $this->project_analyzer->refactorCodeAfterCompletion(['Ns1\*' => 'Ns2\*']);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(['ns1\a' => 'Ns2\A'], $this->project_analyzer->getCodebase()->classes_to_move);
    }

    public function testAnAnonymousClassIsNotMovedWithItsNamespace(): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php namespace Ns1; class A {} new class extends \ArrayObject {};');
        $this->project_analyzer->refactorCodeAfterCompletion(['Ns1\*' => 'Ns2\*']);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(['ns1\a' => 'Ns2\A'], $this->project_analyzer->getCodebase()->classes_to_move);
    }

    #[TestWith(['App\User\*'])]
    #[TestWith(['app\user\*'])]
    public function testAClassNamedLikeTheStartOfTheNamespaceIsNotMovedWithIt(string $source): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php namespace App { class User {} } namespace App\User { class Name {} class Mail {} }',
        );
        $this->project_analyzer->refactorCodeAfterCompletion([$source => 'App\Account\*']);

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['app\user\name' => 'App\Account\Name', 'app\user\mail' => 'App\Account\Mail'],
            $this->project_analyzer->getCodebase()->classes_to_move,
        );
    }

    public function testAClassOfAFileWithSeveralNamespacesIsNotMovedIntoTheGlobalNamespace(): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php namespace First; class B {} namespace Ns; class A {}');
        $this->project_analyzer->refactorCodeAfterCompletion(['Ns\A' => 'Foo']);

        $this->expectException(RefactorException::class);
        $this->expectExceptionMessage('Cannot rename Ns\A into the global namespace: its file declares several namespaces');

        $this->analyzeFile($file_path, new Context());
    }

    #[TestWith(['<?php namespace { class Br {} }'])]
    #[TestWith(['<?php namespace Foo { class Other {} } namespace { class Br {} }'])]
    public function testAClassOfABracedGlobalNamespaceIsNotMovedIntoANamespace(string $input): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $input);
        $this->project_analyzer->refactorCodeAfterCompletion(['Br' => 'Lib\Br']);

        $this->expectException(RefactorException::class);
        $this->expectExceptionMessage('Cannot rename Br into Lib\Br: it is in the global namespace');

        $this->analyzeFile($file_path, new Context());
    }

    #[TestWith(['Ns\Tr', 'Ns\Other'])]
    #[TestWith(['Ns\*', 'Lib\*'])]
    public function testATraitIsNotRenamed(string $source, string $destination): void
    {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php namespace Ns; trait Tr {} class A { use Tr; }');
        $this->project_analyzer->refactorCodeAfterCompletion([$source => $destination]);

        $this->expectException(RefactorException::class);
        $this->expectExceptionMessage('only classes, interfaces and enums can be renamed');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string,array{input:string,output:string,migrations:array<string, string>}>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'moveClassesIntoNamespace' => [
                'input' => '<?php
                    namespace Foo {
                        class A {
                            /** @var ?B */
                            public $x = null;
                            /** @var ?A */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;
                        }
                    }

                    namespace Foo {
                        class B {
                            /** @var ?A */
                            public $x = null;
                            /** @var ?B */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;
                        }
                    }

                    namespace Bar {
                        use Foo\A;
                        use Foo\B;

                        class C {
                            /** @var ?A */
                            public $x = null;
                            /** @var ?B */
                            public $y = null;
                            /** @var null|A|B */
                            public $z = null;
                        }
                    }',
                'output' => '<?php
                    namespace Bar\Baz {
                        class A {
                            /** @var B|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var B|\Foo\C|null|self */
                            public $z = null;
                        }
                    }

                    namespace Bar\Baz {
                        class B {
                            /** @var A|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var A|\Foo\C|null|self */
                            public $z = null;
                        }
                    }

                    namespace Bar {
                        use Bar\Baz\A;
                        use Bar\Baz\B;

                        class C {
                            /** @var A|null */
                            public $x = null;
                            /** @var B|null */
                            public $y = null;
                            /** @var A|B|null */
                            public $z = null;
                        }
                    }',
                'migrations' => [
                    'Foo\*' => 'Bar\Baz\*',
                ],
            ],
            'moveClassLikesIntoNamespace' => [
                'input' => '<?php
                    namespace Foo {
                        interface HasId {}
                    }

                    namespace Foo {
                        enum Suit implements HasId {
                            case Hearts;
                        }
                    }

                    namespace Foo {
                        /**
                         * @mixin Other
                         * @see Suit::Hearts
                         */
                        final class Card implements HasId {
                            public Suit $suit = Suit::Hearts;
                        }
                    }

                    namespace Foo {
                        class Other {}
                    }

                    namespace App {
                        use Foo\Card;
                        use Foo\HasId;

                        /** @mixin Card */
                        class C {
                            public function get(HasId $id): \Foo\Suit {
                                return \Foo\Suit::Hearts;
                            }
                        }
                    }',
                'output' => '<?php
                    namespace Bar\Baz {
                        interface HasId {}
                    }

                    namespace Bar\Baz {
                        enum Suit implements HasId {
                            case Hearts;
                        }
                    }

                    namespace Bar\Baz {
                        /**
                         * @mixin Other
                         * @see Suit::Hearts
                         */
                        final class Card implements HasId {
                            public Suit $suit = Suit::Hearts;
                        }
                    }

                    namespace Bar\Baz {
                        class Other {}
                    }

                    namespace App {
                        use Bar\Baz\Card;
                        use Bar\Baz\HasId;

                        /** @mixin Card */
                        class C {
                            public function get(HasId $id): \Bar\Baz\Suit {
                                return \Bar\Baz\Suit::Hearts;
                            }
                        }
                    }',
                'migrations' => [
                    'Foo\*' => 'Bar\Baz\*',
                ],
            ],
            'moveClassIntoGlobalNamespace' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public static function foo(): void {}
                    }',
                'output' => '<?php
                    

                    class Foo {
                        public static function foo(): void {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Foo',
                ],
            ],
            'moveClassIntoGlobalNamespaceWithACommentBeforeTheSemicolon' => [
                'input' => '<?php
                    namespace Ns /* namespace */;

                    class A {}',
                'output' => '<?php
                    

                    class Foo {}',
                'migrations' => [
                    'Ns\A' => 'Foo',
                ],
            ],
            'moveClassIntoGlobalNamespaceFromBracedNamespace' => [
                'input' => '<?php
                    namespace Ns {
                        class A {}
                    }',
                'output' => '<?php
                    namespace  {
                        class Foo {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Foo',
                ],
            ],
        ];
    }
}

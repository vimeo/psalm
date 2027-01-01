<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use Psalm\CodeLocation\Raw;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Exception\UnpopulatedClasslikeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Issue\InvalidReturnStatement;
use Psalm\Issue\InvalidReturnType;
use Psalm\Issue\MissingDependency;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterClassLikeExistenceCheckInterface;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeExistenceCheckEvent;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\AttributeArg;
use Psalm\Type;

use function array_keys;
use function array_map;
use function array_values;
use function debug_zval_dump;
use function getcwd;
use function ob_get_clean;
use function ob_start;
use function preg_match;

use const DIRECTORY_SEPARATOR;

final class CodebaseTest extends TestCase
{
    private Codebase $codebase;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->codebase = $this->project_analyzer->getCodebase();
        // as in an analysis by Psalm
        $this->codebase->populator->may_share_equal_values = true;
    }

    #[DataProvider('typeContainments')]
    #[Test]
    public function isTypeContainedByType(string $input, string $container, bool $expected): void
    {
        $input = Type::parseString($input);
        $container = Type::parseString($container);

        $this->assertSame(
            $expected,
            $this->codebase->isTypeContainedByType($input, $container),
            'Expected ' . $input->getId() . ($expected ? ' ' : ' not ')
            . 'to be contained in ' . $container->getId(),
        );
    }

    /**
     * @return iterable<int,array{string,string,bool}>
     * @psalm-pure
     */
    public static function typeContainments(): iterable
    {
        yield ['int', 'int|string', true];
        yield ['int|string', 'int', false];

        // This fails with 'could not get class storage' :(

        // yield ['RuntimeException', 'Exception', true];
        // yield ['Exception', 'RuntimeException', false];
    }

    #[DataProvider('typeIntersections')]
    #[Test]
    public function canTypeBeContainedByType(string $input, string $container, bool $expected): void
    {
        $input = Type::parseString($input);
        $container = Type::parseString($container);

        $this->assertSame(
            $expected,
            $this->codebase->canTypeBeContainedByType($input, $container),
            'Expected ' . $input->getId() . ($expected ? ' ' : ' not ')
            . 'to be contained in ' . $container->getId(),
        );
    }

    /**
     * @return iterable<int,array{string,string,bool}>
     * @psalm-pure
     */
    public static function typeIntersections(): iterable
    {
        yield ['int', 'int|string', true];
        yield ['int|string', 'int', true];
        yield ['int|string', 'string|float', true];
        yield ['int', 'string', false];
        yield ['int|string', 'array|float', false];
    }

    /**
     * @param array{string,string} $expected
     */
    #[DataProvider('iterableParams')]
    #[Test]
    public function getKeyValueParamsForTraversableObject(string $input, array $expected): void
    {
        [$input] = array_values(Type::parseString($input)->getAtomicTypes());

        $expected_key_type = Type::parseString($expected[0]);
        $expected_value_type = Type::parseString($expected[1]);

        $actual = $this->codebase->getKeyValueParamsForTraversableObject($input);

        $this->assertTrue(
            $expected_key_type->equals($actual[0]),
            'Expected ' . $input->getId() . ' to have ' . (string) $expected_key_type
            . ' but got ' . $actual[0]->getId(),
        );

        $this->assertTrue(
            $expected_value_type->equals($actual[1]),
            'Expected ' . $input->getId() . ' to have ' . (string) $expected_value_type
            . ' but got ' . $actual[1]->getId(),
        );
    }

    /**
     * @return iterable<int,array{string,array{string,string}}>
     * @psalm-pure
     */
    public static function iterableParams(): iterable
    {
        yield ['iterable<int,string>', ['int', 'string']];
        yield ['iterable<int|string,bool|float>', ['int|string', 'bool|float']];
    }

    #[Test]
    public function dependentClasslikesIncludeTransitiveDependents(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                interface I {}
                interface J {}
                class A implements I, J {}
                class B extends A {}
                class C extends A {}
                class D extends B {}
                class E extends C {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        $ns = 'psalm\\currenttest\\';
        $provider = $this->codebase->classlike_storage_provider;

        self::assertSame(
            [$ns . 'b', $ns . 'c', $ns . 'd', $ns . 'e'],
            array_keys($provider->get($ns . 'a')->dependent_classlikes),
        );
        self::assertSame(
            [$ns . 'a', $ns . 'b', $ns . 'c', $ns . 'd', $ns . 'e'],
            array_keys($provider->get($ns . 'i')->dependent_classlikes),
        );
        self::assertSame(
            [$ns . 'a', $ns . 'b', $ns . 'c', $ns . 'd', $ns . 'e'],
            array_keys($provider->get($ns . 'j')->dependent_classlikes),
        );
        self::assertSame([$ns . 'd'], array_keys($provider->get($ns . 'b')->dependent_classlikes));
    }

    #[Test]
    public function dependentClasslikesIncludeTransitiveDependentsScannedLater(): void
    {
        $this->addFile('first.php', '<?php namespace Psalm\CurrentTest; class A {} class B extends A {}');
        $this->codebase->scanFiles();

        $this->addFile(
            'second.php',
            '<?php namespace Psalm\CurrentTest; class C extends B {} class D extends C {}',
        );
        $this->codebase->scanFiles();

        $ns = 'psalm\\currenttest\\';
        $provider = $this->codebase->classlike_storage_provider;

        self::assertSame(
            [$ns . 'b', $ns . 'c', $ns . 'd'],
            array_keys($provider->get($ns . 'a')->dependent_classlikes),
        );
    }

    #[Test]
    public function dependentClasslikesIncludeTheClassesWhoseParentIsScannedLater(): void
    {
        $this->addFile('first.php', '<?php namespace Psalm\CurrentTest; class A {} class C extends B {}');
        $this->codebase->scanFiles();

        $this->addFile('second.php', '<?php namespace Psalm\CurrentTest; class B extends A {}');
        $this->codebase->scanFiles();

        $ns = 'psalm\\currenttest\\';
        $dependents = $this->codebase->classlike_storage_provider->get($ns . 'a')->dependent_classlikes;

        self::assertArrayHasKey($ns . 'b', $dependents);
        self::assertArrayHasKey($ns . 'c', $dependents);
    }

    #[Test]
    public function dependentClasslikesOnlyIncludeDirectDependentsWithoutTaintAnalysis(): void
    {
        $this->codebase->config->run_taint_analysis = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                class A {}
                class B extends A {}
                class C extends B {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        $ns = 'psalm\\currenttest\\';
        $provider = $this->codebase->classlike_storage_provider;

        self::assertSame([$ns . 'b'], array_keys($provider->get($ns . 'a')->dependent_classlikes));
    }

    #[Test]
    public function dependentClasslikesIncludeTransitiveDependentsWhenTaintsAreTrackedWithoutTheConfig(): void
    {
        $this->codebase->config->run_taint_analysis = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                class A {}
                class B extends A {}
                class C extends B {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context, true, true);

        $ns = 'psalm\\currenttest\\';

        self::assertSame(
            [$ns . 'b', $ns . 'c'],
            array_keys($this->codebase->classlike_storage_provider->get($ns . 'a')->dependent_classlikes),
        );
    }

    #[Test]
    public function dependentClasslikesIncludeTransitiveDependentsForAServerThatMayTrackTaintsLater(): void
    {
        $this->codebase->config->run_taint_analysis = false;
        $this->codebase->record_string_starts = true;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                class A {}
                class B extends A {}
                class C extends B {}
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        $ns = 'psalm\\currenttest\\';

        self::assertSame(
            [$ns . 'b', $ns . 'c'],
            array_keys($this->codebase->classlike_storage_provider->get($ns . 'a')->dependent_classlikes),
        );
    }

    #[Test]
    public function equalDeclaredTypesShareOneInstance(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                class A {
                    public string $p = "";
                    public function f(string $a, int $i = 0): string { return $a; }
                    public function o(A $x): void {}
                }
                class B {
                    public string $q = "";
                    public function g(string $b, int $j = 0): string { return $b; }
                    /** @param string $c */
                    public function h($c): void {}
                    public function o(A $x): void {}
                }
                function k(string $d): string { return $d; }
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        $ns = 'psalm\\currenttest\\';
        $provider = $this->codebase->classlike_storage_provider;
        $f = $provider->get($ns . 'a')->methods['f'];
        $g = $provider->get($ns . 'b')->methods['g'];
        $k = $this->codebase->file_storage_provider->get('somefile.php')->functions[$ns . 'k'];

        self::assertSame($f->params[0]->type, $g->params[0]->type);
        self::assertSame($f->params[0]->signature_type, $g->params[0]->signature_type);
        self::assertSame($f->params[1]->default_type, $g->params[1]->default_type);
        self::assertSame($f->return_type, $g->return_type);
        self::assertSame($f->signature_return_type, $g->signature_return_type);
        self::assertSame($f->params[0]->type, $k->params[0]->type);
        self::assertSame(
            $provider->get($ns . 'a')->properties['p']->type,
            $provider->get($ns . 'b')->properties['q']->type,
        );
        // a docblock `string` is not the native one
        self::assertNotSame($f->params[0]->type, $provider->get($ns . 'b')->methods['h']->params[0]->type);
        // a class name is checked at each place
        self::assertNotSame(
            $provider->get($ns . 'a')->methods['o']->params[0]->type,
            $provider->get($ns . 'b')->methods['o']->params[0]->type,
        );
    }

    #[Test]
    public function theMainProcessSharesNoEqualTypesWithSeveralThreads(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class A {
                    public function f(string $a): void {}
                    public function g(string $b): void {}
                }
            ',
        );
        $this->codebase->scanner->addFileToDeepScan('somefile.php');

        // too few files to fork a worker
        $this->codebase->scanFiles(2);

        $methods = $this->codebase->classlike_storage_provider->get('a')->methods;

        self::assertEquals($methods['f']->params[0]->type, $methods['g']->params[0]->type);
        self::assertNotSame($methods['f']->params[0]->type, $methods['g']->params[0]->type);
    }

    #[Test]
    public function attributeArgTypeResolvesConstants(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;

                #[Attr(
                    "literal",
                    Names::METHOD,
                    ChildNames::METHOD,
                    [Names::class, Names::METHOD],
                    PHP_VERSION_ID > 80500 ? Names::METHOD : Names::NUMBER,
                    Names::CIRCULAR,
                    Names::MISSING,
                    Missing::METHOD,
                    name: self::OWN,
                )]
                class A {
                    const OWN = Names::NUMBER;
                }

                class Names {
                    const METHOD = "format";
                    const NUMBER = 1 + 1;
                    const CIRCULAR = self::CIRCULAR;
                }

                class ChildNames extends Names {}

                #[\Attribute]
                class Attr {}
            ',
        );
        $this->codebase->scanner->addFileToDeepScan('somefile.php');
        $this->codebase->scanFiles();

        $args = $this->codebase->classlike_storage_provider->get('psalm\\currenttest\\a')->attributes[0]->args;

        self::assertSame(
            [
                "'literal'",
                "'format'",
                "'format'",
                "list{Psalm\\CurrentTest\\Names::class, 'format'}",
                "'format'|2",
                'mixed',
                'mixed',
                'mixed',
                '2',
            ],
            array_map(fn(AttributeArg $arg): string => $this->codebase->getAttributeArgType($arg)->getId(), $args),
        );
        self::assertSame('name', $args[8]->name);
    }

    #[Test]
    public function equalIdTablesShareOneArray(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                interface I {
                    public function m(): void;
                }
                interface J {
                    public function n(): void;
                }
                class P {
                    public int $x = 0;
                    public int $y = 0;
                }
                class A extends P implements I {
                    public int $x = 1;
                    public function m(): void {}
                }
                class P2 extends P {
                    public int $w = 0;
                }
                class B extends P2 implements I, J {
                    public int $x = 2;
                    public function m(): void {}
                    public function n(): void {}
                }
                class D extends P implements I {
                    public function m(): void {}
                }
                class E extends D {
                    public function m(): void {}
                }
                class Q {
                    public int $x = 0;
                }
                class C extends Q implements \Countable {
                    public int $x = 1;
                    public function count(): int { return 0; }
                }
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        $provider = $this->codebase->classlike_storage_provider;
        $a = $provider->get('Psalm\CurrentTest\A');
        $c = $provider->get('Psalm\CurrentTest\C');

        // A and D override the same methods, E overrides another one of the same name
        self::assertGreaterThan(self::refcount($c->overridden_method_ids), self::refcount($a->overridden_method_ids));
        self::assertSame(['Psalm\CurrentTest\I'], array_keys($a->overridden_method_ids['m']));
        self::assertSame(
            ['Psalm\CurrentTest\D', 'Psalm\CurrentTest\I'],
            array_keys($provider->get('Psalm\CurrentTest\E')->overridden_method_ids['m']),
        );
        // A shares its tables of overridden members with B, its other tables with D; C's are its own
        self::assertGreaterThan(
            self::refcount($c->overridden_method_ids['count']),
            self::refcount($a->overridden_method_ids['m']),
        );
        self::assertGreaterThan(
            self::refcount($c->overridden_property_ids['x']),
            self::refcount($a->overridden_property_ids['x']),
        );
        self::assertGreaterThan(self::refcount($c->class_implements), self::refcount($a->class_implements));
        self::assertGreaterThan(self::refcount($c->parent_classes), self::refcount($a->parent_classes));
    }

    private static function refcount(array $table): int
    {
        ob_start();
        debug_zval_dump($table);

        return preg_match('/^array\(\d+\) (?:packed )?refcount\((\d+)\)/', (string) ob_get_clean(), $matches) === 1
            ? (int) $matches[1]
            : 0;
    }
    #[Test]
    public function aSharedTypeIsCheckedAgainWhereAnIssueWasSuppressed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {
                    /**
                     * @param Missing $a
                     * @psalm-suppress UndefinedDocblockClass
                     */
                    public function f($a): void {}
                }
                class B {
                    /** @param Missing $b */
                    public function g($b): void {}
                }
                /** @param Missing $c */
                function k($c): void {}
            ',
        );

        $this->analyzeFile($file_path, new Context);

        self::assertEqualsCanonicalizing(
            [['UndefinedDocblockClass', 10], ['UndefinedDocblockClass', 13]],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    #[Test]
    public function aSharedDeprecatedClassIsReportedOutsideTheClassItself(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @deprecated */
                class Foo {
                    public function f(Foo $x): void {}
                }
                class Bar {
                    public function g(Foo $x): void {}
                }
            ',
        );

        $this->analyzeFile($file_path, new Context);

        self::assertSame(
            [['DeprecatedClass', 7]],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    #[Test]
    public function aSharedClassNameIsCheckedAgainstTheUseImportsOfEachPlace(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Ns {
                    class Bar {}
                }
                namespace Other {
                    use Ns\bar;
                    function f(bar $x): void {}
                }
                namespace Ns {
                    function g(bar $x): void {}
                }
            ',
        );

        $this->analyzeFile($file_path, new Context);

        self::assertEqualsCanonicalizing(
            [['InvalidClass', 6], ['InvalidClass', 10]],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    #[Test]
    public function aSharedClassNameIsReportedToPluginsAtEachPlace(): void
    {
        $hook = new class implements AfterClassLikeExistenceCheckInterface {
            /** @var list<int> */
            public static array $lines = [];

            #[Override]
            public static function afterClassLikeExistenceCheck(AfterClassLikeExistenceCheckEvent $event): void
            {
                self::$lines[] = $event->getCodeLocation()->getLineNumber();
            }
        };
        (new PluginRegistrationSocket($this->codebase->config, $this->codebase))
            ->registerHooksFromClass($hook::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {}
                class A {
                    public function f(Foo $x): void {}
                }
                class B {
                    public function g(Foo $x): void {}
                }
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        self::assertEqualsCanonicalizing([4, 7], $hook::$lines);
    }

    #[Test]
    public function aSharedTemplateIsCheckedInEachPosition(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template-covariant T */
                interface A {
                    /** @return T */
                    public function a();

                    /** @param T $x */
                    public function b($x): void;
                }
            ',
        );

        $this->analyzeFile($file_path, new Context);

        $methods = $this->codebase->classlike_storage_provider->get('a')->methods;

        self::assertSame($methods['a']->return_type, $methods['b']->params[0]->type);
        self::assertSame(
            [['InvalidTemplateParam', 7]],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    #[Test]
    public function stubOfAPopulatedClassIsInheritedByItsIndirectDescendantsWithoutTaintAnalysis(): void
    {
        $this->codebase->config->run_taint_analysis = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                class A {}
                class B extends A {}
                class C extends B {}
            ',
        );
        $this->addStubFile(
            'stub.phpstub',
            '<?php
                namespace Psalm\CurrentTest;
                class A {
                    public function fromStub(): string {}
                }
            ',
        );

        $this->analyzeFile('somefile.php', new Context);

        self::assertTrue(
            $this->codebase->methodExists('Psalm\CurrentTest\C::fromStub'),
        );
    }

    #[Test]
    public function customMetadataIsPersisted(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                abstract class A {}
                interface I {}
                class C extends A implements I
                {
                    /** @var string */
                    private $prop = "";

                    /**
                     * @psalm-mutation-free
                     *  
                     * @return void
                     */
                    public function m(int $_i = 1) {}
                }
            ',
        );
        $hook = new class implements AfterClassLikeVisitInterface {
            /**
             * @return void
             * @phpcsSuppress SlevomatCodingStandard.TypeHints.ReturnTypeHint
             */
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event)
            {
                $stmt = $event->getStmt();
                $storage = $event->getStorage();
                $codebase = $event->getCodebase();
                if ($storage->name === 'Psalm\\CurrentTest\\C' && $stmt instanceof Class_) {
                    $storage->custom_metadata['fqcn'] = (string)($stmt->getAttribute('namespacedName') ?? $stmt->name);
                    $storage->custom_metadata['extends'] = $stmt->extends instanceof Name
                        ? (string)$stmt->extends->getAttribute('resolvedName')
                        : '';
                    $storage->custom_metadata['implements'] = array_map(
                        static fn(Name $aspect): string => (string)$aspect->getAttribute('resolvedName'),
                        $stmt->implements,
                    );
                    $storage->custom_metadata['a'] = 'b';
                    $storage->methods['m']->custom_metadata['c'] = 'd';
                    $storage->properties['prop']->custom_metadata['e'] = 'f';
                    $storage->methods['m']->params[0]->custom_metadata['g'] = 'h';
                    $codebase->file_storage_provider->get('somefile.php')->custom_metadata['i'] = 'j';
                }
            }
        };
        (new PluginRegistrationSocket($this->codebase->config, $this->codebase))
            ->registerHooksFromClass($hook::class);
        $this->codebase->classlike_storage_provider->cache = new ClassLikeStorageCacheProvider($this->codebase->config, '', CacheMode::Memory);

        $this->analyzeFile('somefile.php', new Context);

        $fixtureNamespace = 'Psalm\\CurrentTest\\';
        // drops the storages from memory only, the cache has to still hold them
        ClassLikeStorageProvider::deleteAll();
        $this->codebase->exhumeClassLikeStorage($fixtureNamespace . 'C', 'somefile.php');

        $class_storage = $this->codebase->classlike_storage_provider->get($fixtureNamespace . 'C');
        $file_storage = $this->codebase->file_storage_provider->get('somefile.php');

        self::assertSame($fixtureNamespace . 'C', $class_storage->custom_metadata['fqcn']);
        self::assertSame($fixtureNamespace . 'A', $class_storage->custom_metadata['extends']);
        self::assertSame([$fixtureNamespace . 'I'], $class_storage->custom_metadata['implements']);
        self::assertSame('b', $class_storage->custom_metadata['a']);
        self::assertSame('d', $class_storage->methods['m']->custom_metadata['c']);
        self::assertSame('f', $class_storage->properties['prop']->custom_metadata['e']);
        self::assertSame('h', $class_storage->methods['m']->params[0]->custom_metadata['g']);
        self::assertSame('j', $file_storage->custom_metadata['i']);
    }

    /**
     * @param class-string<FunctionLike> $function_like_class
     */
    #[DataProvider('functionLikesWithSignatureTypes')]
    #[Test]
    public function signatureTypesOfFunctionLikesAreNameResolved(string $function_like_class): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;

                use Some\Vendor\Param;
                use Some\Vendor\Result;

                function f(Param $p): Result { return new Result(); }
                $c = function (Param $p): Result { return new Result(); };
                $a = fn (Param $p): Result => new Result();',
        );

        $statements = $this->codebase->getStatementsForFile('somefile.php');

        $function_like = (new NodeFinder())->findFirstInstanceOf($statements, $function_like_class);

        self::assertInstanceOf($function_like_class, $function_like);

        $param_type = $function_like->getParams()[0]->type;
        $return_type = $function_like->getReturnType();

        self::assertInstanceOf(Name::class, $param_type);
        self::assertInstanceOf(Name::class, $return_type);
        self::assertSame('Some\\Vendor\\Param', $param_type->getAttribute('resolvedName'));
        self::assertSame('Some\\Vendor\\Result', $return_type->getAttribute('resolvedName'));
    }

    /**
     * @return iterable<string, array{class-string<FunctionLike>}>
     * @psalm-pure
     */
    public static function functionLikesWithSignatureTypes(): iterable
    {
        yield 'function' => [Function_::class];
        yield 'closure' => [Closure::class];
        yield 'arrow function' => [ArrowFunction::class];
    }

    /**
     * @param class-string<FunctionLike> $function_like_class
     * @param positive-int $name_count
     */
    #[DataProvider('functionLikesWithCompositeSignatureTypes')]
    #[Test]
    public function compositeSignatureTypesOfFunctionLikesAreNameResolved(
        string $function_like_class,
        int $name_count,
    ): void {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;

                use Some\Vendor\Param;
                use Some\Vendor\Result;

                function f(Param|Result $p): (Param&Result)|Result { return $p; }
                $c = function (Param&Result $p): Param|Result { return $p; };
                $a = fn (Param|Result $p): (Param&Result)|Result => $p;
                final class C { public function m(Param&Result $p): Param|Result { return $p; } }',
        );

        $statements = $this->codebase->getStatementsForFile('somefile.php');

        $function_like = (new NodeFinder())->findFirstInstanceOf($statements, $function_like_class);

        self::assertInstanceOf($function_like_class, $function_like);

        $param_type = $function_like->getParams()[0]->type;
        $return_type = $function_like->getReturnType();

        self::assertNotNull($param_type);
        self::assertNotNull($return_type);

        $names = (new NodeFinder())->findInstanceOf([$param_type, $return_type], Name::class);

        self::assertCount($name_count, $names);

        foreach ($names as $name) {
            self::assertContains(
                $name->getAttribute('resolvedName'),
                ['Some\\Vendor\\Param', 'Some\\Vendor\\Result'],
                $name->toString(),
            );
        }
    }

    /**
     * @return iterable<string, array{class-string<FunctionLike>, positive-int}>
     * @psalm-pure
     */
    public static function functionLikesWithCompositeSignatureTypes(): iterable
    {
        yield 'function' => [Function_::class, 5];
        yield 'closure' => [Closure::class, 4];
        yield 'arrow function' => [ArrowFunction::class, 5];
        yield 'method' => [ClassMethod::class, 4];
    }

    /**
     * @param array<int, string> $arg_types
     */
    #[DataProvider('receiverTaintPaths')]
    #[Test]
    public function getReceiverTaintPath(string $method_id, array $arg_types, ?string $expected): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;

                /**
                 * @extends \ArrayObject<string, string>
                 * @psalm-capabilities read-props|write-this-props
                 */
                class Items extends \ArrayObject {}

                /** @psalm-capabilities read-props|write-this-props */
                class MoreItems extends Items {}',
        );

        $this->analyzeFile('somefile.php', new Context);

        self::assertSame(
            $expected,
            $this->codebase->getReceiverTaintPath($method_id, array_map(Type::parseString(...), $arg_types)),
        );
    }

    /**
     * @return iterable<string, array{string, array<int, string>, ?string}>
     * @psalm-pure
     */
    public static function receiverTaintPaths(): iterable
    {
        yield 'whole object' => ['ArrayObject::getArrayCopy', [], '='];
        yield 'element' => ['ArrayIterator::current', [], 'arrayvalue-fetch'];
        yield 'key' => ['ArrayIterator::key', [], 'arraykey-fetch'];
        yield 'element of an unknown key' => ['ArrayObject::offsetGet', ['string'], 'arrayvalue-fetch'];
        yield 'element of a literal string key' => [
            'ArrayObject::offsetGet',
            ["'a'"],
            "arrayvalue-fetch-'a'",
        ];
        yield 'element of a literal int key' => [
            'ArrayObject::offsetGet',
            ['1'],
            "arrayvalue-fetch-'1'",
        ];
        yield 'literal argument that is not a key' => [
            'ArrayIterator::current',
            ["'a'"],
            'arrayvalue-fetch',
        ];
        yield 'method of a parent class' => ['Psalm\\CurrentTest\\Items::getArrayCopy', [], '='];
        yield 'method of a grandparent class' => [
            'Psalm\\CurrentTest\\MoreItems::offsetGet',
            ["'a'"],
            "arrayvalue-fetch-'a'",
        ];
        yield 'method keeping its arguments' => ['ArrayObject::offsetSet', [], null];
        yield 'method giving back nothing' => ['ArrayObject::count', [], null];
        yield 'method of a class with no paths' => ['Psalm\\CurrentTest\\Items::undefined', [], null];
        yield 'yielded value' => ['Generator::current', [], 'arrayvalue-fetch'];
        yield 'yielded value after a send' => ['Generator::send', ["'a'"], 'arrayvalue-fetch'];
        yield 'yielded key' => ['Generator::key', [], 'arraykey-fetch'];
        yield 'returned value' => ['Generator::getReturn', [], 'return'];
        yield 'generator method giving back nothing' => ['Generator::rewind', [], null];
    }

    #[Test]
    public function classExtendsRejectsUnpopulatedClasslikes(): void
    {
        $this->codebase->classlike_storage_provider->create('A');
        $this->codebase->classlike_storage_provider->create('B');

        $this->expectException(UnpopulatedClasslikeException::class);

        $this->codebase->classExtends('A', 'B');
    }

    #[Test]
    public function addingCodeIssueIsIntercepted(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;
                /** @psalm-pure */
                function invalidReturnType(int $value): string
                {
                    return $value;
                }
                echo invalidReturnType(123);
            ',
        );

        $eventHandler = new class implements BeforeAddIssueInterface
        {
            /**
             * @psalm-mutation-free
             */
            #[Override]
            public static function beforeAddIssue(BeforeAddIssueEvent $event): ?bool
            {
                $issue = $event->getIssue();
                if ($issue->code_location->file_path !== 'somefile.php') {
                    return null;
                }
                if ($issue instanceof InvalidReturnStatement && $event->isFixable() === false) {
                    return false;
                }

                if ($issue instanceof InvalidReturnType && $event->isFixable() === true) {
                    return false;
                }
                return null;
            }
        };

        (new PluginRegistrationSocket($this->codebase->config, $this->codebase))
            ->registerHooksFromClass($eventHandler::class);

        $this->analyzeFile('somefile.php', new Context);
        self::assertSame(0, IssueBuffer::getErrorCount());
    }
    #[Test]
    public function acceptsOrRecordsIsFalseForASuppressedIssueWhenAnotherIsRecorded(): void
    {
        $eventHandler = new class implements BeforeAddIssueInterface
        {
            #[Override]
            public static function beforeAddIssue(BeforeAddIssueEvent $event): ?bool
            {
                $issue = $event->getIssue();

                if ($issue instanceof MissingDependency) {
                    IssueBuffer::accepts(new InvalidReturnType('another issue', $issue->code_location));
                }

                return null;
            }
        };

        (new PluginRegistrationSocket($this->codebase->config, $this->codebase))
            ->registerHooksFromClass($eventHandler::class);

        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php');
        $this->codebase->addFilesToAnalyze([$file_path => $file_path]);
        $location = new Raw('<?php', $file_path, 'somefile.php', 0, 5);

        IssueBuffer::startRecording();

        try {
            self::assertFalse(IssueBuffer::acceptsOrRecords(
                new MissingDependency('suppressed', $location, 'Foo'),
                ['MissingDependency'],
            ));
            self::assertTrue(IssueBuffer::acceptsOrRecords(new MissingDependency('recorded', $location, 'Foo')));
        } finally {
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
        }
    }

    #[Test]
    public function addingCodeIssueIsMarkedAsRedundant(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnusedPsalmSuppress');

        $this->addFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            '<?php
                namespace Psalm\CurrentTest;

                /**
                 * @psalm-suppress InvalidReturnType
                 * @psalm-pure
                 */
                function invalidReturnType(int $value): string
                {
                    /** @psalm-suppress InvalidReturnStatement */
                    return $value;
                }
                echo invalidReturnType(123);
            ',
        );
        $eventHandler = new class implements BeforeAddIssueInterface
        {
            #[Override]
            public static function beforeAddIssue(BeforeAddIssueEvent $event): ?bool
            {
                $issue = $event->getIssue();
                if ($issue->code_location->file_path !== (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php') {
                    return null;
                }
                if ($issue instanceof InvalidReturnStatement && $event->isFixable() === false) {
                    return false;
                }

                if ($issue instanceof InvalidReturnType && $event->isFixable() === true) {
                    return false;
                }
                return null;
            }
        };

        (new PluginRegistrationSocket($this->codebase->config, $this->codebase))
            ->registerHooksFromClass($eventHandler::class);

        $this->analyzeFile(
            (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php',
            new Context,
        );
    }
}

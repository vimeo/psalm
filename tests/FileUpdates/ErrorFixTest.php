<?php

declare(strict_types=1);

namespace Psalm\Tests\FileUpdates;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function array_column;
use function array_keys;
use function count;
use function getcwd;
use function str_repeat;
use function str_replace;

use const DIRECTORY_SEPARATOR;

final class ErrorFixTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();
        $config->throw_exception = false;

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            null,
            null,
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
        );
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
    }

    /**
     * @param array<int, array<string, string>> $files
     * @param array<int, int> $error_counts
     * @param array<string, string> $ignored_issues
     */
    #[DataProvider('providerTestErrorFix')]
    public function testErrorFix(
        array $files,
        array $error_counts,
        array $ignored_issues = [],
        string $php_version = '7.4',
    ): void {
        $this->project_analyzer->setPhpVersion($php_version, 'tests');
        $this->project_analyzer->getCodebase()->diff_methods = true;

        $codebase = $this->project_analyzer->getCodebase();

        $config = $codebase->config;

        foreach ($ignored_issues as $error_type => $error_level) {
            $config->setCustomErrorLevel($error_type, $error_level);
        }

        $analyzed_files = [];

        for ($i = 0; $i < count($files); ++$i) {
            $batch = $files[$i];

            foreach ($batch as $file_path => $contents) {
                $this->file_provider->registerFile($file_path, $contents);

                if (!isset($analyzed_files[$file_path])) {
                    $codebase->addFilesToAnalyze([$file_path => $file_path]);
                    $analyzed_files[$file_path] = true;
                }
            }

            if ($i === 0) {
                $codebase->scanFiles();
            } else {
                $codebase->reloadFiles($this->project_analyzer, array_keys($batch));
            }

            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

            $expected_count = 0;

            $data = IssueBuffer::clear();

            foreach ($data as $file_issues) {
                $expected_count += count($file_issues);
            }

            $this->assertSame($error_counts[$i], $expected_count);
        }
    }

    public function testUpdatingAFileKeepsTheGlobalConstantAStubDeclaresToo(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $polyfill = '<?php
            if (!defined("APP_MODE")) {
                define("APP_MODE", "dev");
            }';

        $this->addStubFile($src . 'constants.phpstub', '<?php const APP_MODE = "prod";');
        $this->file_provider->registerFile($src . 'A.php', $polyfill);
        $this->file_provider->registerFile($src . 'B.php', '<?php echo APP_MODE;');

        $codebase->addFilesToAnalyze([$src . 'A.php' => $src . 'A.php', $src . 'B.php' => $src . 'B.php']);
        $codebase->scanFiles();
        $codebase->config->visitStubFiles($codebase);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'A.php', $polyfill . ' // changed');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php']);
        $codebase->addFilesToAnalyze([$src . 'B.php' => $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame([], IssueBuffer::clear());
    }

    public function testAMethodWhoseAnalysisIsKeptKeepsItsParameterUses(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->reportUnusedCode();

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';
        $contents = '<?php
            /** @api */
            class A {
                public function show(int $count): void {
                    echo $count;
                }

                public function other(): void {
                    echo "a";
                }
            }

            $a = new A();
            $a->show(1);
            $a->other();';

        $this->file_provider->registerFile($file, $contents);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());

        // only other() is analysed again
        $this->file_provider->registerFile($file, str_replace('echo "a";', 'echo "b";', $contents));
        $codebase->reloadFiles($this->project_analyzer, [$file]);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());
    }

    public function testAMethodOfARequiredFileWhoseAnalysisIsKeptKeepsItsParameterUses(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;
        $codebase->reportUnusedCode();

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $this->file_provider->registerFile($src . 'A.php', '<?php
            /** @api */
            class A {
                public function show(int $count): void {
                    echo $count;
                }
            }');
        $main = '<?php
            require __DIR__ . "/A.php";

            (new A())->show(1);';
        $this->file_provider->registerFile($src . 'main.php', $main);

        $codebase->addFilesToAnalyze([$src . 'main.php' => $src . 'main.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'main.php', $main . ' // changed');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'main.php']);
        $codebase->addFilesToAnalyze([$src . 'main.php' => $src . 'main.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false, true);

        $this->assertSame([], IssueBuffer::clear());
    }

    /**
     * @return iterable<string, array{?string, string, list<string>, list<string>}>
     * @psalm-pure
     */
    public static function providerChangesOfTheParentOfAClassOfAFileThatIsNotAnalyzed(): iterable
    {
        yield 'changed header' => [
            '/** @template T */ class P { /** @return T */ public function get() { throw new Exception(); } }'
                . ' /** @extends P<int> */ class A extends P {}',
            '/** @template T */ class P { /** @return T */ public function get() { throw new Exception(); } }'
                . ' /** @extends P<string> */ class A extends P {}',
            [],
            ['InvalidReturnStatement', 'InvalidReturnType'],
        ];
        yield 'new parent' => [
            null,
            'class A { public function get(): int { return 1; } }',
            ['MissingDependency', 'UnanalyzedCode'],
            [],
        ];
    }

    /**
     * @param list<string> $issues_before
     * @param list<string> $issues_after
     */
    #[DataProvider('providerChangesOfTheParentOfAClassOfAFileThatIsNotAnalyzed')]
    public function testChangeTheParentOfAClassOfAFileThatIsNotAnalyzed(
        ?string $parent,
        string $changed_parent,
        array $issues_before,
        array $issues_after,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $files = [$src . 'Child.php' => $src . 'Child.php'];
        if ($parent !== null) {
            $this->file_provider->registerFile($src . 'A.php', '<?php ' . $parent);
            $files[$src . 'A.php'] = $src . 'A.php';
        }
        $this->file_provider->registerFile($src . 'Child.php', '<?php class Child extends A {}');
        $this->file_provider->registerFile(
            $src . 'B.php',
            '<?php class B { public function bar(Child $child): int { return $child->get(); } }',
        );

        $codebase->scanner->addFilesToDeepScan($files);
        $codebase->addFilesToAnalyze([$src . 'B.php' => $src . 'B.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $issues = IssueBuffer::clear();
        $this->assertSame($issues_before, array_column($issues[$src . 'B.php'] ?? [], 'type'));

        $this->file_provider->registerFile($src . 'A.php', '<?php ' . $changed_parent);
        $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php', $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $issues = IssueBuffer::clear();
        $this->assertSame($issues_after, array_column($issues[$src . 'B.php'] ?? [], 'type'));
    }

    public function testAnInheritedMethodKeepsItsReferencesWhenTheHeaderOfTheChildChanges(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $this->file_provider->registerFile($src . 'A.php', '<?php class A { public function a(): void {} }');
        $this->file_provider->registerFile(
            $src . 'P.php',
            '<?php class P { public function get(): void { (new A())->a(); } }',
        );
        $this->file_provider->registerFile($src . 'E.php', '<?php class E extends P {}');

        foreach (['A.php', 'P.php', 'E.php'] as $file) {
            $codebase->addFilesToAnalyze([$src . $file => $src . $file]);
        }

        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($src . 'E.php', '<?php final class E extends P {}');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'E.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertArrayHasKey(
            CodeUseGraph::functionLikeNode('p::get'),
            $codebase->code_use_graph->getReferencingNodes(CodeUseGraph::functionLikeNode('a::a')),
        );
    }

    public function testClassHeaderChangeReachedThroughConstantType(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $this->file_provider->registerFile($src . 'I.php', '<?php interface I {}');
        $this->file_provider->registerFile($src . 'E.php', '<?php class E implements I {}');
        $this->file_provider->registerFile(
            $src . 'D.php',
            '<?php class D { /** @var array{item?: E} */ public const TARGET = []; }',
        );
        $this->file_provider->registerFile(
            $src . 'B.php',
            '<?php class B { /** @return array{item?: I} */ public function bar(D $d): array { return $d::TARGET; } }',
        );

        foreach (['I.php', 'E.php', 'B.php'] as $file) {
            $codebase->addFilesToAnalyze([$src . $file => $src . $file]);
        }

        $codebase->scanner->addFileToShallowScan($src . 'D.php');

        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'E.php', '<?php class E {}');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'E.php', $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $issues = IssueBuffer::clear();
        $this->assertCount(2, $issues[$src . 'B.php'] ?? []);
    }

    /**
     * @param list<string> $issues
     */
    #[DataProvider('providerTypesOfADeclaration')]
    public function testClassHeaderChangeReachedThroughTheTypesOfADeclaration(
        string $declaration,
        string $user,
        array $issues = ['InvalidReturnStatement', 'InvalidReturnType'],
    ): void {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $contents = [
            'I.php' => 'interface I {}',
            'E.php' => 'class E implements I {}',
            'D.php' => $declaration,
            'B.php' => $user,
        ];
        foreach ($contents as $file => $code) {
            $this->file_provider->registerFile($src . $file, '<?php ' . $code);
            $codebase->addFilesToAnalyze([$src . $file => $src . $file]);
        }

        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertArrayNotHasKey($src . 'B.php', IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'E.php', '<?php class E {}');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'E.php', $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame(
            $issues,
            array_column(IssueBuffer::clear()[$src . 'B.php'] ?? [], 'type'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2?: list<string>}> what mentions the class E, and code using it
     * @psalm-pure
     */
    public static function providerTypesOfADeclaration(): array
    {
        $box = '/** @template T */ class Box { /** @return T */ public function get() { throw new Exception(); } }';
        $use_box = 'class B { public function bar(D $d): I { return $d->get(); } }';

        return [
            'assertion' => [
                'class D {
                    /** @psalm-assert E $x */
                    public static function check(object $x): void { if (!$x instanceof E) { throw new Exception(); } }
                }',
                'class B { public function bar(object $o): I { D::check($o); return $o; } }',
            ],
            'assertionIfTrue' => [
                'class D {
                    /** @psalm-assert-if-true E $x */
                    public static function check(object $x): bool { return $x instanceof E; }
                }',
                'class B { public function bar(object $o): ?I { return D::check($o) ? $o : null; } }',
            ],
            'assertionIfFalse' => [
                'class D {
                    /** @psalm-assert-if-false E $x */
                    public static function check(object $x): bool { return !$x instanceof E; }
                }',
                'class B { public function bar(object $o): ?I { return D::check($o) ? null : $o; } }',
            ],
            'paramOut' => [
                'class D {
                    /** @param-out E $x */
                    public static function fill(mixed &$x): void { $x = new E(); }
                }',
                'class B { public function bar(): I { $o = null; D::fill($o); return $o; } }',
            ],
            'closureThis' => [
                'class D {
                    /** @param-closure-this E $f */
                    public static function run(Closure $f): void { $f(); }
                }',
                'class B { public function bar(): void { D::run(function (): I { return $this; }); } }',
            ],
            'selfOut' => [
                '/** @template T */ class D {
                    /** @psalm-self-out self<E> */
                    public function fill(): void {}
                    /** @return T */
                    public function get() { throw new Exception(); }
                }',
                'class B { /** @param D<int> $d */ public function bar(D $d): I { $d->fill(); return $d->get(); } }',
            ],
            'templateDefault' => [
                'class D {
                    /**
                     * @template T of object = E
                     * @return T
                     */
                    public static function get(): object { throw new Exception(); }
                }',
                'class B { public function bar(): I { return D::get(); } }',
            ],
            'overload' => [
                'class D {
                    /**
                     * @psalm-overload (int $x): E
                     * @psalm-overload (string $x): string
                     */
                    public static function get(int|string $x): object|string { return is_int($x) ? new E() : $x; }
                }',
                'class B { public function bar(): I { return D::get(1); } }',
            ],
            'templateDefaultOfAClass' => [
                '/** @template T of object = E */ class D {
                    /** @return T */
                    public function get() { throw new Exception(); }
                }',
                'class B { public function bar(): I { return (new D())->get(); } }',
            ],
            'yield' => [
                '/** @psalm-yield E */ class D {}',
                'class B {
                    public function bar(D $d): Generator { $this->take(yield $d); }
                    private function take(I $i): void { echo get_class($i); }
                }',
                ['InvalidArgument'],
            ],
            'typeArgumentOfTheParent' => [$box . ' /** @extends Box<E> */ class D extends Box {}', $use_box],
            'typeArgumentOfAnAncestor' => [
                $box . ' /** @extends Box<E> */ class EBox extends Box {} class D extends EBox {}',
                $use_box,
            ],
            'typeArgumentOfAnInterface' => [
                '/** @template T */ interface Box { /** @return T */ public function get(); }
                /** @implements Box<E> */ abstract class D implements Box {}',
                $use_box,
            ],
            'typeArgumentOfATrait' => [
                '/** @template T */ trait Box { /** @return T */ public function get() { throw new Exception(); } }
                class D { /** @use Box<E> */ use Box; }',
                $use_box,
            ],
            'typeArgumentOfAMixin' => [
                $box . ' /** @mixin Box<E> */ class D {
                    public function __call(string $name, array $arguments): mixed { return 1; }
                }',
                $use_box,
            ],
        ];
    }

    /**
     * @param list<string> $issue_types the issues once the import changed
     */
    #[DataProvider('providerUsesOfAnImport')]
    public function testChangedImportUsedInTheBodyOfAMethod(
        string $x,
        string $y,
        string $import_of_x,
        string $import_of_y,
        string $body,
        array $issue_types = ['InvalidReturnStatement', 'InvalidReturnType'],
    ): void {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php';
        $before = "<?php
            namespace X { $x }
            namespace Y { $y }
            namespace Z {
                $import_of_x
                class B { public function bar(object \$o): int { $body } }
            }";

        $this->file_provider->registerFile($file, $before);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($file, str_replace($import_of_x, $import_of_y, $before));
        $codebase->reloadFiles($this->project_analyzer, [$file]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame(
            $issue_types,
            array_column(IssueBuffer::clear()[$file] ?? [], 'type'),
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5?: list<string>}>
     *     what X and Y declare, the import of each, the body using it, and the issues if they are not the certain ones
     * @psalm-pure
     */
    public static function providerUsesOfAnImport(): array
    {
        $function_x = 'function get(): int { return 1; }';
        $function_y = 'function get(): string { return "a"; }';
        $class_x = 'class E extends \Exception { public int $p = 1; public static function get(): int { return 1; } }';
        $class_y = 'class E extends \Exception { public string $p = ""; public static function get(): string { return ""; } }';

        return [
            'function' => [
                $function_x,
                $function_y,
                'use function X\get;',
                'use function Y\get;',
                'return get();',
            ],
            'firstClassCallable' => [
                $function_x,
                $function_y,
                'use function X\get;',
                'use function Y\get;',
                'return (get(...))();',
            ],
            'constant' => [
                'const C = 1;',
                'const C = "a";',
                'use const X\C;',
                'use const Y\C;',
                'return C;',
            ],
            'functionOfAnImportedNamespace' => [
                $function_x,
                $function_y,
                'use X as N;',
                'use Y as N;',
                'return N\get();',
            ],
            'instanceof' => [
                $class_x,
                $class_y,
                'use X\E;',
                'use Y\E;',
                'return $o instanceof E ? $o->p : 1;',
                ['PossiblyInvalidReturnStatement', 'PossiblyInvalidReturnType'],
            ],
            'catch' => [
                $class_x,
                $class_y,
                'use X\E;',
                'use Y\E;',
                'try { return strlen(get_class($o)); } catch (E $e) { return $e->p; }',
            ],
            'classNameInAnotherCase' => [
                $class_x,
                $class_y,
                'use X\E;',
                'use Y\E;',
                'return e::get();',
            ],
            'typeAliasOfAnotherClass' => [
                $class_x,
                $class_y,
                'use X\E; /** @psalm-type T = E */ class A {}',
                'use Y\E; /** @psalm-type T = E */ class A {}',
                '/** @var T $e */ $e = $o; return $e->p;',
            ],
            'staticCall' => [
                $class_x,
                $class_y,
                'use X\E;',
                'use Y\E;',
                'return E::get();',
            ],
        ];
    }

    #[DataProvider('providerTwoChangesBeforeTheAnalysis')]
    public function testAFileReloadedTwiceBeforeTheAnalysis(string $before, string $after): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php';
        $contents = '<?php
            namespace X { function get(): int { return 1; } }
            namespace Y { function get(): string { return "a"; } }
            namespace Z {
                use function X\get;
                class B { public function bar(): int { return get(); } }
            }';

        $this->file_provider->registerFile($file, $contents);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([], IssueBuffer::clear());

        $contents = str_replace($before, $after, $contents);
        $this->file_provider->registerFile($file, $contents);
        $codebase->reloadFiles($this->project_analyzer, [$file]);

        $contents = str_replace('class B {', 'class B { public function baz(): void {}', $contents);
        $this->file_provider->registerFile($file, $contents);
        $codebase->reloadFiles($this->project_analyzer, [$file]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->assertSame(
            ['InvalidReturnStatement', 'InvalidReturnType'],
            array_column(IssueBuffer::clear()[$file] ?? [], 'type'),
        );
    }

    /**
     * @return array<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerTwoChangesBeforeTheAnalysis(): array
    {
        return [
            'import' => ['use function X\get;', 'use function Y\get;'],
            'body' => ['return get();', 'return "a";'],
        ];
    }

    #[DataProvider('providerLinesBeforeTheFirstStatementOfAMethod')]
    public function testTheIssuesOfAMethodFollowItsFirstStatement(string $before, string $after, int $line): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';

        $this->file_provider->registerFile($file, $before);
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        $this->assertSame([2], array_column(IssueBuffer::clear()[$file] ?? [], 'line_from'));

        $this->file_provider->registerFile($file, $after);
        $codebase->reloadFiles($this->project_analyzer, [$file]);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $issues = IssueBuffer::clear()[$file] ?? [];
        $this->assertSame([$line], array_column($issues, 'line_from'));
        $this->assertSame(['B'], array_column($issues, 'selected_text'));
    }

    /**
     * @return array<string, array{string, string, int}>
     * @psalm-pure
     */
    public static function providerLinesBeforeTheFirstStatementOfAMethod(): array
    {
        return [
            'added' => [
                "<?php class A { public function a(): void {\n new B(); } }",
                "<?php class A { public function a(): void {\n\n new B(); } }",
                3,
            ],
            'removed' => [
                "<?php class A { public function a(): void {\n new B(); } }",
                '<?php class A { public function a(): void { new B(); } }',
                1,
            ],
        ];
    }

    public function testARenamedClassIsNoLongerOneOfTheClassesOfItsFile(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $file = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php';
        $this->file_provider->registerFile($file, '<?php class A {}');
        $codebase->addFilesToAnalyze([$file => $file]);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($file, '<?php class B {}');
        $codebase->reloadFiles($this->project_analyzer, [$file]);

        $this->assertSame(
            [$file => ['b' => true]],
            $codebase->file_reference_provider->getClassLikesOfFiles([$file]),
        );
    }

    public function testAMethodOfAFileCreatedAgainKeepsItsReferences(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->diff_methods = true;

        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $user = '<?php class B { public function bar(): void { (new A())->foo(); } }';
        $this->file_provider->registerFile($src . 'A.php', '<?php class A { public function foo(): void {} }');
        $this->file_provider->registerFile($src . 'B.php', $user);

        $codebase->addFilesToAnalyze([$src . 'A.php' => $src . 'A.php', $src . 'B.php' => $src . 'B.php']);
        $codebase->scanFiles();
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->deleteFile($src . 'B.php');
        $codebase->invalidateInformationForFile($src . 'B.php');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php'], true);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $this->file_provider->registerFile($src . 'B.php', $user);
        // the second analysis skips the method
        for ($i = 0; $i < 2; ++$i) {
            $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php', $src . 'B.php']);
            $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);
        }

        $this->assertSame([], IssueBuffer::clear());

        $this->file_provider->registerFile($src . 'A.php', '<?php class A { public function baz(): void {} }');
        $codebase->reloadFiles($this->project_analyzer, [$src . 'A.php', $src . 'B.php']);
        $codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $issues = IssueBuffer::clear();
        $this->assertSame(['UndefinedMethod'], array_column($issues[$src . 'B.php'] ?? [], 'type'));
    }

    /**
     * @return array<string,array{files: array<int, array<string,string>>,error_counts:array<int,int>,ignored_issues?:array<string,string>,php_version?:string}>
     */
    public static function providerTestErrorFix(): array
    {
        return [
            'fixMissingColonSyntaxError' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5;
                                    echo $a;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5
                                    echo $a;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : void {
                                    $a = 5;
                                    echo $a;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'declareConstantMatchingWildcard' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;
                            const MODE_WRITE = 2;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            const MODE_READ = 1;

                            final class A {
                                /** @param MODE_* $mode */
                                public static function open(int $mode): void {}
                            }

                            A::open(2);',
                    ],
                ],
                'error_counts' => [1, 0, 1],
            ],
            'addReturnTypesToSingleMethod' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() {
                                    return 5;
                                }

                                public function bar() {
                                    return $this->foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : int {
                                    return 5;
                                }

                                public function bar() {
                                    return $this->foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                public function foo() : int {
                                    return 5;
                                }

                                public function bar() : int {
                                    return $this->foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
                'ignored_issues' => [
                    'MissingReturnType' => Config::REPORT_INFO,
                ],
            ],
            'traitMethodRenameFirstCorrect' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bat() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'traitMethodRenameFirstError' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bat() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class A {
                                use T;
                                public function foo() : void {
                                    echo $this->bar();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            namespace Foo;

                            trait T {
                                public function bar() : string {
                                    return "hello";
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 0, 0],
            ],
            'addSuppressions' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    foreach ($a as $b) {
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    /**
                                     * @psalm-suppress MixedAssignment
                                     */
                                    foreach ($a as $b) {
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                public function foo(array $a) : void {
                                    /**
                                     * @psalm-suppress MixedAssignment
                                     */
                                    foreach ($a as $b) {
                                        /**
                                         * @psalm-suppress MixedMethodCall
                                         */
                                        $b->bar();
                                    }
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
            ],
            'fixDefault' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                /** @var string */
                                public $foo = 5;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class C {
                                /** @var string */
                                public $foo = "hello";
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'changeContent' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            function add(int $a, int $b): int {
                                return $a + $b;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            function hasMethod(object $input, string $method): bool {
                                return (new ReflectionClass($input))
                                    ->hasMethod($method);
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'C.php' => '<?php
                            function add(int $a, int $b): int {
                                return $a + $b;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            function hasMethod(object $input, string $method): bool {
                                return (new ReflectionClass($input))
                                    ->hasMethod($method);
                            }',
                    ],
                ],
                'error_counts' => [0, 0, 0, 0],
            ],
            'missingConstructorForTwoVars' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class A {
                                protected int $x;
                                protected int $y;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class A {
                                protected int $x = 0;
                                protected int $y;
                            }',
                    ],
                ],
                'error_counts' => [2, 1],
            ],
            'uninitializedPropertyReadInAnUnchangedConstructorThatAssignsTheOthersFirst' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private string $a;
                                private string $b;

                                public function __construct(string $a) {
                                    $this->a = $a;
                                    echo $this->b;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private string $a;
                                private string $b;

                                public function __construct(string $a) {
                                    $this->a = $a;
                                    echo $this->b;
                                }

                                public function getA(): string {
                                    return $this->a;
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 2],
            ],
            'closureAnUnchangedConstructorReachesNoLongerReturns' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private int $a;

                                public function __construct(?int $a) {
                                    $this->init($a);
                                }

                                private function init(?int $a): void {
                                    $fail = function () { B::fail(); };

                                    if ($a === null) {
                                        $fail();
                                    } else {
                                        $this->a = $a;
                                    }
                                }

                                public function getA(): int {
                                    return $this->a;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                /** @return void */
                                public static function fail() {
                                    echo "no";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                private int $a;

                                public function __construct(?int $a) {
                                    $this->init($a);
                                }

                                private function init(?int $a): void {
                                    $fail = function () { B::fail(); };

                                    if ($a === null) {
                                        $fail();
                                    } else {
                                        $this->a = $a;
                                    }
                                }

                                public function getA(): int {
                                    return $this->a;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                /** @return never */
                                public static function fail() {
                                    throw new Exception("no");
                                }
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
                'ignored_issues' => ['MissingClosureReturnType' => Config::REPORT_SUPPRESS],
            ],
            'missingConstructorForInheritedProperties' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x;
                                public int $y;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x = 0;
                                public int $y;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class A {
                                public int $x = 0;
                                public int $y = 0;
                            }

                            class B extends A {
                                public function __construct() {}
                            }',
                    ],
                ],
                'error_counts' => [2, 1, 0],
            ],
            'fixClassDocblockTemplate' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @template K */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @template T */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'makeClassWithoutMembersAbstract' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            abstract class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeTemplateArgumentOfTheParentOfAClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'P.php' => '<?php
                            /** @template T */
                            class P {
                                /** @var T */
                                public $value;

                                /** @param T $value */
                                public function __construct($value) {
                                    $this->value = $value;
                                }

                                /** @return T */
                                public function get() {
                                    return $this->value;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<int> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(E $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<string> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(E $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<int> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(E $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'changeTemplateArgumentOfAnAncestorOfAClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'P.php' => '<?php
                            /** @template T */
                            class P {
                                /** @var T */
                                public $value;

                                /** @param T $value */
                                public function __construct($value) {
                                    $this->value = $value;
                                }

                                /** @return T */
                                public function get() {
                                    return $this->value;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<int> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(F $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<string> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(F $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @extends P<int> */
                            class E extends P {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(F $e): int {
                                    return $e->get();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'changeInterfaceOfEnum' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum E implements I {
                                case A;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(E $e): I {
                                    return $e;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum E {
                                case A;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(E $e): I {
                                    return $e;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'removeClassWithoutMembers' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'declareMissingClassInANewFile' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    new E();
                                }
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'declareMissingParentInANewFile' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(F $f): void {
                                    $f->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class E {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(F $f): void {
                                    $f->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [3, 0],
            ],
            'changeImportOfAReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                public function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E {
                                public function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                public function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfADocblockReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                /** @return list<Foo> */
                                public function get(): array {
                                    return [new Foo()];
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->get() as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E {
                                /** @return list<Foo> */
                                public function get(): array {
                                    return [new Foo()];
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->get() as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                /** @return list<Foo> */
                                public function get(): array {
                                    return [new Foo()];
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->get() as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAPropertyType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                /** @var list<Foo> */
                                public array $foos = [];
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->foos as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E {
                                /** @var list<Foo> */
                                public array $foos = [];
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->foos as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                /** @var list<Foo> */
                                public array $foos = [];
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    foreach ((new E())->foos as $foo) { $foo->a(); }
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAConstantValue' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                public const FOO = Foo::class;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new (E::FOO)())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E {
                                public const FOO = Foo::class;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new (E::FOO)())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                public const FOO = Foo::class;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new (E::FOO)())->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAGlobalConstantValue' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            const C = Foo::class;',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    $c = C;
                                    (new $c())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            const C = Foo::class;',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    $c = C;
                                    (new $c())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            const C = Foo::class;',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    $c = C;
                                    (new $c())->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAFunctionReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            function get(): Foo {
                                return new Foo();
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            function get(): Foo {
                                return new Foo();
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            function get(): Foo {
                                return new Foo();
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAConditionalFunctionReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            if (!function_exists("get")) {
                                function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            if (!function_exists("get")) {
                                function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            if (!function_exists("get")) {
                                function get(): Foo {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/E.php";

                            class B {
                                public function bar(): void {
                                    get()->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAParent' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E extends Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E extends Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E extends Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfAUsedTrait' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            trait Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            trait Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                use Foo;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            class E {
                                use Foo;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            class E {
                                use Foo;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfATypeAlias' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            /** @psalm-type F = Foo */
                            class E {
                                /** @return F */
                                public function get(): object {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            /** @psalm-type F = Foo */
                            class E {
                                /** @return F */
                                public function get(): object {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            /** @psalm-type F = Foo */
                            class E {
                                /** @return F */
                                public function get(): object {
                                    return new Foo();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): void {
                                    (new E())->get()->a();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeImportOfATypeAliasImportedByAnotherClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'X.php' => '<?php
                            namespace X;

                            class Foo {
                                public function a(): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Y.php' => '<?php
                            namespace Y;

                            class Foo {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            /** @psalm-type F = Foo */
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'G.php' => '<?php
                            /** @psalm-import-type F from E */
                            class G {
                                /** @return F */
                                public static function get(): object {
                                    return new \X\Foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use Y\Foo;

                            /** @psalm-type F = Foo */
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'G.php' => '<?php
                            /** @psalm-import-type F from E */
                            class G {
                                /** @return F */
                                public static function get(): object {
                                    return new \X\Foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            use X\Foo;

                            /** @psalm-type F = Foo */
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'G.php' => '<?php
                            /** @psalm-import-type F from E */
                            class G {
                                /** @return F */
                                public static function get(): object {
                                    return new \X\Foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'fixNamespacedClassDocblockTemplate' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            /** @template K */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            /** @template T */
                            final class A {
                                /** @param T $x */
                                public function foo($x): void {}
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'removeNamespacedFunctionBeforeClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            function bar(): int {
                                $a = 1;
                                $b = 2;
                                $c = 3;
                                echo $a . $b . $c;
                                return "a";
                            }

                            final class A {
                                public function foo(): void {
                                    $a = 1;
                                    $b = 2;
                                    $c = 3;
                                    $d = 4;
                                    $e = 5;
                                    echo $a . $b . $c . $d . $e;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            final class A {
                                public function foo(): void {
                                    $a = 1;
                                    $b = 2;
                                    $c = 3;
                                    $d = 4;
                                    $e = 5;
                                    echo $a . $b . $c . $d . $e;
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 0],
            ],
            'changeParentOfClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'changeInterfaceOfTheParentOfAClassReturningItself' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'changeInterfaceOfTheParentOfAClassUsingATraitReturningItself' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            trait T {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                use T;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            trait T {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                use T;
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            trait T {
                                public function me(): I {
                                    return $this;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'F.php' => '<?php
                            class F extends E {
                                use T;
                            }',
                    ],
                ],
                'error_counts' => [0, 1, 0],
            ],
            'changeParentOfClassWithDocblock' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'breakMethodOfEnum' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum A {
                                case X;

                                public function foo(): int {
                                    return 1;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum A {
                                case X;

                                public function foo(): int {
                                    return "a";
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'keepErrorOfUnchangedEnum' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum A {
                                case X;

                                public function foo(): int {
                                    return "a";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            $a = 1;

                            enum A {
                                case X;

                                public function foo(): int {
                                    return "a";
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 2],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'changeBackingTypeOfEnum' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum A: int {
                                case X = 1;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    return A::X->value;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            enum A: string {
                                case X = "a";
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    return A::X->value;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'keepErrorsOfReorderedClasses' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public function foo(): int {
                                    return "a";
                                }
                            }

                            final class C {
                                public function foo(): int {
                                    return "a";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class C {
                                public function foo(): int {
                                    return "a";
                                }
                            }

                            final class A {
                                public function foo(): int {
                                    return "a";
                                }
                            }',
                    ],
                ],
                'error_counts' => [4, 4],
            ],
            'breakMethodOfAnonymousClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            return new class {
                                public function foo(): int {
                                    return 1;
                                }
                            };',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            return new class {
                                public function foo(): int {
                                    return "a";
                                }
                            };',
                    ],
                ],
                'error_counts' => [0, 2],
            ],
            'keepErrorsOfATraitThatAnAnonymousClassUsesToo' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            $a = new class {
                                use T;

                                public function bar(): int {
                                    return 1;
                                }
                            };
                            $a->foo();',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                use T;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            trait T {
                                public function foo(): int {
                                    return $this->bar();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            $a = new class {
                                use T;

                                public function bar(): int {
                                    return 1;
                                }
                            };
                            $a->foo();',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                use T;
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'T.php' => '<?php
                            trait T {
                                public function foo(): int {
                                    return $this->bar();
                                }
                            }',
                    ],
                ],
                'error_counts' => [1, 1],
            ],
            'keepErrorsOfUnchangedConditionalClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            if (!class_exists("A")) {
                                final class A {
                                    public function foo(): int {
                                        return "a";
                                    }
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            $a = 1;

                            if (!class_exists("A")) {
                                final class A {
                                    public function foo(): int {
                                        return "a";
                                    }
                                }
                            }',
                    ],
                ],
                'error_counts' => [2, 2],
            ],
            'addStrictTypes' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public function foo(int $i): int {
                                    return strlen($i);
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            declare(strict_types=1);

                            final class A {
                                public function foo(int $i): int {
                                    return strlen($i);
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
                'ignored_issues' => ['InvalidScalarArgument' => Config::REPORT_SUPPRESS],
            ],
            'changeFirstDocblockOfAClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            /** @psalm-type F = int */
                            /** The second docblock */
                            class E {
                                /** @return F */
                                public function get() {
                                    return 1;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            /** @psalm-type F = string */
                            /** The second docblock */
                            class E {
                                /** @return F */
                                public function get() {
                                    return 1;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            /** @psalm-type F = int */
                            /** The second docblock */
                            class E {
                                /** @return F */
                                public function get() {
                                    return 1;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2, 0],
            ],
            'changeClassDocblockAndMethodBody' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @psalm-type R = int */
                            final class A {
                                /** @return R */
                                public function foo() {
                                    return 1;
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    return (new A)->foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            /** @psalm-type R = string */
                            final class A {
                                /** @return R */
                                public function foo() {
                                    return "a";
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    return (new A)->foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
            ],
            'changeTypeOfSetHook' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public string $x = "" {
                                    set(string|int $value) {
                                        $this->x = (string) $value;
                                    }
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    $a = new A;
                                    $a->x = 1;
                                    return 1;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public string $x = "" {
                                    set(string $value) {
                                        $this->x = $value;
                                    }
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            final class B {
                                public function bar(): int {
                                    $a = new A;
                                    $a->x = 1;
                                    return 1;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'fixPropertyMovedToWhereAnUnchangedMethodIs' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public function bar(): string {
                                    return "' . str_repeat('a', 300) . '";
                                }
                                public int $p = "a";
                                public function foo(): string {
                                    return "' . str_repeat('a', 300) . '";
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            final class A {
                                public int $p = 1;
                                public function foo(): string {
                                    return "' . str_repeat('a', 300) . '";
                                }
                            }',
                    ],
                ],
                'error_counts' => [1, 0],
            ],
            'changeParentOfNamespacedClass' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'changeParentOfNamespacedClassWithDocblock' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends B {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'A.php' => '<?php
                            namespace Foo;

                            class B {
                                public function foo(): void {}
                            }

                            class C {}

                            /** @psalm-suppress MissingConstructor */
                            final class A extends C {
                                public function bar(): void {
                                    parent::foo();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
            'classHeaderChangeReachedThroughMethodReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            class D {
                                public static function make(): E {
                                    return new E();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): I {
                                    return D::make();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): I {
                                    return D::make();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
            ],
            'classHeaderChangeReachedThroughPropertyType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            class D {
                                public function __construct(public E $e) {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(D $d): I {
                                    return $d->e;
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(D $d): I {
                                    return $d->e;
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classHeaderChangeReachedThroughFunctionReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            function make(): E {
                                return new E();
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/D.php";

                            class B {
                                public function bar(): I {
                                    return make();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            require_once __DIR__ . "/D.php";

                            class B {
                                public function bar(): I {
                                    return make();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
            ],
            'classHeaderChangeReachedThroughPseudoPropertyWriteType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            /**
                             * @property-read int $prop
                             * @property-write callable(E): void $prop
                             */
                            class D {
                                public function __set(string $name, mixed $value): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(D $d): void {
                                    $d->prop = static function (I $i): void {};
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(D $d): void {
                                    $d->prop = static function (I $i): void {};
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classHeaderChangeReachedThroughPseudoStaticMethodReturnType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            /**
                             * @method static E make()
                             */
                            class D {
                                /** @param list<mixed> $args */
                                public static function __callStatic(string $name, array $args): mixed {
                                    return new E();
                                }
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): I {
                                    return D::make();
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                public function bar(): I {
                                    return D::make();
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 2],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classHeaderChangeReachedThroughParameterType' => [
                'files' => [
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'I.php' => '<?php
                            interface I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E implements I {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'D.php' => '<?php
                            class D {
                                /** @param callable(E): void $cb */
                                public static function accept(callable $cb): void {}
                            }',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                /** @param callable(I): void $cb */
                                public function bar(callable $cb): void {
                                    D::accept($cb);
                                }
                            }',
                    ],
                    [
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'E.php' => '<?php
                            class E {}',
                        (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'B.php' => '<?php
                            class B {
                                /** @param callable(I): void $cb */
                                public function bar(callable $cb): void {
                                    D::accept($cb);
                                }
                            }',
                    ],
                ],
                'error_counts' => [0, 1],
            ],
        ];
    }
}

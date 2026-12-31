<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;

use function array_combine;
use function array_keys;
use function array_map;
use function file_put_contents;
use function json_decode;
use function json_encode;
use function mkdir;
use function sprintf;
use function str_replace;
use function substr;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * What `psalm --overlay` answers: the issues that are new and the files it analyses
 */
final class OverlayAnswerEndToEndTest extends OverlayEndToEndTestCase
{
    public function testNewErrorExitsTwoWithTheEnvelope(): void
    {
        $this->useRecordedProject();

        [$code, $envelope] = $this->overlay(['src/A.php' => str_replace('public function', 'private function', self::A)]);

        $this->assertSame(2, $code);
        $this->assertSame(
            ['protocol', 'new_issues', 'analyzed_files', 'not_checked', 'plugins_with_unknown_reads'],
            array_keys($envelope),
        );
        $this->assertSame(0, $envelope['protocol']);
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame(['unused_code'], $envelope['not_checked']);
        $this->assertSame([], $envelope['plugins_with_unknown_reads']);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));
    }

    public function testNoNewErrorExitsZero(): void
    {
        $this->useRecordedProject();

        [$code, $envelope] = $this->overlay(['src/A.php' => "<?php\n// shifted\n" . substr(self::A, 6)]);

        $this->assertSame(0, $code);
        $this->assertSame([], $envelope['new_issues']);
    }

    public function testOnlyAnotherTypeInAPreExistingErrorIsNew(): void
    {
        $files = [];
        $overlays = [];
        foreach ([
            // the line of the issue moves, its snippet changes: neither makes it new
            'Moved' => ['foo(): int', 'return "1";', "\n        return  \"1\";"],
            'Number' => ['foo(): int', 'return "1";', 'return "2";'],
            'Path' => [
                'foo(bool $b): string',
                'return $b ? "/admin" : null;',
                'return $b ? "/administration" : null;',
            ],
            'KeyWithAnApostrophe' => [
                'foo(): int',
                'return ["a" => 1]["can\'t" . " stop"];',
                'return ["a" => 1][" stop"];',
            ],
            'KeyWithABackslash' => [
                'foo(): int',
                'return ["a" => 1]["App\\\\" . "B"];',
                'return ["a" => 1]["App\\\\"];',
            ],
        ] as $class => [$signature, $old, $new]) {
            $with_error = str_replace(['class A', 'foo(): int', 'return 1;'], ['class ' . $class, $signature, $old], self::A);
            $files[$class . '.php'] = $with_error;
            $overlays['src/' . $class . '.php'] = str_replace($old, $new, $with_error);
        }

        $csv = '<?php namespace App;
            final class Csv
            {
                /**
                 * @param array<string, string> $formats
                 * @return array<string, int>
                 */
                public function separators(array $formats): array
                {
                    $separators = [];
                    foreach ($formats as $name => $format) {
                        $separators[$name] = $format === "csv" ? "," : ";";
                    }

                    return $separators;
                }
            }';
        $files['Csv.php'] = $csv;
        $overlays['src/Csv.php'] = str_replace('";"', '"|"', $csv);

        $docs = '<?php namespace App;
            final class Docs
            {
                /**
                 * @param string $x
                 */
                public function f(int $x): void
                {
                }
            }';
        $this->writeFiles([...$files, 'Docs.php' => $docs]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay([
            ...$overlays,
            'src/Docs.php' => str_replace('@param string', '@param bool', $docs),
        ]);

        $this->assertSame([['MismatchingDocblockParamType', 'src/Docs.php', 'error']], self::summarize($envelope));
        $this->assertSame(2, $code);
    }

    public function testNoForkPathGivesTheSameAnswer(): void
    {
        $this->useRecordedProject();
        $overlay = ['src/A.php' => str_replace('public function', 'private function', self::A)];

        $this->assertSame(
            $this->overlay($overlay),
            $this->overlay($overlay, ['PSALM_OVERLAY_NO_FORK' => '1']),
        );
    }

    public function testSignatureChangeAnalysesTheDependentsTheIndexNames(): void
    {
        $a = '<?php namespace App; class A { public function foo(): int { return 1; } }';
        $this->writeFiles([
            'A.php' => $a,
            'B.php' => '<?php namespace App; final class B { public function f(A $a): int { return $a->foo(); } }',
            'C.php' => '<?php namespace App; final class C { public function f(): int { return 1; } }',
        ]);
        $this->recordReferences();
        $overlay = ['src/A.php' => str_replace('foo(): int { return 1; }', 'foo(): string { return ""; }', $a)];

        [, $envelope] = $this->overlay($overlay);
        // C references nothing of A
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame(
            [['InvalidReturnStatement', 'src/B.php', 'error'], ['InvalidReturnType', 'src/B.php', 'error']],
            self::summarize($envelope),
        );

        // every project file, to compare with
        [, $all_files] = $this->overlay($overlay, ['PSALM_OVERLAY_SIGNATURE_SCOPE' => 'project']);
        $this->assertSame(['src/A.php', 'src/B.php', 'src/C.php'], $all_files['analyzed_files']);
        $this->assertSame($envelope['new_issues'], $all_files['new_issues']);
    }

    public function testABuiltinCalledInANamespaceReachesNoDependent(): void
    {
        $a = '<?php namespace App; class A {
            public function foo(int $i): int { $j = abs($i); return max($j, 1); }
        }';
        $this->writeFiles(['A.php' => $a, 'B.php' => str_replace('foo()', 'foo(1)', self::B)]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/A.php' => str_replace('max($j, 1)', '$j', $a)]);

        $this->assertSame(0, $code);
        $this->assertSame(['src/A.php'], $envelope['analyzed_files']);
    }

    public function testVisibilityChangeAnalysesTheReferencesOfTheMember(): void
    {
        $a = '<?php namespace App; class A { public function foo(): int { return 1; } public function bar(): void {} }';
        $this->writeFiles([
            'A.php' => $a,
            'B.php' => '<?php namespace App; final class B { public function f(A $a): int { return $a->foo(); } }',
            'C.php' => '<?php namespace App; final class C { public function f(A $a): void { $a->bar(); } }',
        ]);
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            [...self::agentEnvVarsToUnset(), 'PSALM_OVERLAY_VERIFY' => '1'],
            json_encode(['overlays' => [[
                'path' => 'src/A.php',
                'contents' => str_replace('public function foo', 'private function foo', $a),
            ]]], JSON_THROW_ON_ERROR),
        );
        $process->run();
        /** @var array{analyzed_files: list<string>, new_issues: list<array<string, mixed>>} $envelope */
        $envelope = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        // C references A, but not foo()
        $this->assertSame(['src/A.php', 'src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([['InaccessibleMethod', 'src/B.php', 'error']], self::summarize($envelope));
        // the answer every file that references A gives
        $this->assertStringContainsString('"verify":"same"', $process->getErrorOutput());
    }

    /**
     * Psalm checks the return type of a dependency where it is called, and reports it at the first call of the project
     */
    public function testAnIssueReportedOnceForAllCallsIsNotNewAtAnotherCall(): void
    {
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><extraFiles><directory name="lib" /></extraFiles>',
            self::CONFIG,
        ));
        mkdir($this->project . '/lib');
        file_put_contents(
            $this->project . '/lib/V.php',
            '<?php namespace Lib; class V { /** @return Missing */ public function get() { return $GLOBALS["x"]; } }',
        );
        $caller = '<?php namespace App; final class %s { public function f(\Lib\V $v): void { %s } }';
        $this->writeFiles([
            'A.php' => sprintf($caller, 'A', '$v->get();'),
            'B.php' => sprintf($caller, 'B', ''),
        ]);
        $this->recordReferences();

        [$code, $envelope] = $this->overlay(['src/B.php' => sprintf($caller, 'B', '$v->get();')]);

        $this->assertSame(['src/B.php'], $envelope['analyzed_files']);
        $this->assertSame([0, []], [$code, $envelope['new_issues']]);
    }

    public function testNotCheckedListsWhatTheConfigRuns(): void
    {
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<issueHandlers><ClassMustBeFinal errorLevel="suppress" /></issueHandlers></psalm>',
            self::CONFIG,
        ));
        $this->writeFiles(['A.php' => self::A, 'B.php' => self::B]);
        $this->recordReferences();

        [, $envelope] = $this->overlay(['src/A.php' => str_replace('public function', 'private function', self::A)]);

        $this->assertSame([], $envelope['not_checked']);
    }

    /**
     * The process has them as they are on disk
     */
    public function testAnOverlayCannotChangeTheConstantsAndClassAliasesOfAnAutoloadedFile(): void
    {
        $functions = '<?php namespace App;
            const LIMIT = 1;
            if (!defined("App\\\\MODE")) { define("App\\\\MODE", PHP_INT_SIZE); }
            class_alias(One::class, "App\\\\Alias");
            function helper(int $i): int { return $i; }';
        $this->writeFiles([
            'functions.php' => $functions,
            'One.php' => '<?php namespace App; final class One {}',
            'Two.php' => '<?php namespace App; final class Two {}',
        ]);
        $this->autoloadFunctions();
        $this->recordReferences();

        foreach ([
            ['LIMIT = 1', 'LIMIT = 2'],
            ['const LIMIT = 1;', ''],
            ['const LIMIT = 1;', 'const LIMIT = 1, MORE = 2;'],
            ['namespace App;', 'namespace Other;'],
            ['!defined', 'defined'],
            ['One::class', 'Two::class'],
        ] as [$search, $replace]) {
            file_put_contents($this->project . '/changed.php', str_replace($search, $replace, $functions));
            $this->assertSame('unsupported', $this->failure(['--overlay=src/functions.php=changed.php'])[0], $replace);
        }

        [$code, $envelope] = $this->overlay([
            'src/functions.php' => str_replace(['const', 'return $i'], ["// more\nconst", 'return "a"'], $functions),
        ]);
        $this->assertSame(2, $code);
        $this->assertSame([
            ['InvalidReturnStatement', 'src/functions.php', 'error'],
            ['InvalidReturnType', 'src/functions.php', 'error'],
        ], self::summarize($envelope));
    }

    /**
     * Each of the two alone has an answer
     */
    public function testAFreshProcessCannotForgetAClassOfAnAutoloadedFile(): void
    {
        $functions = '<?php namespace App; function helper(int $i): int { return $i; } final class X {}';
        $constant = '<?php namespace App; final class A { public const Y = 1; }';
        $this->writeFiles([
            'functions.php' => $functions,
            'A.php' => $constant,
            'C.php' => '<?php namespace App;
                final class C { public function g(object $o): bool { return $o instanceof X; } }',
        ]);
        $this->autoloadFunctions();
        $this->recordReferences();

        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--overlays-from=-', '--output-format=json', '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
            json_encode(['overlays' => [
                ['path' => 'src/functions.php', 'contents' => str_replace(' final class X {}', '', $functions)],
                ['path' => 'src/A.php', 'contents' => str_replace('Y = 1', 'Y = 2', $constant)],
            ]], JSON_THROW_ON_ERROR),
        );
        $process->run();

        $this->assertSame(255, $process->getExitCode(), $process->getErrorOutput());
        $this->assertSame('unsupported', self::decodeError($process->getOutput()), $process->getOutput());
        $this->assertStringContainsString('cannot remove the class app\\x from it', $process->getErrorOutput());
    }

    /**
     * A fresh process finds the overlay of the file, unlike one that Composer always loads
     */
    public function testAFreshProcessForgetsAClassOnlyAPluginLoads(): void
    {
        $constant = '<?php namespace App; final class A { public const Y = 1; }';
        $this->writeFiles([
            'X.php' => '<?php namespace App; final class X {}',
            'A.php' => $constant,
            'C.php' => '<?php namespace App;
                final class C { public function g(object $o): bool { return $o instanceof X; } }',
        ]);
        file_put_contents($this->project . '/LoadingPlugin.php', '<?php
            final class LoadingPlugin implements \Psalm\Plugin\PluginEntryPointInterface
            {
                public function __invoke(
                    \Psalm\Plugin\RegistrationInterface $registration,
                    ?SimpleXMLElement $config = null,
                ): void {
                    class_exists(\App\X::class);
                }
            }');
        file_put_contents(
            $this->project . '/composer.json',
            '{"autoload": {"psr-4": {"App\\\\": "src/"}, "classmap": ["LoadingPlugin.php"]}}',
        );
        self::newProcess(['composer', 'dump-autoload', '--quiet'], $this->project)->mustRun();
        file_put_contents($this->project . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><pluginClass class="LoadingPlugin"/></plugins></psalm>',
            self::CONFIG,
        ));
        $this->recordReferences();

        [$code, $envelope] = $this->overlay([
            'src/X.php' => '<?php namespace App; final class Z {}',
            'src/A.php' => str_replace('Y = 1', 'Y = 2', $constant),
        ]);

        $this->assertSame([['UndefinedClass', 'src/C.php', 'error']], self::summarize($envelope));
        $this->assertSame(2, $code);
    }

    /**
     * The dependents the reference index finds, and the files a change reaches without an edge
     *
     * @param array<string, string> $files
     * @param array<string, string> $overlays
     * @param list<array{string, string, string}> $expected type, file, severity
     * @param bool $whole_project whether the request asks for every project file
     */
    #[DataProvider('provideDependents')]
    public function testIssuesInDependentFiles(
        array $files,
        array $overlays,
        array $expected,
        bool $whole_project = false,
    ): void {
        $this->writeFiles($files);

        if (isset($files['functions.php'])) {
            $this->autoloadFunctions();
        }

        $this->recordReferences();

        [, $envelope] = $this->overlay($overlays, [], $whole_project);

        $this->assertSame($expected, self::summarize($envelope));
    }

    /**
     * @return iterable<string, array{0: array<string, string>, 1: array<string, string>,
     *     2: list<array{string, string, string}>, 3?: bool}>
     * @psalm-pure
     */
    public static function provideDependents(): iterable
    {
        $a = '<?php namespace App; class A { public function foo(): void {} public const Y = 10; }';

        yield 'caller in a trait' => [
            [
                'A.php' => $a,
                'T.php' => '<?php namespace App; trait T { public function viaTrait(A $a): void { $a->foo(); } }',
                'C.php' => '<?php namespace App; final class C { use T; }',
            ],
            ['src/A.php' => str_replace('public function foo', 'private function foo', $a)],
            [['InaccessibleMethod', 'src/T.php', 'error']],
        ];

        yield 'issue in an included file that another file including it has already' => [
            [
                'k.php' => '<?php echo strlen($x);',
                'a.php' => '<?php $x = []; require __DIR__ . "/k.php";',
                'b.php' => '<?php $x = ""; require __DIR__ . "/k.php";',
            ],
            ['src/b.php' => '<?php $x = []; require __DIR__ . "/k.php";'],
            [],
        ];

        // the scan reports them, which reads the files as they are on disk and then the overlays
        $scan_issues = [
            'A.php' => 'final class A { public function f(): int { return 1; } public function f(): int { return 2; } }',
            'DuplicateOfA.php' => 'final class A { public function g(): int { return 1; } }',
            'functions_twice.php' => 'function twice(): int { return 1; } function twice(): int { return 2; }',
            'E.php' => 'enum E: float { case One = 1.0; }',
            'Promoted.php' => 'final class Promoted { public int $p = 1; public function __construct(public int $p) {} }',
            'Alias.php' => 'use Countable as Alias; final class Alias {}',
            'Syntax.php' => 'final class Syntax { public function f(): int { return 1 } }',
        ];
        yield 'issues of the scan, on another line' => [
            array_map(static fn(string $code): string => '<?php namespace App; ' . $code, $scan_issues),
            array_combine(
                array_map(static fn(string $file): string => 'src/' . $file, array_keys($scan_issues)),
                array_map(static fn(string $code): string => "<?php namespace App;\n\n" . $code, $scan_issues),
            ),
            [],
        ];

        yield 'method body in an autoloaded file with functions' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }
                    abstract class Base { public function twice(int $i): int { return $i * 2; } }',
                'Child.php' => '<?php namespace App;
                    final class Child extends Base { public function f(): int { return helper(1); } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }
                    abstract class Base { public function twice(int $i): int { return $i * 3; } }'],
            [],
        ];

        $x = 'final class X { public function f(): int { return 1; } }';
        yield 'removed class that another file declares too' => [
            [
                'A.php' => '<?php namespace App; final class A {} ' . $x,
                'B.php' => '<?php namespace App; ' . $x,
                'C.php' => '<?php namespace App;
                    final class C { public function g(X $x): int { return $x->f(); } }',
            ],
            ['src/A.php' => '<?php namespace App; final class A {}'],
            [],
        ];

        yield 'removed class of an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; } ' . $x,
                'C.php' => '<?php namespace App;
                    final class C { public function g(): bool { return new \stdClass() instanceof X; } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }'],
            [['UndefinedClass', 'src/C.php', 'error']],
        ];

        yield 'constant expression of another class' => [
            [
                'A.php' => $a,
                'B.php' => '<?php namespace App; final class B { public const X = A::Y * 2; }',
                'D.php' => '<?php namespace App; final class D { public function f(): bool { return B::X === 20; } }',
            ],
            ['src/A.php' => str_replace('Y = 10', 'Y = 11', $a)],
            [['TypeDoesNotContainType', 'src/D.php', 'error']],
        ];

        $d = '<?php namespace App; final class D { public static function make(): E { return new E(); } }';
        foreach ([
            'signature of __invoke()' => [
                '{ public function __invoke(): string { return ""; } }',
                '{ public function __invoke(): int { return 1; } }',
                'callable',
                'callable(): string',
            ],
            'visibility of a property' => [
                '{ public int $p = 1; }',
                '{ protected int $p = 1; }',
                'object',
                'object{p: int}',
            ],
        ] as $name => [$old, $new, $native_type, $type]) {
            yield $name . ' of a class the file only gets from another one' => [
                [
                    'B.php' => '<?php namespace App; final class B { /** @return ' . $type . ' */
                        public function f(): ' . $native_type . ' { return D::make(); } }',
                    'D.php' => $d,
                    'E.php' => '<?php namespace App; final class E ' . $old,
                ],
                ['src/E.php' => '<?php namespace App; final class E ' . $new],
                [['InvalidReturnStatement', 'src/B.php', 'error'], ['InvalidReturnType', 'src/B.php', 'error']],
            ];
        }

        yield 'removed type of a property of a class the file only gets from another one' => [
            [
                'B.php' => '<?php namespace App; final class B { /** @return object{p: int} */
                    public function f(): object { return D::make(); } }',
                'D.php' => $d,
                'E.php' => '<?php namespace App; final class E { public int $p = 1; }',
            ],
            ['src/E.php' => '<?php namespace App; final class E { public $p = 1; }'],
            [
                ['MissingPropertyType', 'src/E.php', 'error'],
                ['MixedReturnTypeCoercion', 'src/B.php', 'error'],
                ['MixedReturnTypeCoercion', 'src/B.php', 'error'],
            ],
        ];

        yield 'imported type alias' => [
            [
                'A.php' => '<?php namespace App; /** @psalm-type TA = array{a: int} */ final class A {}',
                'Imp.php' => '<?php namespace App;
                    /** @psalm-import-type TA from A */
                    final class Imp {
                        /** @param TA $x */
                        public function f(array $x): int { return $x["a"]; }
                    }',
            ],
            ['src/A.php' => '<?php namespace App; /** @psalm-type TA = array{a: string} */ final class A {}'],
            [['InvalidReturnStatement', 'src/Imp.php', 'error'], ['InvalidReturnType', 'src/Imp.php', 'error']],
        ];

        yield 'function signature, whole project' => [
            [
                'functions.php' => '<?php namespace App; function helper(int $i): int { return $i; }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): int { return helper(1); } }',
            ],
            ['src/functions.php' => '<?php namespace App; function helper(int $i): string { return (string) $i; }'],
            [['InvalidReturnStatement', 'src/UseFn.php', 'error'], ['InvalidReturnType', 'src/UseFn.php', 'error']],
            true,
        ];

        // the process has loaded the file as it is on disk: what the overlay removes is not taken from it
        yield 'function removed from an autoloaded file' => [
            [
                'functions.php' => '<?php
                    if (!function_exists("windows_os")) { function windows_os(): bool { return false; } }
                    if (!function_exists("unix_os")) { function unix_os(): bool { return true; } }',
                'UseFn.php' => '<?php namespace App; final class UseFn { public function f(): bool { return windows_os(); } }',
            ],
            ['src/functions.php' => '<?php
                    if (!function_exists("unix_os")) { function unix_os(): bool { return true; } }'],
            [['MixedReturnStatement', 'src/UseFn.php', 'error'], ['UndefinedFunction', 'src/UseFn.php', 'error']],
        ];

        yield 'first-class callables in an ordinary and an autoloaded file' => [
            [
                'functions.php' => '<?php namespace App; function helper(string $s): int { return (strlen(...))($s); }',
                'A.php' => '<?php namespace App; final class A { public function f(): int { return (strlen(...))("a"); } }',
            ],
            [
                'src/functions.php' => '<?php namespace App;
                    function helper(string $s): int { return (strlen(...))($s . "x"); }',
                'src/A.php' => '<?php namespace App;
                    final class A { public function f(): int { return (strlen(...))("b"); } }',
            ],
            [],
        ];

        yield 'new declaration resolves an undefined reference' => [
            [
                'A.php' => $a,
                'UsesMissing.php' => '<?php namespace App;
                    final class UsesMissing {
                        /** @psalm-suppress UndefinedClass, MixedInferredReturnType, MixedReturnStatement */
                        public function f(): int { return Missing::bar(); }
                    }',
            ],
            ['src/A.php' => $a . ' final class Missing { public static function bar(): string { return ""; } }'],
            [['InvalidReturnStatement', 'src/UsesMissing.php', 'error'], ['InvalidReturnType', 'src/UsesMissing.php', 'error']],
        ];

        yield 'property set in the parent constructor' => [
            [
                'P.php' => '<?php namespace App;
                    abstract class P {
                        public function __construct() { $this->configure(); }
                        abstract protected function configure(): void;
                    }',
                'Ch.php' => '<?php namespace App;
                    final class Ch extends P {
                        public int $x;
                        protected function configure(): void { $this->x = 1; }
                    }',
            ],
            ['src/P.php' => '<?php namespace App;
                    abstract class P {
                        public function __construct() {}
                        abstract protected function configure(): void;
                    }'],
            [['PropertyNotSetInConstructor', 'src/Ch.php', 'error']],
        ];

        // the condition stays true once nothing the call reaches writes the property
        $e = '<?php namespace App;
            final class E {
                public ?int $p = 1;
                public function reset(): void { $this->p = null; }
                public function bump(): void { $this->reset(); }
            }';
        $f = '<?php namespace App;
            final class F {
                public function f(E $e): void {
                    if ($e->p !== null) {
                        $e->bump();
                        if ($e->p !== null) { echo "x"; }
                    }
                }
            }';

        yield 'call of a method removed' => [
            ['E.php' => $e, 'F.php' => $f],
            ['src/E.php' => str_replace('$this->reset();', '', $e)],
            [['RedundantCondition', 'src/F.php', 'error']],
        ];

        $e = str_replace('$this->reset();', 'abs(1); ucfirst($this);', $e);

        yield 'call removed to a function of the project named like a builtin' => [
            [
                'functions.php' => '<?php namespace App; function ucfirst(E $e): void { $e->p = null; }',
                'E.php' => $e,
                'F.php' => $f,
            ],
            ['src/E.php' => str_replace('ucfirst($this);', '', $e)],
            [['RedundantCondition', 'src/F.php', 'error']],
        ];

        // the condition reads the default of value(), which B does not name
        $a = '<?php namespace App;
            /** @psalm-immutable */
            final class A {
                public function __construct(private bool $state) {}
                /**
                 * @template T
                 * @param T $x
                 * @return T
                 */
                public function value(mixed $x = null): mixed { return $x; }
                /** @psalm-assert-if-true !null $this->value() */
                public function present(): bool { return $this->state; }
                /** @psalm-assert-if-true null $this->value() */
                public function missing(): bool { return $this->state; }
            }';

        yield 'parameter default of a method an assertion names' => [
            [
                'A.php' => $a,
                'B.php' => '<?php namespace App;
                    function test(A $a): int {
                        if ($a->present()) { return 1; }
                        if ($a->missing()) { return 2; }
                        return 3;
                    }',
            ],
            ['src/A.php' => str_replace('$x = null', '$x = 1', $a)],
            [['RedundantCondition', 'src/B.php', 'error']],
        ];

        yield 'variable of a file included through another' => [
            [
                'k.php' => '<?php $x = "a";',
                'j.php' => '<?php require __DIR__ . "/k.php";',
                'i.php' => '<?php require __DIR__ . "/j.php"; echo strlen($x);',
            ],
            ['src/k.php' => '<?php $x = [];'],
            [['InvalidArgument', 'src/i.php', 'error']],
        ];
    }
}

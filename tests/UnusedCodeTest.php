<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\BeforeAddIssueInterface;
use Psalm\Plugin\EventHandler\Event\BeforeAddIssueEvent;
use Psalm\Plugin\EventHandler\Event\MethodExistenceProviderEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\Capabilities;

use function array_column;
use function array_keys;
use function array_map;
use function getcwd;
use function ksort;
use function preg_quote;
use function sort;
use function str_contains;
use function strrchr;
use function substr;

use const DIRECTORY_SEPARATOR;

final class UnusedCodeTest extends TestCase
{
    protected ProjectAnalyzer $project_analyzer;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_analyzer->getCodebase()->reportUnusedCode();
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
    }

    /**
     * @param array<string> $ignored_issues
     */
    #[DataProvider('providerValidCodeParse')]
    public function testValidCode(string $code, array $ignored_issues = [], string $php_version = '8.0'): void
    {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            $code,
        );

        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        foreach ($ignored_issues as $error_level) {
            $this->project_analyzer->getCodebase()->config->setCustomErrorLevel($error_level, Config::REPORT_SUPPRESS);
        }

        $this->analyzeFile($file_path, new Context(), false);

        $this->project_analyzer->consolidateAnalyzedData();

        IssueBuffer::processUnusedSuppressions($this->project_analyzer->getCodebase()->file_provider);
    }

    /**
     * @param array<string> $error_levels
     */
    #[DataProvider('providerInvalidCodeParse')]
    public function testInvalidCode(
        string $code,
        string $error_message,
        array $error_levels = [],
        ?string $php_version = null,
    ): void {
        if (str_contains($this->getTestName(), 'SKIPPED-')) {
            $this->markTestSkipped();
        }

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/\b' . preg_quote($error_message, '/') . '\b/');

        $file_path = self::$src_dir_path . 'somefile.php';

        foreach ($error_levels as $error_level) {
            $this->project_analyzer->getCodebase()->config->setCustomErrorLevel($error_level, Config::REPORT_SUPPRESS);
        }

        if ($php_version !== null) {
            $this->project_analyzer->setPhpVersion($php_version, 'tests');
        }

        $this->addFile(
            $file_path,
            $code,
        );

        $this->analyzeFile($file_path, new Context(), false);

        $this->project_analyzer->consolidateAnalyzedData();

        IssueBuffer::processUnusedSuppressions($this->project_analyzer->getCodebase()->file_provider);
    }

    public function testMarkAllNonInternalCodeAsApi(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->mark_all_non_internal_code_as_api = true;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace Lib;

                class Client {
                    public int $state = 0;
                    protected int $prot = 0;
                    /** @internal */
                    public int $internalState = 0;

                    public function send(): void {
                        $this->encode();
                        new Helper();
                    }
                    protected function hook(): void {}
                    private function encode(): void {}
                    private function unused(): void {}
                    /** @internal */
                    public function reset(): void {}
                }

                final class FinalClient {
                    protected function prot(): void {}
                }

                interface Contract {
                    public function run(): void;
                }

                trait Reusable {
                    public function reuse(): void {}
                }

                /** @internal */
                final class Helper {
                    public function unusedHelperMethod(): void {}
                }

                /** @internal */
                final class UnusedHelper {}

                /** @psalm-internal Lib */
                final class UnusedPsalmInternalHelper {}

                /** @internal */
                class NonFinalHelper {}

                /** @internal */
                abstract class InternalBase {
                    public function inherited(): void {}
                }

                class Child extends InternalBase {}

                /** @api */
                final class ExplicitApi {
                    public function api(): void {}
                    /** @internal */
                    public function internalMethod(): void {}
                }

                /** @internal */
                final class InternalWithApiMethod {
                    /** @api */
                    public function api(): void {}
                }

                new InternalWithApiMethod();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                ['UnusedMethod', 16],
                ['PossiblyUnusedMethod', 18],
                ['PossiblyUnusedProperty', 8],
                ['ClassMustBeFinal', 4],
                ['PossiblyUnusedMethod', 22],
                ['PossiblyUnusedMethod', 35],
                ['UnusedClass', 39],
                ['UnusedClass', 42],
                ['UnusedClass', 45],
                ['ClassMustBeFinal', 45],
                ['PossiblyUnusedMethod', 49],
                ['ClassMustBeFinal', 52],
                ['PossiblyUnusedMethod', 58],
            ],
            array_map(
                static fn(IssueData $issue): array => [$issue->type, $issue->line_from],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMarkAllNonInternalCodeAsApiSkipsCodeTheLibraryDoesNotShip(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->mark_all_non_internal_code_as_api = true;
        // Psalm's composer.json autoloads Psalm\Tests\ from tests/ for development only
        $test_file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';
        $src_file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $test_file_path,
            '<?php
                namespace Psalm\Tests;

                final class Helper {}',
        );
        $this->addFile(
            $src_file_path,
            '<?php
                namespace Lib;

                final class Client {}',
        );
        $this->analyzeFile($test_file_path, new Context(), false);
        $this->analyzeFile($src_file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            ['UnusedClass'],
            array_column(IssueBuffer::getIssuesDataForFile($test_file_path), 'type'),
        );
        $this->assertSame([], IssueBuffer::getIssuesDataForFile($src_file_path));
    }

    public function testUnusedDocblockParamIsLocatedOnItsName(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            "<?php\n"
            . "/**\n"
            . " * @param int \$b\n"
            . " */\n"
            . "\$f = function (string \$a): void { echo \$a; };\n"
            . "\$f('x');\n"
            . "/** @param int \$c */\n"
            . "\$g = fn(string \$a): string => \$a;\n"
            . "echo \$g('x');\n"
            . "/**\n"
            . " * @param int \$d\tdescription\n"
            . " */\n"
            . "function h(string \$a): void { echo \$a; }\n"
            . "h('x');\n",
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'UnusedDocblockParam') {
                $issues[] = $issue->line_from . ':' . $issue->column_from . '-' . $issue->column_to
                    . ' ' . $issue->selected_text;
            }
        }

        $this->assertSame(['3:15-17 $b', '7:16-18 $c', '11:15-17 $d'], $issues);
    }

    public function testExpressionsWithoutEffectAreReportedUnused(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Text {
                    public string $value = "";

                    public function __toString(): string {
                        return $this->value;
                    }
                }

                /**
                 * @param ArrayAccess<string, int> $access
                 * @param array<string, int> $map
                 * @param list<Text> $texts
                 */
                function f(
                    Text $text,
                    array $texts,
                    ?Text $maybe_text,
                    ArrayAccess $access,
                    array $map,
                    string $s,
                    int $i,
                    bool $b,
                    mixed $m,
                ): void {
                    $text . "!";
                    $text == "a";
                    $texts == ["a"];
                    "{$text}";
                    $access["k"];
                    isset($access["k"]);
                    $m + 1;
                    @$s;
                    $b or die();
                    $b || throw new Exception();
                    $text->value;
                    $i++;
                    (int) $s;
                    fn(): int => 1;
                    $b && $i + 1;

                    $s;
                    $map["k"];
                    $s[0];
                    $i + 1;
                    -$i;
                    $s === "a";
                    $maybe_text ?? $text;
                    $b ? $text : null;
                    $text instanceof Text;
                    [$i, "k" => $s];
                    isset($map["k"]);
                    empty($s);
                    !$text;
                    Text::class;
                    PHP_EOL;
                }

                $x = 1;
                $x;',
        );
        $this->analyzeFile($file_path, new Context(), false);

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'UnusedExpression') {
                $issues[] = $issue->selected_text;
            }
        }

        $this->assertSame(
            [
                '$b && $i + 1',
                '$s',
                '$map["k"]',
                '$s[0]',
                '$i + 1',
                '-$i',
                '$s === "a"',
                '$maybe_text ?? $text',
                '$b ? $text : null',
                '$text instanceof Text',
                '[$i, "k" => $s]',
                'isset($map["k"])',
                'empty($s)',
                '!$text',
                'Text::class',
                'PHP_EOL',
                '$x',
            ],
            $issues,
        );
    }

    public function testSeesClassesUsedAfterUnevaluatedCodeIssue(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                if (rand(0, 1)) {
                    throw new Exception("foo");
                    echo "bar";
                } else {
                    $f = new Foo();
                    $f->bar();
                }

                final class Foo {
                    function bar(): void{
                        echo "foo";
                    }
                }
            ',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(1, IssueBuffer::getErrorCount());
        $issue = IssueBuffer::getIssuesDataForFile($file_path)[0];
        $this->assertSame('UnevaluatedCode', $issue->type);
        $this->assertSame(4, $issue->line_from);
    }

    public function testAFixableIssueOfALoopBodyStaysFixable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function int(): int {
                    return 1;
                }

                /** @param list<int> $ints */
                function f(array $ints): void {
                    foreach ($ints as $_) {
                        /** @var int $a */
                        $a = int();
                        echo $a;
                    }
                }
            ',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issue = IssueBuffer::getIssuesDataForFile($file_path)[0];
        $this->assertSame('UnnecessaryVarAnnotation', $issue->type);
        $this->assertTrue($issue->is_fixable);
    }

    public function testFiberSuspendIsUsed(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $config->remember_property_assignments_after_call = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class AliasCache
                {
                    /** @var array<string, string> */
                    private array $aliases = [];

                    public function load(string $path): string
                    {
                        if (isset($this->aliases[$path])) {
                            return $this->aliases[$path];
                        }

                        Fiber::suspend("waiting");

                        if (isset($this->aliases[$path])) {
                            return $this->aliases[$path];
                        }

                        return $path;
                    }

                    public function set(string $path, string $alias): void
                    {
                        $this->aliases[$path] = $alias;
                    }
                }

                $cache = new AliasCache();
                $fiber = new Fiber(static function () use ($cache): void {
                    echo $cache->load("/node/1");
                });
                $fiber->start();
                $cache->set("/node/1", "/about");
                $fiber->resume();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame([], array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from,
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    public function testUnusedMembersThatPsalterCanRemoveAreFixable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $event_handler = new class implements BeforeAddIssueInterface
        {
            /** @var array<string, bool> */
            public static array $fixable = [];

            #[Override]
            public static function beforeAddIssue(BeforeAddIssueEvent $event): ?bool
            {
                $issue = $event->getIssue();
                $type = substr((string) strrchr($issue::class, '\\'), 1);
                self::$fixable[$type . ' ' . $issue->code_location->getSelectedText()] = $event->isFixable();

                return null;
            }
        };
        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))
            ->registerHooksFromClass($event_handler::class);

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public int $public_property = 0;
                    private int $private_property = 0;

                    public function publicMethod(): void {}
                    private function privateMethod(): void {}
                }

                final class C {
                    public int $used = 0; public int $same_line = 0;

                    public function __construct(public int $promoted = 0) {}

                    public function getUsed(): int { return $this->used; } private function sameLineMethod(): void {}
                }

                final class D { public int $one_line = 0; }

                final class B {
                    public int $fetched_property = 0;
                }

                /** @return mixed */
                function f(B $b, string $name) {
                    return $b->$name;
                }

                final class E {
                    private function __construct(int $x) { echo $x; }

                    public static function make(): void {}
                }

                final class F {
                    public function __construct(int $x) { echo $x, $this->calledByConstructor(); }

                    public static function make(): void {}

                    public function calledByConstructor(): int { return 1; }
                }

                new A();
                echo (new C())->used, (new C())->getUsed();
                new D();
                E::make();
                F::make();
            ',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $fixable = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $fixable[$issue->type . ' ' . $issue->selected_text] = $issue->is_fixable;
        }
        ksort($fixable);

        $this->assertSame(
            [
                'PossiblyUnusedMethod __construct' => false,
                'PossiblyUnusedMethod calledByConstructor' => false,
                'PossiblyUnusedMethod publicMethod' => true,
                'PossiblyUnusedProperty $fetched_property' => false,
                'PossiblyUnusedProperty $one_line' => false,
                'PossiblyUnusedProperty $promoted' => false,
                'PossiblyUnusedProperty $public_property' => true,
                'PossiblyUnusedProperty $same_line' => false,
                'UnusedConstructor __construct' => false,
                'UnusedMethod privateMethod' => true,
                'UnusedMethod sameLineMethod' => false,
                'UnusedProperty $private_property' => true,
            ],
            $fixable,
        );

        ksort($event_handler::$fixable);
        $this->assertSame($fixable, $event_handler::$fixable);
    }

    public function testAFixableIssueOfTheBodyOfALoopOverNeverStaysFixable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function int(): int {
                    return 1;
                }

                /** @return list<never> */
                function nothing(): array {
                    return [];
                }

                function f(): void {
                    foreach (nothing() as $item) {
                        /** @var int $a */
                        $a = int();
                        echo $a, count($item);
                    }
                }
            ',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issue = IssueBuffer::getIssuesDataForFile($file_path)[0];
        $this->assertSame('UnnecessaryVarAnnotation', $issue->type);
        $this->assertTrue($issue->is_fixable);
    }

    public function testTheArgumentsOfACallOfAMissingClassAreNotAnalysed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                Missing::call($undefined);',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            ['UndefinedClass'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testOnlyTheOtherUnusedCodeIsReportedWithoutUnusedVariables(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getCodebase()->find_unused_variables = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public function f(int $used, int $unused): int {
                        $variable = 5;
                        return $used;
                    }

                    public function neverCalled(): void {}
                }

                class B {
                    public function f(int $used, int $unused): int {
                        return $used;
                    }
                }

                final class C extends B {}

                echo (new A())->f(1, 2) + (new C())->f(1, 2);

                final class Pure {
                    /** @psalm-mutation-free */
                    public function get(): int {
                        return 1;
                    }

                    /** @psalm-pure */
                    public static function make(): int {
                        return 1;
                    }
                }

                function g(Pure $pure): int {
                    strlen("a");
                    $pure->get();
                    Pure::make();
                    new Exception("not thrown");
                    /** @var int $b */
                    $b = $pure->get() + Pure::make();
                    return $b;
                    echo "unreachable";
                }

                /** @return Generator<int, int> */
                function h(int $a): Generator {
                    /** @var int $a */
                    yield $a;
                }

                g(new Pure());
                foreach (h(1) as $a) {
                    echo $a;
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                'UnusedFunctionCall',
                'UnusedMethodCall',
                'UnusedMethodCall',
                'UnusedMethodCall',
                'UnnecessaryVarAnnotation',
                'UnevaluatedCode',
                'UnnecessaryVarAnnotation',
                'PossiblyUnusedMethod',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testParamsOfAFunctionWhoseAnalysisStoppedAtAMissingClassAreNotReportedUnused(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function pm_form_page(bool $replyto, string $userid): void {
                    if ($replyto) {
                        $userid = "a";
                        User::lookup_id($userid);
                    } elseif ($userid) {
                        User::lookup_id($userid);
                    }
                }

                function unused(int $unused): void {
                    echo 1;
                }

                final class C {
                    private function stops(int $first, int $second): void {
                        if ($first) {
                            Missing::call();
                        }

                        echo $second;
                    }

                    public function run(): void {
                        $this->stops(1, 2);

                        $closure = function (int $first, int $second): void {
                            if ($first) {
                                Missing::call();
                            }

                            echo $second;
                        };
                        $closure(1, 2);
                    }
                }

                (new C())->run();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from;
        }

        $this->assertSame(
            [
                'UndefinedClass 5',
                'UnanalyzedCode 7',
                'UnusedParam 11',
                'UndefinedClass 18',
                'UnanalyzedCode 21',
                'UndefinedClass 29',
                'UnanalyzedCode 32',
            ],
            $issues,
        );
    }

    public function testTheArgumentsOfACallOfAMissingClassAreNotAnalysedWhenItsIssueIsSuppressed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('UndefinedClass', Config::REPORT_SUPPRESS);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                Missing::call($undefined);',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testACallThroughACircularInheritanceReferencesTheMethodOfEveryParent(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface K { public function k(): int; }
                interface J2 extends I2 {}
                interface I2 extends J2, K {}

                final class Caller {
                    public function f(J2 $j): int {
                        return $j->k();
                    }
                }

                /** @var J2 $j */
                $j = null;
                echo (new Caller())->f($j);',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            ['CircularReference'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );

        $references = $this->project_analyzer->getCodebase()->code_use_graph->getAllReferences();

        foreach (['j2', 'i2', 'k'] as $interface) {
            $this->assertSame(['func caller::f' => true], $references['return ' . $interface . '::k'] ?? null);
        }
    }

    public function testTheTaintsOfTheMethodAClassInheritsDoNotUseTheClass(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->trackTaintedInputs();
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                abstract class Greeting {
                    public function greet(): void {
                        echo static::word();
                        if (method_exists($this, "sign")) { $this->sign(); }
                    }
                    protected static function word(): string { return "hello"; }
                }
                final class Unused extends Greeting {
                    protected static function word(): string { return "bye"; }
                    public function run(): void { $this->greet(); }
                }
                final class Used extends Greeting {
                    public function sign(): void { echo "me"; }
                }
                (new Used())->greet();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $unused = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if (str_contains($issue->type, 'Unused')) {
                $unused[] = $issue->type . ' ' . $issue->line_from;
            }
        }

        $this->assertSame(['UnusedClass 9'], $unused);
    }

    /**
     * With taints, the constructor of the parent is analyzed once more for `Leaf` at the first call that needs it: in
     * `LeafFactory`, or while the constructor of `Leaf` is followed
     */
    public function testUnusedClassesDoNotDependOnWhereAnInheritedConstructorIsFirstCalled(): void
    {
        $config = $this->project_analyzer->getConfig();
        $config->throw_exception = false;
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->find_unused_variables = true;
        $this->project_analyzer->trackTaintedInputs();

        $files = [];
        foreach (['FactoryFirst', 'FactoryLast'] as $namespace) {
            $factory = '
                final class LeafFactory {
                    public static function get(): Leaf { return new Leaf("a"); }
                }';
            $leaf = '
                final class Leaf extends Base {
                    protected function make(): object { return $this->name === "a" ? new Leaf("b") : new \stdClass(); }
                }';
            $files[$namespace] = self::$src_dir_path . $namespace . '.php';

            $this->addFile(
                $files[$namespace],
                '<?php
                namespace ' . $namespace . ';

                abstract class Base {
                    protected string $name;
                    protected object $made;

                    public function __construct(string $name) {
                        $this->name = $name;
                        $this->made = $this->make();
                    }

                    abstract protected function make(): object;

                    public function made(): object { return $this->made; }
                }' . ($namespace === 'FactoryFirst' ? $factory . $leaf : $leaf . $factory) . '
                final class UsedLeaf extends Base {
                    protected function make(): object { return new \stdClass(); }
                }
                echo get_class((new UsedLeaf("a"))->made());',
            );
            $this->analyzeFile($files[$namespace], new Context(), false);
        }

        $this->project_analyzer->consolidateAnalyzedData();

        foreach ($files as $namespace => $file_path) {
            $unused_classes = [];
            foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
                if ($issue->type === 'UnusedClass') {
                    $unused_classes[] = $issue->message;
                }
            }

            sort($unused_classes);

            $this->assertSame([
                'Class ' . $namespace . '\Leaf is never used',
                'Class ' . $namespace . '\LeafFactory is never used',
            ], $unused_classes);
        }
    }

    public function testDeadDirectCallDoesNotTriggerUnusedReturnOnLiveOverride(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel(
            'PossiblyUnusedMethod',
            Config::REPORT_INFO,
        );
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface I {
                    /** @psalm-suppress PossiblyUnusedReturnValue */
                    public function value(): int;
                }

                final class A implements I {
                    public function value(): int {
                        return 1;
                    }
                }

                final class B {
                    public function dead(A $a): void {
                        $a->value();
                    }
                }

                function consume(I $i): void {
                    $i->value();
                }

                consume(new A());
                new B();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [],
            $this->project_analyzer->getCodebase()->code_use_graph->getUsedReferencingNodes(
                CodeUseGraph::functionLikeNode('a::value'),
                CodeUseGraph::EDGE_USE,
            ),
        );
        self::assertSame(
            ['PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testDynamicMethodCallDoesNotMakeItsDependenciesDefinitelyUnused(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Controller {
                private string $greeting = "hello";

                public function actionIndex(): string {
                    return $this->formatGreeting();
                }

                private function formatGreeting(): string {
                    return $this->greeting;
                }
            }
            $controller = new Controller();
            $action = "action" . ucfirst((string) getenv("ACTION"));
            if (method_exists($controller, $action)) {
                echo (string) $controller->$action();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testCallAfterMethodExistsMayUseTheMethod(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            abstract class Base {
                public static function make(): self {
                    return new Child();
                }
            }
            final class Child extends Base {
                public static function onObject(): void {}
                public static function staticOnObject(): void {}
                public static function onClassString(): void {}
                public static function never(): void {}
            }

            $base = Base::make();
            if (method_exists($base, "onObject")) {
                $base->onObject();
            }
            if (method_exists($base, "staticOnObject")) {
                $base::staticOnObject();
            }
            $class = get_class($base);
            if (method_exists($class, "onClassString")) {
                $class::onClassString();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            [
                'Cannot find explicit calls to method Child::onObject (but did find some potential callers)',
                'Cannot find explicit calls to method Child::staticOnObject (but did find some potential callers)',
                'Cannot find explicit calls to method Child::onClassString (but did find some potential callers)',
                'Cannot find any calls to method Child::never',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testDynamicCallableKeepsReferencedPropertyAlive(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Endpoint {
                private string $token = "ok";

                public function handle(): string {
                    return $this->token;
                }
            }
            $endpoint = new Endpoint();
            $action = (string) getenv("ACTION");
            if (method_exists($endpoint, $action)) {
                echo (string) call_user_func([$endpoint, $action]);
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testDynamicCallThroughBaseClassKeepsSubclassPropertyAlive(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            class Base {
                public function dispatch(string $method): void {
                    if (method_exists($this, $method)) {
                        $this->$method();
                    }
                }
            }
            final class Derived extends Base {
                private string $secret = "ok";

                public function action(): void {
                    echo $this->secret;
                }
            }
            (new Derived())->dispatch((string) getenv("ACTION"));');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testUnreachableDynamicCallDoesNotPreserveDeadProperty(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_SUPPRESS);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Controller {
                private string $greeting = "hello";

                public function actionIndex(): string {
                    return $this->greeting;
                }

                public function unusedDispatcher(string $method): void {
                    $this->$method();
                }
            }
            new Controller();');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['UnusedProperty'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testDynamicCallDoesNotReachPrivateMethodsFromOutsideTheClass(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Controller {
                private string $greeting = "hello";

                public function actionIndex(): string {
                    return $this->greeting;
                }

                private function notCallable(): void {}
            }
            $controller = new Controller();
            $action = "action" . ucfirst((string) getenv("ACTION"));
            if (method_exists($controller, $action)) {
                $controller->$action();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($issues);
        self::assertSame(['PossiblyUnusedMethod', 'UnusedMethod'], $issues);
    }

    public function testSpeculativelyReachableClassStillReportsUnusedMembers(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Worker {
                public function used(): string { return "ok"; }
                public function unused(): void {}
            }
            final class DynamicDispatcher {
                public function action(): void {
                    echo (new Worker())->used();
                }
            }
            $dispatcher = new DynamicDispatcher();
            $method = (string) getenv("ACTION");
            if (method_exists($dispatcher, $method)) {
                $dispatcher->$method();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = IssueBuffer::getIssuesDataForFile($file_path);
        self::assertNotContains('UnusedClass', array_column($issues, 'type'));
        self::assertContains('Cannot find any calls to method Worker::unused', array_column($issues, 'message'));
    }

    public function testDynamicCallOnSubclassWithInheritedPrivateMethod(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        // Base::secret appears in Child without being declared there, as it is private
        $this->addFile($file_path, '<?php
            abstract class Base {
                private string $value = "ok";

                public function run(): string {
                    return $this->secret();
                }

                private function secret(): string {
                    return $this->value;
                }
            }
            final class Child extends Base {
                public function action(): void {}
            }
            $child = new Child();
            echo $child->run();
            $method = (string) getenv("ACTION");
            if (method_exists($child, $method)) {
                $child->$method();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['Cannot find explicit calls to method Child::action (but did find some potential callers)'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testDynamicCallsOfInheritedMethodsAreCollectedForTheParentOnly(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            trait T { public function b(): void {} }
            trait U { public function c(): void {} }
            class P {
                use T;
                use U { c as protected; }
                public function a(): void {}
                private function p(): void {}
            }
            class C extends P { public function own(): void {} }
            class D extends P { use T; public function a(): void {} }');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();

        $names = ['p::' => ['P::run' => true, 'outside' => true], 'c::' => ['C::run' => true]];
        // the calls on C are possible only if it is reached, whether or not P is
        $calls = $codebase->classlikes->getPotentialDynamicMethodCalls($names);
        self::assertEqualsCanonicalizing(
            ['func c::own', 'func p::a', 'func t::b', 'func u::c'],
            self::getDynamicCallees($calls, 'func p::run', 'class c'),
        );

        $codebase->code_use_graph->addEdge('class c', 'class p');
        $codebase->code_use_graph->addEdge('class d', 'class p');
        $calls = $codebase->classlikes->getPotentialDynamicMethodCalls($names);

        self::assertEqualsCanonicalizing(
            ['func p::a', 'func p::p', 'func t::b', 'func u::c'],
            self::getDynamicCallees($calls, 'func p::run', 'class p'),
        );
        // P has c() as protected
        self::assertEqualsCanonicalizing(['func c::own', 'func u::c'], self::getDynamicCallees($calls, 'func p::run', 'class c'));
        self::assertEqualsCanonicalizing(
            ['func d::a', 'func t::b', 'func u::c'],
            self::getDynamicCallees($calls, 'func p::run', 'class d'),
        );
        // C::run() calls methods on C only, the inherited ones included
        self::assertEqualsCanonicalizing(
            ['func c::own', 'func p::a', 'func p::p', 'func t::b', 'func u::c'],
            self::getDynamicCallees($calls, 'func c::run', 'class c'),
        );
    }

    public function testDynamicCallsOfAConstructorNamedLikeAClassAreCollectedForTheClassInheritingItsIds(): void
    {
        // before PHP 8 such a method is the constructor, with ids of its own
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            class O { private function __construct() {} }
            class P extends O {}
            class C extends P { public function c(): void {} }
            class G { public function __construct() {} }
            class H extends G { protected function h(): void {} }
            class I extends H {}');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();
        $codebase->code_use_graph->addEdge('class p', 'class o');
        $codebase->code_use_graph->addEdge('class c', 'class p');
        $codebase->code_use_graph->addEdge('class h', 'class g');
        $codebase->code_use_graph->addEdge('class i', 'class h');

        $calls = $codebase->classlikes->getPotentialDynamicMethodCalls([
            'p::' => ['outside' => true],
            'h::' => ['outside' => true],
        ]);

        self::assertContains(
            'func o::__construct',
            self::getDynamicCallees($calls, CodeUseGraph::PUBLIC_API, 'class c'),
        );
        self::assertSame([], self::getDynamicCallees($calls, CodeUseGraph::PUBLIC_API, 'class h'));
        self::assertContains(
            'func g::__construct',
            self::getDynamicCallees($calls, CodeUseGraph::PUBLIC_API, 'class i'),
        );
    }

    public function testPublicMethodsReachedByADynamicNameAreStoredOnceForAllTheCallers(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            class P {
                public function a(): void {}
                protected function b(): void {}
                private function c(): void {}
            }
            class C extends P { public function d(): void {} }');
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanFiles();

        $calls = $codebase->classlikes->getPotentialDynamicMethodCalls([
            'p::' => ['X::x' => true, 'Y::y' => true, 'P::run' => true, 'outside' => true, 'V::' => true],
            'd' => ['X::x' => true],
            'unknown' => ['X::x' => true],
        ]);

        $p_node = 'dynamic-name p::';
        $d_node = 'dynamic-name d';

        self::assertEquals(
            [
                $p_node => [
                    'class p' => ['func p::a' => true],
                    'class c' => ['func p::a' => true, 'func c::d' => true],
                ],
                $d_node => ['class c' => ['func c::d' => true]],
                'func x::x' => [CodeUseGraph::PUBLIC_API => [$p_node => true, $d_node => true]],
                'func y::y' => [CodeUseGraph::PUBLIC_API => [$p_node => true]],
                'func p::run' => [
                    'class p' => ['func p::b' => true, 'func p::c' => true],
                    'class c' => ['func p::b' => true],
                    CodeUseGraph::PUBLIC_API => [$p_node => true],
                ],
                CodeUseGraph::PUBLIC_API => [CodeUseGraph::PUBLIC_API => [$p_node => true]],
                'class v' => [CodeUseGraph::PUBLIC_API => [$p_node => true]],
            ],
            $calls,
        );
    }

    /**
     * The methods of a class $caller may call by a dynamic name, whether they are stored for it or for the name
     *
     * @param array<string, array<string, array<string, true>>> $calls
     * @return list<string>
     * @psalm-pure
     */
    private static function getDynamicCallees(array $calls, string $caller, string $class_node): array
    {
        $callees = $calls[$caller][$class_node] ?? [];
        foreach ($calls[$caller][CodeUseGraph::PUBLIC_API] ?? [] as $name_node => $_) {
            $callees += $calls[$name_node][$class_node] ?? [];
        }

        return array_keys($callees);
    }

    public function testNumericMethodNameGivenAsACallable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        // PHP makes the name an int key where it is recorded
        $this->addFile($file_path, '<?php
            final class A {
                public function show(): void {}
            }

            /** @param callable $c */
            function call($c): void { $c(); }

            /** @param mixed $c */
            function callNumeric($c): void { call([$c, "404"]); }

            callNumeric(new A());');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertContains(
            'Cannot find any calls to method A::show',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testUnusedCallerWithADynamicNameDoesNotReachWhatAnotherOneCalls(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class A {
                private string $a = "a";
                public function showA(): string { return $this->a; }
            }
            final class B {
                private string $b = "b";
                public function showB(): string { return $this->b; }
            }
            final class Callers {
                public function first(A $a, string $name): void { $a->$name(); }
                public function second(A $a, string $name): void { $a->$name(); }
                public function unused(B $b, string $name): void { $b->$name(); }
            }
            new B();
            (new Callers())->first(new A(), (string) getenv("ACTION"));
            (new Callers())->second(new A(), (string) getenv("ACTION"));');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $messages = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');
        sort($messages);
        self::assertSame(
            [
                'Cannot find any calls to method Callers::unused',
                'Cannot find any references to private property B::$b',
                'Cannot find explicit calls to method A::showA (but did find some potential callers)',
                'Cannot find explicit calls to method B::showB (but did find some potential callers)',
            ],
            $messages,
        );
    }

    public function testInheritedMethodsKeepTheEdgesOfTheirSubclass(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            interface I { public function a(): int; }
            trait T { public function b(): int { return 1; } }
            class P {
                use T;
                public function a(): int { return 1; }
                public function __destruct() {}
            }
            class C extends P implements I {}
            class D extends C { use T; }
            class X extends Y { public function e(): int { return 1; } }
            class Y extends Z {}
            class Z extends X {}');
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $graph = $this->project_analyzer->getCodebase()->code_use_graph;

        self::assertSame(
            ['func i::a' => true],
            $graph->getReferencingNodes('func p::a', CodeUseGraph::EDGE_OVERRIDE),
        );
        self::assertSame(
            ['return i::a' => true],
            $graph->getReferencingNodes('return p::a', CodeUseGraph::EDGE_OVERRIDE),
        );
        self::assertArrayHasKey('func t::b', $graph->getReferencingNodes('func d::b', CodeUseGraph::EDGE_OVERRIDE));
        self::assertSame(
            ['class p' => true, 'class c' => true, 'class d' => true],
            $graph->getReferencingNodes('func p::__destruct', CodeUseGraph::EDGE_IMPLICIT_CALL),
        );
        self::assertSame(
            ['return x::e' => true],
            $graph->getReferencingNodes('func x::e', CodeUseGraph::EDGE_RETURN),
        );
    }

    public function testPrivateMethodCalledWithDynamicNameIsNotDefinitelyUnused(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Handler {
                private string $prefix = "on";

                public function handle(string $event): void {
                    $method = $this->prefix . ucfirst($event);
                    if (method_exists($this, $method)) {
                        $this->$method();
                    }
                }

                private function onSave(): void {
                    $this->log();
                }

                private function log(): void {}
            }
            (new Handler())->handle((string) getenv("EVENT"));');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
    }

    public function testUnrelatedDynamicCallerDoesNotReachProtectedMethods(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Target {
                private string $secret = "unread";
                protected function action(): string { return $this->secret; }
            }
            final class Dispatcher {
                public function dispatch(Target $target, string $name): void {
                    $target->$name();
                }
            }
            (new Dispatcher())->dispatch(new Target(), (string) getenv("ACTION"));');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertContains(
            'UnusedProperty',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testDynamicCallFromSameClassCanReachProtectedMethod(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Controller {
                private string $value = "used";
                protected function action(): string { return $this->value; }
                public function dispatch(string $name): void {
                    if (method_exists($this, $name)) {
                        echo (string) $this->$name();
                    }
                }
            }
            (new Controller())->dispatch((string) getenv("ACTION"));');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testPrivateTraitAdaptationDoesNotReachPrivateStateFromDynamicCall(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            trait ActionTrait {
                public function action(): string { return $this->secret; }
            }
            final class Controller {
                use ActionTrait { action as private; }
                private string $secret = "unread";
            }
            $controller = new Controller();
            $name = (string) getenv("ACTION");
            if (method_exists($controller, $name)) {
                $controller->$name();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertContains(
            'UnusedProperty',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testRecursiveDynamicEntryMethodsKeepPossiblyUnusedDiagnostics(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->setCustomErrorLevel('PossiblyUnusedMethod', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            final class Controller {
                public function first(): void { $this->second(); }
                public function second(): void { $this->first(); }
            }
            $controller = new Controller();
            $name = (string) getenv("ACTION");
            if (method_exists($controller, $name)) {
                $controller->$name();
            }');

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['PossiblyUnusedMethod', 'PossiblyUnusedMethod'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testNativeEnumMethodCallUsesTheInterfaceMethod(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface HasCases {
                    /** @return list<static> */
                    public static function cases(): array;
                }

                interface Finder {
                    public static function from(int|string $value): static;
                }

                enum Status: string implements HasCases, Finder {
                    case Open = "open";
                    case Closed = "closed";
                }

                echo count(Status::cases());
                echo Status::from("open")->name;',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
    }

    public function testClassReferencedFromExternalInterfaceOverrideIsUsed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Registered {}

                // Handler implements an interface defined outside the project, so
                // it may be instantiated and called externally through Countable:
                // its overriding methods, and the classes they reference, count as
                // used even without an explicit @api annotation.
                final class Handler implements Countable {
                    public function count(): int {
                        return strlen(Registered::class);
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        // only the never-instantiated entry point is unused; Registered, which is
        // referenced from its externally-callable method, must not be reported
        self::assertSame(
            ['UnusedClass'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
        self::assertSame(
            'Handler',
            IssueBuffer::getIssuesDataForFile($file_path)[0]->selected_text,
        );
    }

    public function testOnlyAnInterfaceDeclaringAMethodThatDoesntSayWhatItDoesNeedsAClassAnnotation(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->suggest_purity_annotations = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @api */
                interface Marker {}

                /**
                 * @api
                 * @psalm-purity-template P
                 */
                interface Cache {
                    /**
                     * @psalm-pure
                     * @psalm-purity-from-template P
                     */
                    public function get(string $key): string;

                    /** @psalm-capabilities read-props */
                    public function count(): int;
                }

                /** @api */
                interface Store {
                    /** @psalm-pure */
                    public function get(string $key): string;

                    public function clear(): void;
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $missing = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MissingInterfaceImmutableAnnotation') {
                $missing[] = $issue->selected_text;
            }
        }

        self::assertSame(['Store'], $missing);
    }

    public function testMarkerInterfacesArePure(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->suggest_purity_annotations = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @api */
                interface Marker {}

                /** @api */
                interface SubMarker extends Marker {}

                /**
                 * @api
                 * @psalm-immutable
                 */
                interface ImmutableMarker {}

                /** @api */
                interface Service extends Marker {
                    public function run(): void;
                }

                /** @api */
                final class Counter implements SubMarker, ImmutableMarker {
                    private int $count = 0;

                    /** @psalm-capabilities read-props|write-this-props|io */
                    public function increment(): void {
                        $this->count++;
                        echo $this->count;
                    }
                }',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MissingInterfaceImmutableAnnotation' || $issue->type === 'ImmutableDependency') {
                $issues[] = $issue->type . ' ' . $issue->selected_text;
            }
        }

        sort($issues);

        // only the marker interface marked immutable caps its implementers (reported on the implementing class)
        self::assertSame(['ImmutableDependency Counter', 'MissingInterfaceImmutableAnnotation Service'], $issues);

        $classlike_storage_provider = $this->project_analyzer->getCodebase()->classlike_storage_provider;

        foreach (['Marker', 'SubMarker'] as $marker) {
            $storage = $classlike_storage_provider->get($marker);

            self::assertTrue($storage->is_marker_interface);
            self::assertTrue($storage->has_mutations_annotation);
            self::assertSame(Capabilities::NONE, $storage->capabilities);
        }

        foreach (['ImmutableMarker', 'Service'] as $interface) {
            self::assertFalse($classlike_storage_provider->get($interface)->is_marker_interface);
        }
    }

    public function testDeadReadDoesNotMakeConstructorOnlyPropertyUsed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    private int $value = 1;

                    public function __construct() {
                        echo $this->value;
                    }

                    private function dead(): void {
                        echo $this->value;
                    }
                }

                new A();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame(
            ['UnusedMethod', 'UnusedProperty'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testReadInAClosureMakesConstructorReadPropertyUsed(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    private int $value = 1;

                    public function __construct() {
                        echo $this->value;
                    }

                    /** @return Closure(): int */
                    public function reader(): Closure {
                        return function (): int {
                            return $this->value;
                        };
                    }
                }

                $reader = (new A())->reader();
                echo $reader();',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        self::assertSame([], array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'));
    }

    public function testParamsOfMethodWithUnanalysedBodyAreNotReportedUnused(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface AA extends Missing\ABC {}

                final class A {
                    private AA $a;
                    private string $b;
                    private Undefined\Foo $c;

                    public function __construct(AA $a, string $b, Undefined\Foo $c) {
                        $this->a = $a;
                        $this->b = $b;
                        $this->c = $c;
                    }

                    public function usedByNobody(AA $a): void {
                        echo get_class($a);
                    }
                }

                echo A::class;',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(
            [
                'MissingDependency',
                'MissingDependency',
                'MissingDependency',
                'PossiblyUnusedMethod',
                'PossiblyUnusedMethod',
                'UnanalyzedCode',
                'UnanalyzedCode',
                'UndefinedClass',
                'UndefinedClass',
                'UndefinedClass',
                'UnusedProperty',
                'UnusedProperty',
                'UnusedProperty',
            ],
            $types,
        );
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerUnusedMembersWithMissingDependencies')]
    public function testUnusedMembersWithMissingDependencies(string $code, array $expected_issues): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame($expected_issues, $types);
    }

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerUnusedMembersWithMissingDependencies(): array
    {
        return [
            'missingParent' => [
                '<?php
                    final class SettingRecord extends Vendor\Model {
                        public bool $timestamps = false;
                        protected string $table = "settings";

                        public function configure(string $option): void {}
                        protected function boot(): void {}
                        private function unused(): void {}
                    }

                    new SettingRecord();',
                ['MissingDependency', 'UnanalyzedCode', 'UndefinedClass', 'UnusedMethod'],
            ],
            'missingInterface' => [
                '<?php
                    final class Hook implements Missing\HookInterface {
                        public function run(string $name): void {}
                    }

                    echo Hook::class;',
                ['MissingDependency', 'UnanalyzedCode', 'UndefinedClass'],
            ],
            'missingNestedTrait' => [
                '<?php
                    trait Inner {
                        use Missing\SomeTrait;
                    }

                    trait Outer {
                        use Inner;
                    }

                    final class Widget {
                        use Outer;

                        private int $unused = 1;
                        private int $constructorOnly = 2;

                        public function __construct() {
                            echo $this->constructorOnly;
                        }

                        public function hook(string $name): void {}
                        private function helper(): void {}
                    }

                    new Widget();',
                ['UndefinedTrait'],
            ],
            'discardedReturnWithMissingTrait' => [
                '<?php
                    final class Widget {
                        use \Missing\SomeTrait;

                        public function label(): int {
                            echo "label";

                            return 1;
                        }
                    }

                    function callLabel(Widget $widget): void {
                        $widget->label();
                    }

                    callLabel(new Widget());',
                ['UndefinedTrait'],
            ],
            'missingGrandparent' => [
                '<?php
                    class Base extends Missing\Model {}

                    final class Child extends Base {
                        protected function boot(): void {}
                    }

                    new Child();',
                ['MissingDependency', 'MissingDependency', 'UnanalyzedCode', 'UndefinedClass'],
            ],
            'parentUsesMissingTrait' => [
                '<?php
                    class Base {
                        use Missing\SomeTrait;
                    }

                    final class Child extends Base {
                        protected function hook(): void {}
                        private function unused(): void {}
                    }

                    new Child();',
                ['UndefinedTrait', 'UnusedMethod'],
            ],
            'membersUsedByHookForMissingTrait' => [
                '<?php
                    class Base {
                        use \Missing\SomeTrait;
                    }

                    final class Kid extends Base {
                        protected function hook(): void {
                            $this->helper();
                            echo $this->p;
                        }

                        private function helper(): void {}
                        private int $p = 1;
                    }

                    new Kid();',
                ['UndefinedTrait'],
            ],
            'inheritedMembersWithMissingInterface' => [
                '<?php
                    class Base {
                        public function run(): void {}
                        protected string $opt = "o";
                    }

                    final class Child extends Base implements \Missing\HookInterface {}

                    echo Child::class;',
                ['MissingDependency', 'UndefinedClass'],
            ],
            'discardedInheritedReturnWithMissingInterface' => [
                '<?php
                    class Base {
                        public function label(): int {
                            echo "label";

                            return 1;
                        }
                    }

                    final class Child extends Base implements \Missing\HookInterface {}

                    (new Base())->label();
                    echo Child::class;',
                ['MissingDependency', 'UndefinedClass'],
            ],
            'discardedReturnOfInvokeWithMissingTrait' => [
                '<?php
                    final class Widget {
                        use \Missing\SomeTrait;

                        public function __invoke(): int {
                            echo "label";

                            return 1;
                        }
                    }

                    (new Widget())->__invoke();',
                ['UndefinedTrait'],
            ],
            'inheritedTraitMethodVisibilityWithMissingTrait' => [
                '<?php
                    trait Hooks {
                        private function hidden(): void {}

                        private function hook(): void {
                            $this->helper();
                        }
                    }

                    class Base {
                        use Hooks { hook as protected; }

                        private function helper(): void {}
                        private int $unused = 1;
                    }

                    final class Child extends Base {
                        use \Missing\SomeTrait;
                    }

                    echo Child::class;',
                ['UndefinedTrait', 'UnusedMethod', 'UnusedProperty'],
            ],
            'unusedClassWithMissingParent' => [
                '<?php
                    final class Child extends \Missing\ParentClass {
                        protected function hook(): void {}
                        protected string $opt = "o";
                    }',
                ['UnanalyzedCode', 'UndefinedClass', 'UnusedClass'],
            ],
            'knownDependencies' => [
                '<?php
                    trait Hooks {}

                    class Base {}

                    final class Child extends Base {
                        use Hooks;

                        protected function unused(): void {}
                    }

                    new Child();',
                ['PossiblyUnusedMethod'],
            ],
        ];
    }

    public function testSeesUnusedClassReferencedByUnevaluatedCode(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                if (rand(0, 1)) {
                    throw new Exception("foo");
                    $f = new Foo();
                    $f->bar();
                } else {
                    echo "bar";
                }

                final class Foo {
                    function bar(): void{
                        echo "foo";
                    }
                }
            ',
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(3, IssueBuffer::getErrorCount());
        $issue = IssueBuffer::getIssuesDataForFile($file_path)[2];
        $this->assertSame('UnusedClass', $issue->type);
        $this->assertSame(10, $issue->line_from);
    }

    public function testCallStaticReachedWhenAMethodExistenceProviderAnswersForTheClass(): void
    {
        $this->project_analyzer->getCodebase()->methods->existence_provider->registerClosure(
            'Factory',
            static fn(): bool => true,
        );

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-no-seal-methods */
                final class Factory {
                    /** @param list<mixed> $_arguments */
                    public static function __callStatic(string $name, array $_arguments): void {
                        echo $name;
                    }
                }

                Factory::make("x");',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->addToAssertionCount(1);
    }

    public function testCallStaticNotReachedWhenAMethodExistenceProviderDeniesCall(): void
    {
        $this->project_analyzer->getCodebase()->methods->existence_provider->registerClosure(
            'Factory',
            static fn(MethodExistenceProviderEvent $event): ?bool => $event->getMethodNameLowercase() === '__call'
                ? false
                : null,
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('Cannot find any calls to method Factory::__callStatic');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-no-seal-methods */
                final class Factory {
                    /** @param list<mixed> $_arguments */
                    public static function __callStatic(string $name, array $_arguments): void {
                        echo $name;
                    }

                    /** @param list<mixed> $_arguments */
                    public function __call(string $name, array $_arguments): void {
                        echo $name;
                    }

                    public function run(): void {
                        self::make();
                    }
                }

                (new Factory())->run();',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();
    }

    public function testMethodOfAGenericMixinAnExistenceProviderConfirmsIsUsedByAStaticCall(): void
    {
        $this->project_analyzer->getCodebase()->methods->existence_provider->registerClosure(
            'Box',
            static fn(MethodExistenceProviderEvent $event): ?bool => $event->getMethodNameLowercase() === 'read'
                ? true
                : null,
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                final class Box {
                    public function read(): int {
                        return 42;
                    }
                }

                /** @mixin Box<int> */
                final class Host {
                    /** @param list<mixed> $args */
                    public static function __callStatic(string $name, array $args): mixed {
                        $callable = [new Box(), $name];
                        if (is_callable($callable)) {
                            return call_user_func_array($callable, $args);
                        }
                        throw new LogicException();
                    }
                }

                Host::__callStatic("read", []);
                echo Host::read();',
        );

        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();
    }

    /**
     * @return array<string, array{code:string, ignored_issues?: list<string>, php_version?: string}>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'globalBoundInAGeneratorAndReadAfterAYieldIsUsed' => [
                'code' => '<?php
                    /** @return Generator<int, int, mixed, void> */
                    function load(): Generator {
                        /** @var ?string $last */
                        global $last;
                        if ($last !== null) {
                            return;
                        }
                        yield 1;
                        echo (string) $last;
                    }

                    iterator_to_array(load());',
                'ignored_issues' => [],
            ],
            'unusedDocblockParamSuppressedOnTheFunction' => [
                'code' => '<?php
                    /**
                     * @param string $param
                     * @psalm-suppress UnusedDocblockParam
                     */
                    function f(): void {}
                    f();',
            ],
            'globalBoundBeforeACallThatWritesItIsUsedByTheReadAfterTheCall' => [
                'code' => '<?php
                    function write(): void {
                        /** @var int $x */
                        global $x;
                        $x = 2;
                    }

                    function read(): void {
                        /** @var int $x */
                        global $x;
                        write();
                        write();
                        echo $x;
                    }

                    read();',
                'ignored_issues' => [],
            ],
            'assignmentCapturedByAClosureBeforeItIsPossiblyUndefinedIsUsed' => [
                'code' => '<?php
                    /** @param list<string> $tokens */
                    function clos(array $tokens, string $value): void {
                        $state = "start";
                        foreach ($tokens as $_) {
                            switch ($state) {
                                case "start":
                                    $current = $value;
                                    $state = "next";
                                    break;
                                case "next":
                                    (function () use ($current): void { echo $current; })();
                                    break;
                            }
                        }
                    }

                    clos(["a", "b"], "1");',
                'ignored_issues' => ['PossiblyUndefinedVariable', 'MixedArgument', 'UnusedForeachValue'],
            ],
            'resultOfARecursiveCallUsedOutsideOfTheReturnValue' => [
                'code' => '<?php
                    final class Factorials {
                        /** @var array<int, int> */
                        private array $cache = [];

                        private static int $calls = 0;

                        public function run(): void {
                            $this->fill(3);
                            $this->show(3);
                            self::count(3);
                            echo count($this->cache), self::$calls;
                        }

                        private function fill(int $id): int {
                            if ($id === 1) {
                                return 1;
                            }

                            $this->cache[$id] = $id * $this->fill($id - 1);

                            return $this->cache[$id];
                        }

                        private function show(int $id): int {
                            if ($id > 1) {
                                echo $this->show($id - 1);
                            }

                            return $id;
                        }

                        private static function count(int $id): int {
                            if ($id > 1 && self::count($id - 1) > 0) {
                                self::$calls++;
                            }

                            return $id;
                        }
                    }

                    (new Factorials)->run();',
            ],
            'resultOfARecursiveCallStoredInTheReturnValue' => [
                'code' => '<?php
                    final class Factorials {
                        /** @var array<int, int> */
                        private array $cache = [];

                        public function run(): void {
                            $this->fill(3);
                            echo count($this->cache);
                        }

                        private function fill(int $id): int {
                            if ($id === 1) {
                                return 1;
                            }

                            return $this->cache[$id] = $id * $this->fill($id - 1);
                        }
                    }

                    (new Factorials)->run();',
            ],
            'emptyPrivateConstructorThatForbidsInstantiation' => [ // #10075
                'code' => '<?php
                    final class Events {
                        public const POST_SET_DATA = "form.post_set_data";

                        private function __construct()
                        {
                        }
                    }

                    echo Events::POST_SET_DATA;',
            ],
            'privateConstructorWithOnlyACommentThatForbidsInstantiation' => [ // #10075
                'code' => '<?php
                    final class Events {
                        public const A = "a";

                        private function __construct()
                        {
                            // static class, prevents instantiation
                        }
                    }

                    echo Events::A;',
            ],
            'protectedPropertyOfAChildReadAsAColumnFromAParentScopeIsUsed' => [
                'code' => '<?php
                    class Row {
                        public function __construct(public int $id) {}

                        /**
                         * @param list<ChildRow> $rows
                         * @return array<int, mixed>
                         */
                        public function notes(array $rows): array {
                            return array_column($rows, "note", "id");
                        }
                    }

                    final class ChildRow extends Row {
                        public function __construct(int $id, protected string $note) {
                            parent::__construct($id);
                        }
                    }

                    echo count((new Row(1))->notes([new ChildRow(1, "a")]));',
            ],
            'propertiesReadAsColumnsByArrayColumnAreUsed' => [
                'code' => '<?php
                    final class Row {
                        public function __construct(public int $id, public string $name) {}
                    }

                    /**
                     * @param list<Row> $rows
                     * @return array<int, string>
                     */
                    function names(array $rows): array {
                        return array_column($rows, "name", "id");
                    }

                    echo count(names([new Row(1, "a")]));',
            ],
            'propertiesReadAsColumnsOfATemplateByArrayColumnAreUsed' => [
                'code' => '<?php
                    final class Row {
                        public function __construct(public int $id, public string $name) {}
                    }

                    /**
                     * @template T of Row
                     * @param list<T> $rows
                     * @return array<int, string>
                     */
                    function names(array $rows): array {
                        return array_column($rows, "name", "id");
                    }

                    echo count(names([new Row(1, "a")]));',
            ],
            'preIncrementAsArrayAssignmentKey' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): array {
                        $row = 1;
                        $array = [];
                        $array[$row] = "1";
                        $array[++$row] = "2";
                        $array[++$row] = "3";

                        return $array;
                    }',
            ],
            'libxmlEntityLoaderIsGlobalState' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        libxml_set_external_entity_loader(null);
                    }',
            ],
            'preDecrementAsArrayLiteralKey' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): array {
                        $i = 3;

                        return [--$i => 1];
                    }',
            ],
            'classExistsGuardedStaticFirstClassCallable' => [
                'code' => '<?php
                    if (class_exists("Nope")) {
                        $callable = Nope::stat(...);
                        echo $callable !== null ? "set" : "unset";
                    }',
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'classExistsGuardedStaticCallUsesItsArguments' => [
                'code' => '<?php
                    if (class_exists("Nope")) {
                        $foo = "foo";
                        Nope::stat($foo);
                    }',
            ],
            'functionExistsGuardedCallUsesItsArguments' => [
                'code' => '<?php
                    if (function_exists("nope_fn")) {
                        $foo = "foo";
                        nope_fn($foo);
                    }',
            ],
            'unusedParamsOfMagicMethodsAreNotReported' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     * @method static string bar()
                     */
                    final class MethodTest
                    {
                        /** @param mixed[] $arguments */
                        public function __call(string $name, array $arguments): string
                        {
                            return $name;
                        }

                        /** @param mixed[] $arguments */
                        public static function __callStatic(string $name, array $arguments): string
                        {
                            return $name;
                        }

                        public function __get(string $name): string
                        {
                            return "x";
                        }

                        public function __set(string $name, mixed $value): void
                        {
                        }
                    }

                    $test = new MethodTest();
                    echo $test->foo() . MethodTest::bar();
                    echo $test->anything;
                    $test->other = 1;',
                'ignored_issues' => ['UndefinedMagicPropertyFetch', 'UndefinedMagicPropertyAssignment', 'MixedArgument'],
            ],
            'unusedVariableSuppressedOnItsStatement' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        /**
                         * @psalm-suppress UnusedVariable
                         */
                        $a = 1;

                        /** @psalm-suppress UnusedVariable */
                        $b = 2;

                        /** @psalm-suppress UnusedVariable */
                        [$d, $e] = [1, 2];
                    }

                    /**
                     * @psalm-suppress UnusedVariable
                     */
                    $global = 1;',
            ],
            'unusedVariableSuppressedOnABlockStatement' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(bool $b): void {
                        /** @psalm-suppress UnusedVariable */
                        if ($b) {
                            $a = 1;
                            $c = 2;
                        }
                    }',
            ],
            'unusedForeachValueSuppressedOnItsForeach' => [
                'code' => '<?php
                    /**
                     * @psalm-api
                     * @param list<int> $values
                     */
                    function f(array $values): void {
                        /** @psalm-suppress UnusedForeachValue */
                        foreach ($values as $value) {
                        }
                    }',
            ],
            'unusedVariableSuppressionAlsoCoversTheForeachValue' => [
                'code' => '<?php
                    /**
                     * @psalm-api
                     * @param list<int> $values
                     */
                    function f(array $values): void {
                        /** @psalm-suppress UnusedVariable */
                        foreach ($values as $value) {
                        }
                    }',
            ],
            'variableUsedOnlyInTheBodyOfALoopOverNothingIsUsed' => [
                'code' => '<?php
                    /**
                     * @psalm-api
                     * @param list<never> $nothing
                     */
                    function f(array $nothing): void {
                        $prefix = "item";

                        foreach ($nothing as $item) {
                            echo $prefix, count($item);
                        }
                    }',
            ],
            'variableUsedAfterAMethodCallOnTheItemOfALoopOverNothingIsUsed' => [
                'code' => '<?php
                    /** @psalm-api */
                    final class User {
                        public function name(): string {
                            return "";
                        }
                    }

                    /**
                     * @psalm-api
                     * @param list<never> $nothing
                     */
                    function f(array $nothing): void {
                        $prefix = "item";

                        foreach ($nothing as $user) {
                            $user->name();
                            echo $prefix;
                        }
                    }',
            ],
            'copyOfTheItemOfALoopOverNothingIsUsed' => [
                'code' => '<?php
                    /** @psalm-api */
                    final class User {
                        public int $id = 0;
                    }

                    /**
                     * @psalm-api
                     * @param list<never> $nothing
                     */
                    function f(array $nothing): void {
                        foreach ($nothing as $user) {
                            $copy = $user;
                            echo $copy->id;
                        }
                    }',
            ],
            'unusedVariableSuppressedInAClosure' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): Closure {
                        return function (): int {
                            /** @psalm-suppress UnusedVariable */
                            $a = 1;

                            return 2;
                        };
                    }',
            ],
            'pureMethodCallNextToAYieldInAUsedExpressionIsUsed' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-pure */
                        public function get(): string {
                            return "a";
                        }
                    }

                    function take(string $a): void {
                        echo $a;
                    }

                    /** @return Generator<int|string, string, string, void> */
                    function generate(Name $name): Generator {
                        take((yield "a") . $name->get());
                        take((yield "k" => "a") . $name->get());
                        yield (yield "a") . $name->get();
                        throw new Exception((yield "a") . $name->get());
                    }

                    generate(new Name())->send("b");',
            ],
            'usedResultOfAPureStaticMethodCall' => [
                'code' => '<?php
                    final class Math
                    {
                        /** @psalm-pure */
                        public static function addOne(int $number): int
                        {
                            return $number + 1;
                        }
                    }

                    /** @psalm-api */
                    function f(): int {
                        $a = Math::addOne(5);
                        echo Math::addOne($a);

                        return Math::addOne(Math::addOne(1));
                    }',
            ],
            'pureMethodCallsInTheInitializerOfAStaticVariableAreUsed' => [
                'code' => '<?php
                    final class Box
                    {
                        /** @psalm-pure */
                        public static function make(): int
                        {
                            return 1;
                        }

                        /** @psalm-pure */
                        public function get(): int
                        {
                            return 2;
                        }
                    }

                    function test(Box $box): void {
                        static $made = Box::make();
                        static $got = $box->get();

                        echo $made + $got;
                    }

                    test(new Box());',
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'unusedResultOfAnImpureStaticMethodCallIsNotReported' => [
                'code' => '<?php
                    final class Counter
                    {
                        public static int $count = 0;

                        public static function increment(): int
                        {
                            return ++self::$count;
                        }
                    }

                    Counter::increment();',
            ],
            'variableAssignedInTheWhileConditionIsUsedAfterTheLoop' => [
                'code' => '<?php
                    function next_int(): int {
                        return 1;
                    }

                    /** @psalm-api */
                    function f(): int {
                        while ($value = next_int()) {
                            echo 1;
                        }

                        return $value;
                    }',
            ],
            'unusedResultOfAPureFunctionOrAnotherCallableIsNotReported' => [
                'code' => '<?php
                    function show(string $s): int {
                        echo $s;
                        return 1;
                    }

                    final class A {
                        public static function show(string $s): void {
                            echo $s;
                        }
                    }

                    function f(bool $b): void {
                        $function = $b ? "show" : "strlen";
                        $function("a");
                        $method = $b ? "A::show" : "strlen";
                        $method("a");
                        $closure = $b ? static function (string $s): int { echo $s; return 1; } : "strlen";
                        $closure("a");
                    }

                    f(true);',
            ],
            'assertInAnotherCaseIsNotUnused' => [
                'code' => '<?php
                    function f(?string $s): void {
                        Assert($s !== null);
                        echo $s;
                    }

                    f("a");',
                'ignored_issues' => ['WrongCaseFunction'],
            ],
            'pureMethodCallAsTheLeftOperandOfACoalesceThatThrows' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-pure */
                        public function getTransportType(): ?stdClass {
                            return null;
                        }
                    }

                    /** @psalm-api */
                    function validate(A $a): void {
                        $a->getTransportType() ?? throw new Exception("missing");
                    }',
            ],
            'argumentCastToStringDoesNotReportPossiblyInvalidCast' => [
                'code' => '<?php
                    /** @psalm-api */
                    function a(array|string $s): string {
                        return ucfirst($s);
                    }',
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'argumentCastToStringDoesNotReportInvalidCast' => [
                'code' => '<?php
                    /** @psalm-api */
                    function a(array $s): string {
                        return ucfirst($s);
                    }',
                'ignored_issues' => ['InvalidArgument'],
            ],
            'userFunctionArgumentCastToStringDoesNotReportCastIssue' => [
                'code' => '<?php
                    function takesString(string $s): string {
                        return $s;
                    }

                    /** @psalm-api */
                    function a(array|string $s, array $t): string {
                        return takesString($s) . takesString($t);
                    }',
                'ignored_issues' => ['PossiblyInvalidArgument', 'InvalidArgument'],
            ],
            'paramReferencedByProperty' => [
                'code' => '<?php
                    /** @psalm-api */
                    final class A {
                        public \stdClass $config;

                        public function __construct(\stdClass $config) {
                            $this->config = &$config;
                        }
                    }',
            ],
            'paramReferencedByStaticProperty' => [
                'code' => '<?php
                    /** @psalm-api */
                    final class A {
                        public static int $value = 0;

                        public static function set(int $value): void {
                            self::$value = &$value;
                            echo self::$value;
                        }
                    }',
            ],
            'paramReferencedByArrayItem' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $arr
                     * @psalm-api
                     */
                    function f(array &$arr, int $value): void {
                        $arr[0] = &$value;
                    }',
            ],
            'shebangBeforeNamespaceWithExit' => [
                'code' => '#!/usr/bin/env php
<?php
                    namespace Foo;

                    exit(1);',
            ],
            'shebangBeforeNamespaceWithReturn' => [
                'code' => '#!/usr/bin/env php
<?php
                    namespace Foo;

                    return [];',
            ],
            'usedExceptionsAreNotReported' => [
                'code' => '<?php
                    /** @psalm-api */
                    function used(bool $b): Exception {
                        $e = new Exception("assigned");
                        echo strlen($e->getMessage());
                        echo strlen((new Exception("receiver"))->getMessage());
                        if ($b) {
                            throw new Exception("thrown");
                        }
                        $list = [new Exception("array")];
                        echo count($list);
                        return new Exception("returned");
                    }

                    /**
                     * @return Generator<int, Exception, mixed, void>
                     * @psalm-api
                     */
                    function gen(): Generator {
                        yield new Exception("yielded");
                    }',
            ],
            'pureIteratorCursorMovesAreUsed' => [
                'code' => '<?php
                    /**
                     * @param Iterator[pure]<int, string> $iterator
                     * @psalm-api
                     */
                    function second(Iterator $iterator): ?string {
                        $iterator->rewind();
                        $iterator->next();
                        return $iterator->valid() ? $iterator->current() : null;
                    }',
            ],
            'mutationFreeMethodCallWithImpureClosureIsUsed' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @param Closure[_](int): int $f
                         * @psalm-capabilities read-props
                         */
                        public function each(Closure $f): int {
                            return $f(1);
                        }
                    }

                    (new A)->each(function (int $i): int {
                        echo $i;
                        return $i;
                    });',
                'ignored_issues' => ['PossiblyUnusedReturnValue'],
            ],
            'usedMethodsCallingEachOther' => [
                'code' => '<?php
                    final class A {
                        public function foo(): void {
                            $this->bar();
                        }

                        public function bar(): void {
                            $this->foo();
                        }
                    }

                    (new A)->foo();',
            ],
            'usedClassesReferencingEachOther' => [
                'code' => '<?php
                    final class A {
                        public function foo(): B {
                            return new B();
                        }
                    }

                    final class B {
                        public function bar(): A {
                            return new A();
                        }
                    }

                    (new A)->foo()->bar()->foo();',
            ],
            'classInTheParamTypeOfAMethodAnUnusedClassOverridesFirst' => [
                'code' => '<?php
                    final class Item {}

                    /** @psalm-suppress UnusedClass */
                    final class Child extends Base {
                        public function add($item): void {
                            echo $item === null ? 1 : 2;
                        }
                    }

                    class Base {
                        /** @param Item|null $item */
                        public function add($item): void {
                            echo $item === null ? 3 : 4;
                        }
                    }

                    (new Base)->add(null);',
            ],
            'traitMethodReferencesAreAttributedToUsingClass' => [
                'code' => '<?php
                    final class Helper {
                        public function help(): void {}
                    }

                    trait T {
                        public function run(): void {
                            (new Helper)->help();
                        }
                    }

                    final class A {
                        use T;
                    }

                    (new A)->run();',
            ],
            'apiClassMakesAPrivateTraitMethodPublic' => [
                'code' => '<?php
                    trait T {
                        private function hidden(): void {}
                    }

                    /** @api */
                    final class A {
                        use T { hidden as public; }
                    }',
            ],
            'apiClassMakesAPrivateTraitMethodPublicByAnotherName' => [
                'code' => '<?php
                    final class Helper {
                        public function help(): void {}
                    }

                    trait T {
                        private function hidden(): void {
                            (new Helper)->help();
                        }
                    }

                    /** @api */
                    final class A {
                        use T { hidden as public shown; }
                    }',
            ],
            'classUsedByATraitMethodThatAnApiClassKeepsOnlyUnderAnotherName' => [
                'code' => '<?php
                    final class Helper {
                        public function help(): void {}
                    }

                    trait One {
                        public function run(): void {}
                    }

                    trait Two {
                        public function run(): void {
                            (new Helper)->help();
                        }
                    }

                    /** @api */
                    final class A {
                        use One, Two {
                            One::run insteadof Two;
                            Two::run as other;
                        }
                    }',
            ],
            'privateNameOfAPublicTraitMethodOfAnApiClass' => [
                'code' => '<?php
                    trait T {
                        public function shown(): void {}
                    }

                    /** @api */
                    final class A {
                        use T { shown as private hidden; }
                    }',
            ],
            'classUsedByATraitMethodOfAnApiClass' => [
                'code' => '<?php
                    final class Helper {
                        public function help(): void {}
                    }

                    trait T {
                        public function run(): void {
                            (new Helper)->help();
                        }
                    }

                    /** @api */
                    final class A {
                        use T;
                    }',
            ],
            'privateInstancePropertyOfAClassWithGet' => [
                'code' => '<?php
                    /** @api */
                    final class A {
                        private int $a = 1;
                        protected int $b = 1;

                        public function __get(string $name): string {
                            return $name;
                        }
                    }',
            ],
            'usedMethodCalledFromFunction' => [
                'code' => '<?php
                    final class A {
                        public function foo(): void {}
                    }

                    function bar(): void {
                        (new A)->foo();
                    }',
            ],
            'nonFinalClassWithChildren' => [
                'code' => '<?php
                    class a {}
                    /** @api */
                    final class b extends a {}',
            ],
            'apiNonFinalClass' => [
                'code' => '<?php
                    /** @api */
                    class a {}',
            ],
            'abstractClass' => [
                'code' => '<?php
                    abstract class a {}
                    trait c {}
                    final class b extends a {}
                    new b;',
            ],
            'magicCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class A {
                        /** @var string */
                        private $value = "default";

                        /** @param string[] $args */
                        public function __call(string $name, array $args) {
                            if (count($args) == 1) {
                                $this->modify($name, $args[0]);
                            }
                        }

                        private function modify(string $name, string $value): void {
                            call_user_func([$this, "modify" . $name], $value);
                        }

                        public function modifyFoo(string $value): void {
                            $this->value = $value;
                        }

                        public function getFoo() : string {
                            return $this->value;
                        }
                    }

                    $m = new A();
                    $m->foo("value");
                    $m->modifyFoo("value2");
                    echo $m->getFoo();',
            ],
            'usedTraitMethodWithExplicitCall' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {
                            echo "parent method";
                        }
                    }

                    trait T {
                        public function foo(): void {
                            echo "trait method";
                        }
                    }

                    final class B extends A {
                        use T;
                    }

                    (new A)->foo();
                    (new B)->foo();',
            ],
            'usedInterfaceMethod' => [
                'code' => '<?php
                    interface I {
                        public function foo(): void;
                    }

                    final class A implements I {
                        public function foo(): void {}
                    }

                    (new A)->foo();',
            ],
            'constructorIsUsed' => [
                'code' => '<?php
                    final class A {
                        public function __construct() {
                            $this->foo();
                        }
                        private function foo() : void {}
                    }
                    $a = new A();
                    echo (bool) $a;',
            ],
            'everythingUsed' => [
                'code' => '<?php
                    interface I {
                        public function foo() : void;
                    }
                    final class B implements I {
                        public function foo() : void {}
                    }

                    final class A
                    {
                        /**
                         * @var I
                         */
                        private $i;

                        /**
                         * @param int[] $as
                         */
                        public function __construct(array $as) {
                            $this->i = new B();

                            foreach ($as as $a) {
                                $this->a($a, 1);
                            }
                        }

                        private function a(int $a, int $b): void
                        {
                            $this->v($a, $b);

                            $this->i->foo();
                        }

                        private function v(int $a, int $b): void
                        {
                            if ($a + $b > 0) {
                                throw new \RuntimeException("");
                            }
                        }
                    }

                    new A([1, 2, 3]);',
            ],
            'unusedParamWithUnderscore' => [
                'code' => '<?php
                    function foo(int $_) : void {}

                    foo(4);',
            ],
            'unusedParamWithUnusedPrefix' => [
                'code' => '<?php
                    function foo(int $unusedArg) : void {}

                    foo(4);',
            ],
            'usedFunctionCall' => [
                'code' => '<?php
                    $a = strlen("goodbye");
                    echo $a;',
            ],
            'functionCallInTheInitializerOfAStaticVariableIsUsed' => [
                'code' => '<?php
                    function test(): void {
                        static $s_len = strlen("asdf");
                        static $lens = [strlen("a"), (string) strlen("b")];

                        echo "work with $s_len";
                        print_r($lens);
                    }

                    test();',
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'possiblyUnusedParamWithUnderscore' => [
                'code' => '<?php
                    final class A {
                        public static function foo(int $_ = null) : void {}
                    }

                    A::foo();',
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'possiblyUnusedParamWithUnusedPrefix' => [
                'code' => '<?php
                    final class A {
                        public static function foo(int $unusedArg = null) : void {}
                    }

                    A::foo();',
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'paramOfInheritedMethodRequiredByInterfaceOfChild' => [
                'code' => '<?php
                    interface Hook {
                        public function run(string $name): void;
                    }

                    class Base {
                        public function run(string $name): void {}
                    }

                    final class Child extends Base implements Hook {}

                    function callRun(Hook $hook): void {
                        $hook->run("a");
                    }

                    callRun(new Child());',
            ],
            'paramOfInheritedMethodRequiredByInterfaceOfGrandchild' => [
                'code' => '<?php
                    interface Hook {
                        public function run(string $name): void;
                    }

                    class Base {
                        public function run(string $name): void {}
                    }

                    class Child extends Base {}

                    final class Grandchild extends Child implements Hook {}

                    function callRun(Hook $hook): void {
                        $hook->run("a");
                    }

                    callRun(new Grandchild());',
            ],
            'paramOfInheritedMethodRequiredByParentInterfaceOfChild' => [
                'code' => '<?php
                    interface Hook {
                        public function run(string $name): void;
                    }

                    interface NamedHook extends Hook {}

                    class Base {
                        public function run(string $name): void {}
                    }

                    final class Child extends Base implements NamedHook {}

                    function callRun(Hook $hook): void {
                        $hook->run("a");
                    }

                    callRun(new Child());',
            ],
            'paramOfInheritedMethodRequiredByAbstractTraitMethodOfChild' => [
                'code' => '<?php
                    trait CallsRun {
                        abstract public function run(string $name): void;

                        public function callRun(): void {
                            $this->run("a");
                        }
                    }

                    class Base {
                        public function run(string $name): void {}
                    }

                    final class Child extends Base {
                        use CallsRun;
                    }

                    (new Child())->callRun();',
            ],
            'paramOfInheritedTraitMethodRequiredByInterfaceOfChild' => [
                'code' => '<?php
                    interface Hook {
                        public function run(string $name): void;
                    }

                    trait Runs {
                        public function run(string $name): void {}
                    }

                    class Base {
                        use Runs;
                    }

                    final class Child extends Base implements Hook {}

                    function callRun(Hook $hook): void {
                        $hook->run("a");
                    }

                    callRun(new Child());',
            ],
            'usedClass' => [
                'code' => '<?php
                    final class A { }
                    new A();',
            ],
            'usedTraitMethodWithImplicitCall' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }
                    trait T {
                        public function foo() : void {}
                    }
                    final class B extends A {
                        use T;
                    }
                    function takesA(A $a) : void {
                        $a->foo();
                    }
                    takesA(new B);',
            ],
            'usedMethodInTryCatch' => [
                'code' => '<?php
                    class A {
                        protected function getC() : C {
                            return new C;
                        }
                    }
                    final class C {
                        public function foo() : void {}
                    }

                    final class B extends A {
                        public function bar() : void {
                            $c = $this->getC();

                            foreach ([1, 2, 3] as $_) {
                                try {
                                    $c->foo();
                                } catch (Exception $e) {}
                            }
                        }
                    }

                    (new B)->bar();',
            ],
            'suppressPrivateUnusedMethod' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-suppress UnusedMethod
                         * @return void
                         */
                        private function foo() {}
                    }

                    new A();',
            ],
            'abstractMethodImplementerCoveredByParentCall' => [
                'code' => '<?php
                    abstract class Foobar {
                        public function doIt(): void {
                            $this->inner();
                        }

                        abstract protected function inner(): void;
                    }

                    final class MyFooBar extends Foobar {
                        protected function inner(): void {
                            // Do nothing
                        }
                    }

                    $myFooBar = new MyFooBar();
                    $myFooBar->doIt();',
            ],
            'methodUsedAsCallable' => [
                'code' => '<?php
                    final class C {
                        public static function foo() : void {}
                    }

                    function takesCallable(callable $c) : void {
                        $c();
                    }

                    takesCallable([C::class, "foo"]);',
            ],
            'methodNamedByStringUsedAsCallableWithSignature' => [
                'code' => '<?php
                    final class C {
                        public static function foo(int $i) : int {
                            return $i;
                        }
                    }

                    /** @param callable(int):int $c */
                    function takesCallable(callable $c) : int {
                        return $c(1);
                    }

                    echo takesCallable("C::foo");',
            ],
            'methodUsedAsCallableArrayForArrayOrCallableParam' => [
                'code' => '<?php
                    final class C {
                        private static int $x = 1;

                        public static function foo() : void {
                            echo self::$x;
                        }
                    }

                    /** @param array|callable $c */
                    function takesUnion($c) : void {
                        if (is_callable($c)) {
                            $c();
                        }
                    }

                    takesUnion([C::class, "foo"]);',
            ],
            'returnValueOfAMethodNamedByACallableIsUsed' => [
                'code' => '<?php
                    final class A {
                        public static function toMixed(): string { return "a"; }
                        public static function echoed(): string { return "b"; }
                        public function onObject(): string { return "c"; }
                        public static function asString(): string { return "d"; }
                        public static function stored(): string { return "e"; }

                        public function register(): void {
                            route([$this, "hidden"]);
                        }

                        private function hidden(): string { return "f"; }
                    }

                    interface Worker {
                        public function work(): string;
                    }

                    final class Job implements Worker {
                        public function work(): string { return "g"; }
                    }

                    /** @param mixed $action */
                    function route($action): void { echo gettype($action); }

                    /** @param callable(): string $action */
                    function run(callable $action): void { echo $action(); }

                    function dispatch(Worker $worker): void { route([$worker, "work"]); }

                    route([A::class, "toMixed"]);
                    run([A::class, "echoed"]);
                    route([new A, "onObject"]);
                    route("A::asString");
                    $callable = [A::class, "stored"];
                    route($callable);
                    (new A)->register();
                    dispatch(new Job);',
            ],
            'methodNamedAsTheHandlerOfAnXmlParserIsUsed' => [
                'code' => '<?php
                    final class Reader {
                        public function parse(string $xml): void {
                            $parser = xml_parser_create();
                            xml_set_object($parser, $this);
                            xml_set_element_handler($parser, "onStart", "onEnd");
                            xml_parse($parser, $xml);
                        }

                        public function onStart(XMLParser $_parser, string $name): void { echo $name; }
                        private function onEnd(XMLParser $_parser, string $name): void { echo $name; }
                    }

                    (new Reader())->parse("<a/>");',
                'ignored_issues' => ['DeprecatedFunction'],
                'php_version' => '8.3',
            ],
            'plainArrayForArrayOrCallableParam' => [
                'code' => '<?php
                    /** @param array|callable $c */
                    function takesUnion($c) : void {
                        if (is_callable($c)) {
                            $c();
                        }
                    }

                    takesUnion(["Nope", "foo"]);
                    takesUnion([1, 2]);',
                'ignored_issues' => ['UndefinedClass'],
            ],
            'propertyAndMethodOverriddenDownstream' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";

                        public function bar() : void {}
                    }

                    final class B extends A {
                        /** @var string */
                        public $foo = "goodbye";

                        public function bar() : void {}
                    }

                    function foo(A $a) : void {
                        echo $a->foo;
                        $a->bar();
                    }

                    foo(new B());',
            ],
            'propertyImplementingAnInterfacePropertyReadThroughTheInterfaceIsUsed' => [
                'code' => '<?php
                    interface Shape
                    {
                        public int $sides { get; }
                    }

                    final class Square implements Shape
                    {
                        public int $sides = 4;
                    }

                    function describe(Shape $shape): string
                    {
                        return $shape->sides . " sides";
                    }

                    echo describe(new Square());',
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyImplementingAPropertyOfAParentInterfaceOfTheParentClassIsUsed' => [
                'code' => '<?php
                    interface Named
                    {
                        public string $name { get; }
                    }

                    interface Titled extends Named {}

                    abstract class Item implements Titled {}

                    final class Book extends Item
                    {
                        public string $name = "b";
                    }

                    function title(Named $n): string
                    {
                        return $n->name;
                    }

                    echo title(new Book());',
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'inheritedPropertyImplementingAnInterfacePropertyOfTheChildIsUsed' => [
                'code' => '<?php
                    interface Shape
                    {
                        public int $sides { get; }
                    }

                    abstract class Base
                    {
                        public int $sides = 4;
                    }

                    final class Square extends Base implements Shape {}

                    function describe(Shape $shape): string
                    {
                        return $shape->sides . " sides";
                    }

                    echo describe(new Square());',
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'protectedPropertyOverriddenDownstream' => [
                'code' => '<?php

                class C {
                    protected int $foo = 1;
                    public function bar() : void {
                        $this->foo = 5;
                    }

                    public function getFoo(): void {
                        echo $this->foo;
                    }
                }

                final class D extends C {
                    protected int $foo = 2;
                }

                (new D)->bar();
                (new D)->getFoo();',
            ],
            'usedClassAfterExtensionLoaded' => [
                'code' => '<?php
                    final class A {
                        public function __construct() {}
                    }

                    if (extension_loaded("fdsfdsfd")) {
                        new A();
                    }',
            ],
            'useMethodPropertiesAfterExtensionLoaded' => [
                'code' => '<?php

                    final class a {
                        public static self $a;
                        public static function get(): a {
                            return new a;
                        }
                    }

                    final class b {
                        public function test(): a {
                            return new a;
                        }
                    }

                    function process(b $handler): a {
                        if (\extension_loaded("fdsfdsfd")) {
                            return $handler->test();
                        }
                        if (\extension_loaded("fdsfdsfd")) {
                            return a::$a;
                        }
                        if (\extension_loaded("fdsfdsfd")) {
                            return a::get();
                        }
                        return $handler->test();
                    }',
            ],
            'usedParamInIf' => [
                'code' => '<?php
                    final class O {}
                    final class C {
                        private bool $a = false;
                        public array $_types = [];

                        private static function mirror(array $a) : array {
                            return $a;
                        }

                        /**
                         * @param class-string<O>|null $type
                         */
                        public function addType(?string $type, array $ids = array()): void
                        {
                            if ($this->a) {
                                $ids = self::mirror($ids);
                            }
                            $this->_types[$type ?: ""] = new ArrayObject($ids);
                            return;
                        }
                    }

                    (new C)->addType(null);',
            ],
            'usedMethodAfterClassExists' => [
                'code' => '<?php
                    final class A {
                        public static function bar() : void {}
                    }

                    if (class_exists(A::class)) {
                        A::bar();
                    }',
            ],
            'usedParamInLoopBeforeBreak' => [
                'code' => '<?php
                    final class Foo {}

                    function takesFoo(Foo $foo1, Foo $foo2): Foo {
                        while (rand(0, 1)) {
                            echo get_class($foo1);

                            if (rand(0, 1)) {
                                $foo1 = $foo2;

                                break;
                            }
                        }

                        return $foo1;
                    }',
            ],
            'usedParamInLoopBeforeContinue' => [
                'code' => '<?php
                    final class Foo {}

                    function takesFoo(Foo $foo1, Foo $foo2): Foo {
                        while (rand(0, 1)) {
                            echo get_class($foo1);

                            if (rand(0, 1)) {
                                $foo1 = $foo2;

                                continue;
                            }
                        }

                        return $foo1;
                    }',
            ],
            'usedParamInLoopBeforeWithChangeContinue' => [
                'code' => '<?php
                    final class Foo {}

                    final class Bar {
                        public static function build(Foo $foo) : ?self {
                            echo get_class($foo);
                            return new self();
                        }

                        public function produceFoo(): Foo {
                            return new Foo();
                        }
                    }

                    function takesFoo(Foo $foo): Foo {
                        while (rand(0, 1)) {
                            $bar = Bar::build($foo);

                            if ($bar) {
                                $foo = $bar->produceFoo();

                                continue;
                            }
                        }

                        return $foo;
                    }',
                'ignored_issues' => ['LessSpecificReturnType'],
            ],
            'suppressUnusedMethod' => [
                'code' => '<?php
                    final class A {
                        /**
                         * @psalm-suppress UnusedMethod
                         */
                        public function foo() : void {}
                    }

                    new A();',
            ],
            'usedFunctionInCall' => [
                'code' => '<?php
                    function fooBar(): void {}

                    $foo = "foo";
                    $bar = "bar";

                    ($foo . ucfirst($bar))();',
            ],
            'usedParamInUnknownMethodConcat' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress MixedMethodCall
                     */
                    function foo(string $s, object $o) : void {
                        $o->foo("COUNT{$s}");
                    }',
            ],
            'usedFunctioninMethodCallName' => [
                'code' => '<?php
                    final class Foo {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function bar(string $request): void {
                            /** @var mixed $action */
                            $action = "";
                            $this->{"execute" . ucfirst($action)}($request);
                        }
                    }

                    (new Foo)->bar("request");',
            ],
            'usedMethodCallForExternalMutationFreeClass' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     */
                    final class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        public function setFoo(string $foo) : void {
                            $this->foo = $foo;
                        }

                        public function getFoo() : string {
                            return $this->foo;
                        }
                    }

                    $a = new A("hello");
                    $a->setFoo($a->getFoo() . "cool");',
            ],
            'functionUsedAsArrayKeyInc' => [
                'code' => '<?php
                    /**
                     * @param array<int, int> $arr
                     * @psalm-pure
                     */
                    function inc(array $arr) : array {
                        $arr[strlen("hello")]++;
                        return $arr;
                    }',
            ],
            'pureFunctionUsesMethodBeforeReturning' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Counter {
                        private int $count = 0;

                        public function __construct(int $count) {
                            $this->count = $count;
                        }

                        public function increment() : void {
                            $this->count++;
                        }
                    }

                    /** @psalm-pure */
                    function makesACounter(int $i) : Counter {
                        $c = new Counter($i);
                        $c->increment();
                        return $c;
                    }',
            ],
            'setRawCookieImpure' => [
                'code' => '<?php
                    setrawcookie(
                        "name",
                        "value",
                    );',
                'ignored_issues' => ['InsecureCookie'],
            ],
            'usedUsort' => [
                'code' => '<?php
                    /** @param string[] $arr */
                    function foo(array $arr) : array {
                        usort($arr, "strnatcasecmp");
                        return $arr;
                    }',
            ],
            'allowArrayMapWithClosure' => [
                'code' => '<?php
                    $a = [1, 2, 3];

                    array_map(function($i) { echo $i;}, $a);',
            ],
            'windowsConsoleFunctionsCalledAsAStatementAreNotUnused' => [
                'code' => '<?php
                    function install(callable $handler): void {
                        sapi_windows_set_ctrl_handler($handler);
                        sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_C);
                    }

                    install(static function (int $event): void {
                        echo $event;
                    });',
                'ignored_issues' => [],
            ],
            'builtinFunctionsWithSideEffectsAreNotUnused' => [
                'code' => '<?php
                    function nextDay(DateTime $date, DateInterval $interval): void {
                        date_modify($date, "+1 day");
                        date_add($date, $interval);
                        date_timestamp_set($date, 0);
                    }

                    function save(mysqli $connection, mysqli_stmt $statement, int $id): void {
                        mysqli_stmt_bind_param($statement, "i", $id);
                        mysqli_stmt_execute($statement);
                        mysqli_commit($connection);
                    }

                    function secondRow(mysqli_result $result): ?array {
                        mysqli_fetch_row($result);
                        return mysqli_fetch_row($result);
                    }

                    function format(NumberFormatter $formatter): void {
                        numfmt_set_pattern($formatter, "#");
                        locale_set_default("fr");
                    }

                    function secondWord(string $text): string {
                        strtok($text, " ");
                        return (string) strtok(" ");
                    }

                    function write(XMLWriter $writer): void {
                        xmlwriter_start_element($writer, "a");
                        xmlwriter_text($writer, "b");
                        xmlwriter_end_element($writer);
                    }

                    nextDay(new DateTime(), new DateInterval("P1D"));
                    save(new mysqli(), new mysqli_stmt(new mysqli(), "SELECT ?"), 1);
                    $result = mysqli_query(new mysqli(), "SELECT 1");
                    if ($result instanceof mysqli_result) {
                        echo count(secondRow($result) ?? []);
                    }
                    format(new NumberFormatter("en", 1));
                    echo secondWord("a b");
                    write(new XMLWriter());',
            ],
            'callbackAfterSeveralArraysAndInheritedCountMethodWithSideEffectsAreNotUnused' => [
                'code' => '<?php
                    class Items implements Countable {
                        #[Override]
                        public function count(): int {
                            echo "counted";

                            return 1;
                        }
                    }

                    final class Names extends Items {}

                    count(new Names());

                    array_udiff(["a"], ["b"], function (string $a, string $b): int {
                        echo "compared";

                        return $a <=> $b;
                    });',
            ],
            'callForWhatItsClosureWritesByReferenceIsNotUnused' => [
                'code' => '<?php
                    /** @param list<int> $a */
                    function sum(array $a): int {
                        $sum = 0;
                        array_filter($a, function (int $x) use (&$sum): bool {
                            $sum += $x;

                            return true;
                        });

                        return $sum;
                    }

                    echo sum([1, 2]);',
            ],
            'callOfAFunctionWithAPurityTemplateForWhatItsClosureWritesByReferenceIsNotUnused' => [
                'code' => '<?php
                    /**
                     * @param Closure[P](int): bool $callback
                     * @psalm-pure
                     * @psalm-purity-template P
                     * @psalm-purity-from-template P
                     */
                    function check(Closure $callback): bool {
                        return $callback(1);
                    }

                    function sum(string $s): int {
                        $sum = 0;
                        preg_replace_callback("/a/", function (array $m) use (&$sum): string {
                            $sum += count($m);

                            return "";
                        }, $s);
                        check(function (int $x) use (&$sum): bool {
                            $sum += $x;

                            return true;
                        });

                        return $sum;
                    }

                    echo sum("a");',
            ],
            'autoloadingAnInterfaceIsNotUnused' => [
                'code' => '<?php
                    interface_exists(Countable::class);',
            ],
            'classOnlyInstantiatedInAClosureOfAnotherClass' => [
                'code' => '<?php
                    final class Item {
                        public function name(): string {
                            return "item";
                        }
                    }

                    final class Factory {
                        /** @return Closure(): Item */
                        public function maker(): Closure {
                            return fn (): Item => new Item();
                        }
                    }

                    echo ((new Factory)->maker())()->name();',
            ],
            'usedAssertFunction' => [
                'code' => '<?php
                    /**
                     * @param mixed $v
                     * @psalm-pure
                     * @psalm-assert int $v
                     */
                    function assertInt($v):void {
                        if (!is_int($v)) {
                            throw new \RuntimeException();
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param mixed $i
                     */
                    function takesMixed($i) : int {
                        assertInt($i);
                        return $i;
                    }',
            ],
            'usedFunctionCallInEval' => [
                'code' => '<?php
                    eval(str_repeat("a", 10));',
            ],
            'usedFunctionCallInsideSwitchWithTernary' => [
                'code' => '<?php
                    function getArg(string $method) : void {
                        switch (strtolower($method ?: "")) {
                            case "post":
                                break;

                            case "get":
                                break;

                            default:
                                break;
                        }
                    }',
            ],
            'ignoreJsonSerialize' => [
                'code' => '<?php
                    final class Foo implements JsonSerializable {
                        public function jsonSerialize() : array {
                            return [];
                        }
                    }

                    new Foo();',
            ],
            'ignoreSerializerSerialize' => [
                'code' => '<?php
                    final class Foo implements Serializable {
                        public function serialize() : string {
                            return "";
                        }

                        public function unserialize($data) : void {}
                    }

                    new Foo();',
                'ignored_issues' => ['DeprecatedInterface'],
            ],
            'ignoreSerializeAndUnserialize' => [
                'code' => '<?php
                    final class Foo
                    {
                        public function __sleep(): array
                        {
                            throw new BadMethodCallException();
                        }
                        public function __wakeup(): void
                        {
                            throw new BadMethodCallException();
                        }
                    }

                    function test(Foo|int $foo, mixed $bar, iterable $baz): bool {
                        try {
                            serialize(new Foo());
                            serialize([new Foo()]);
                            serialize([[new Foo()]]);
                            serialize($foo);
                            serialize($bar);
                            serialize($baz);
                            unserialize("");
                        } catch (\Throwable) {
                            return false;
                        }

                        return true;
                    }',
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'useIteratorMethodsWhenCallingForeach' => [
                'code' => '<?php
                    /** @psalm-suppress UnimplementedInterfaceMethod, MissingTemplateParam */
                    final class IterableResult implements \Iterator {
                        public function current() {
                            return null;
                        }

                        public function key() {
                            return 5;
                        }
                    }

                    $items = new IterableResult();

                    foreach ($items as $_item) {}',
            ],
            'usedThroughNewClassStringOfBase' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class FooBase {
                        public final function __construct() {}

                        public function baz() : void {
                            echo "hello";
                        }
                    }

                    /**
                     * @psalm-template T as FooBase
                     * @psalm-param class-string<T> $type
                     * @psalm-return T
                     */
                    function createFoo($type): FooBase {
                        return new $type();
                    }

                    final class Foo extends FooBase {}

                    createFoo(Foo::class)->baz();',
            ],
            'methodsUsedInArgumentsThatAreNotEvaluated' => [
                'code' => '<?php
                    interface I {}

                    final class NoParent {
                        public function go(): void {
                            parent::config($this->forParent());
                            new I($this->forInterface());
                        }

                        private function forParent(): int {
                            return 1;
                        }

                        private function forInterface(): int {
                            return 2;
                        }
                    }

                    (new NoParent())->go();',
                'ignored_issues' => ['ParentNotFound', 'InterfaceInstantiation'],
            ],
            'usedInterfaceConstructorInstantiatedFromClassString' => [
                'code' => '<?php
                    interface I {
                        public function __construct(int $a);
                    }

                    abstract class AbstractImpl implements I {
                        public function __construct(protected int $a) {}
                    }

                    interface J extends I {
                        public function get(): int;
                    }

                    final class Impl extends AbstractImpl implements J {
                        public function get(): int {
                            return $this->a;
                        }
                    }

                    /** @param class-string<J> $class */
                    function make(string $class): int {
                        return (new $class(1))->get();
                    }

                    echo make(Impl::class);',
            ],
            'usedConstructorsInstantiatedFromTheClassStringOfAParentWithoutOne' => [
                'code' => '<?php
                    interface Task {
                        public function run(): string;
                    }

                    abstract class Shape {
                        abstract public function area(): float;
                    }

                    final class Name {
                        public function __construct(public string $name) {}
                    }

                    final class Greet implements Task {
                        private Name $name;

                        public function __construct(string $name) {
                            $this->name = new Name($name);
                        }

                        public function run(): string {
                            return "hello " . $this->name->name;
                        }
                    }

                    final class Square extends Shape {
                        public function __construct(private float $side) {}

                        public function area(): float {
                            return $this->side ** 2;
                        }
                    }

                    /** @param class-string<Task> $task */
                    function run(string $task): string {
                        return (new $task("you"))->run();
                    }

                    /** @param class-string<Shape> $shape */
                    function area(string $shape): float {
                        return (new $shape(2.0))->area();
                    }

                    echo run(Greet::class), area(Square::class);',
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'usedConstructorInstantiatedFromTheClassStringOfAParentWithAConstructor' => [
                'code' => '<?php
                    abstract class Shape {
                        public function __construct(protected float $size) {}

                        abstract public function area(): float;
                    }

                    final class Square extends Shape {
                        public function __construct(private float $side) {
                            parent::__construct($side);
                        }

                        public function area(): float {
                            return $this->side ** 2 + $this->size;
                        }
                    }

                    /** @param class-string<Shape> $shape */
                    function area(string $shape): float {
                        return (new $shape(2.0))->area();
                    }

                    echo area(Square::class);',
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'usedConstructorInstantiatedByNewStaticInAParentWithAConstructor' => [
                'code' => '<?php
                    abstract class Shape {
                        public function __construct(protected float $size) {}

                        public static function make(): static {
                            return new static(2.0);
                        }

                        abstract public function area(): float;
                    }

                    final class Square extends Shape {
                        public function __construct(private float $side) {
                            parent::__construct($side);
                        }

                        public function area(): float {
                            return $this->side ** 2 + $this->size;
                        }
                    }

                    echo Square::make()->area();',
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'methodOfAChildThatOnlyTheConstructorOfItsParentCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "boot")) { $this->boot(); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    final class Child extends Provider {
                        public function boot(): void { echo "boot"; }
                    }
                    echo (new Child())->name();',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'staticMethodOfAChildThatOnlyTheConstructorOfItsParentCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "label")) { echo (string) static::label(); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    final class Child extends Provider {
                        public static function label(): string { return "l"; }
                    }
                    echo (new Child())->name();',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'staticMethodThatOnlyTheInheritedConstructorOfAClassCreatedByNewStaticCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        final public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "label")) { echo (string) static::label(); }
                        }
                        public static function create(): static { return new static(); }
                        public function name(): string { return $this->name; }
                    }
                    final class Child extends Provider {
                        public static function label(): string { return "l"; }
                    }
                    echo Child::create()->name();',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'staticMethodThatOnlyTheInheritedConstructorOfAnApiClassCalls' => [
                'code' => '<?php
                    /** @psalm-api */
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "label")) { echo (string) static::label(); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    /** @psalm-api */
                    final class Child extends Provider {
                        protected static function label(): string { return "l"; }
                    }',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'staticMethodThatOnlyTheConstructorAnApiClassInheritsFromAnotherClassCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "label")) { echo (string) static::label(); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    /** @psalm-api */
                    final class Child extends Provider {
                        protected static function label(): string { return "l"; }
                    }
                    function show(Child $child): void { echo $child->name(); }',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'methodOfAChildThatOnlyTheConstructorOfItsParentGivesAsACallable' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "boot")) { echo implode("", array_map([$this, "boot"], [1])); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    final class Child extends Provider {
                        public function boot(int $i): string { return (string) $i; }
                    }
                    echo (new Child())->name();',
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
            ],
            'propertyOfAChildThatOnlyTheConstructorOfItsParentReads' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (isset($this->extra)) { echo (string) $this->extra; }
                        }
                        public function name(): string { return $this->name; }
                    }
                    final class Child extends Provider {
                        public string $extra = "x";
                    }
                    echo (new Child())->name();',
                'ignored_issues' => ['MixedPropertyFetch', 'UndefinedThisPropertyFetch'],
            ],
            'methodOfAGrandchildThatOnlyAMethodItsGrandparentCallsUses' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            $this->init();
                        }
                        protected function init(): void { echo "init"; }
                        public function name(): string { return $this->name; }
                    }
                    abstract class Middle extends Provider {
                        protected function init(): void { if (method_exists($this, "late")) { $this->late(); } }
                    }
                    final class Leaf extends Middle {
                        public function late(): void { echo "late"; }
                    }
                    echo (new Leaf())->name();',
                'ignored_issues' => ['MixedMethodCall'],
            ],
            'usedConstructorInstantiatedByNewStaticInAParentWithoutOne' => [
                'code' => '<?php
                    trait Makes {
                        public static function make(): static {
                            return new static();
                        }
                    }

                    abstract class Shape {
                        use Makes;

                        abstract public function area(): float;
                    }

                    final class Square extends Shape {
                        public function __construct(private float $side = 2.0) {}

                        public function area(): float {
                            return $this->side ** 2;
                        }
                    }

                    echo Square::make()->area();',
                'ignored_issues' => ['UnsafeInstantiation'],
            ],
            'usedConstructorInstantiatedFromUnionOfClassStrings' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public int $a) {}
                    }

                    final class B {
                        public function __construct(public int $a) {}
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function make(string $class): int {
                        return (new $class(1))->a;
                    }

                    echo make(A::class);',
            ],
            'usedConstructorInstantiatedFromAnObjectAndItsGetClass' => [
                'code' => '<?php
                    final class A {
                        public function __construct() { echo "a"; }
                    }
                    final class B {
                        public function __construct() { echo "b"; }
                    }

                    function f(A $a, B $b): void {
                        h(new $a(), new (get_class($b))());
                    }

                    function h(A $a, B $b): void {
                        echo $a::class, $b::class;
                    }

                    /** @param array{A, B} $objects */
                    function g(array $objects): void {
                        f($objects[0], $objects[1]);
                    }

                    /** @psalm-suppress MixedArgument */
                    g($GLOBALS["objects"]);',
            ],
            'declarationThatNeverRunsReplacedByAClassAlias' => [
                'code' => '<?php
                    if (false) {
                        class OldName {
                            public function unused(): void {}
                        }
                    }
                    final class NewName {}
                    class_alias(NewName::class, OldName::class);
                    new OldName();',
                'ignored_issues' => ['TypeDoesNotContainType', 'UnusedConstructorCall'],
            ],
            'usedAbstractConstructorInstantiatedFromSelfClassString' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    abstract class Base {
                        public function __construct(public int $a) {}

                        /** @param class-string<self> $class */
                        public static function make(string $class): int {
                            return (new $class(1))->a;
                        }
                    }

                    final class Child extends Base {}

                    echo Child::make(Child::class);',
            ],
            'usedMethodReferencedByString' => [
                'code' => '<?php
                    final class A {
                        static function b(): void {}
                    }
                    $methodRef = "A::b";
                    $methodRef();',
            ],
            'usedMethodReferencedByStringWithLeadingBackslash' => [
                'code' => '<?php
                    final class A {
                        static function b(): void {}
                    }
                    $methodRef = "\A::b";
                    $methodRef();',
            ],
            'privateMethodNamedByAReturnedCallableArray' => [
                'code' => '<?php
                    final class Command {
                        public function handler(): callable {
                            return [$this, "handle"];
                        }

                        private function handle(): void {}
                    }

                    $handler = (new Command)->handler();
                    $handler();',
            ],
            'privateMethodNamedByACallableArrayStoredInAProperty' => [
                'code' => '<?php
                    final class Command {
                        /** @var list<callable> */
                        public array $handlers = [];

                        public function register(): void {
                            $this->handlers[] = [$this, "handle"];
                        }

                        private function handle(): void {}
                    }

                    $command = new Command;
                    $command->register();
                    foreach ($command->handlers as $handler) {
                        $handler();
                    }',
            ],
            'privateMethodNamedByAReturnedCallableString' => [
                'code' => '<?php
                    final class Command {
                        public static function handler(): string {
                            return "Command::handle";
                        }

                        private static function handle(): void {}
                    }

                    $handler = Command::handler();
                    $handler();',
            ],
            'privateMethodNamedByACallableStringForATemplatedCallableParam' => [
                'code' => '<?php
                    final class Sorter {
                        /** @param ArrayObject<int, int> $items */
                        public function sort(ArrayObject $items): void {
                            $items->uasort("Sorter::compare");
                        }

                        private static function compare(int $a, int $b): int {
                            return $a <=> $b;
                        }
                    }

                    (new Sorter)->sort(new ArrayObject([2, 1]));',
                'ignored_issues' => ['UnusedReturnValue'],
            ],
            'arrayPushFunctionCall' => [
                'code' => '<?php
                    $a = [];

                    array_push($a, strlen("hello"));

                    echo $a[0];',
            ],
            'callMethodThatUpdatesStaticVar' => [
                'code' => '<?php
                    final class References {
                        /**
                         * @var array<string, string>
                         */
                        public static $foo = [];

                        /**
                         * @param array<string, string> $map
                         */
                        public function bar(array $map) : void {
                            self::$foo += $map;
                        }
                    }

                    (new References)->bar(["a" => "b"]);',
            ],
            'promotedPropertyIsUsed' => [
                'code' => '<?php
                    final class Test {
                        public function __construct(public int $id, public string $name) {}
                    }

                    $test = new Test(1, "ame");
                    echo $test->id;
                    echo $test->name;',
            ],
            'unusedNoReturnFunctionCall' => [
                'code' => '<?php
                    /**
                     * @return no-return
                     *
                     * @pure
                     *
                     * @throws RuntimeException
                     */
                    function invariant_violation(string $message): void
                    {
                        throw new RuntimeException($message);
                    }

                    /**
                     * @pure
                     */
                    function reverse(string $string): string
                    {
                        if ("" === $string) {
                            invariant_violation("i do not like empty strings.");
                        }

                        return strrev($string);
                    }',
            ],
            'unusedByReferenceFunctionCall' => [
                'code' => '<?php
                    function bar(string &$str): string
                    {
                        $str .= "foo";

                        return $str;
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar($f);

                        return $f;
                    }',
            ],
            'unusedVoidByReferenceFunctionCall' => [
                'code' => '<?php
                    function bar(string &$str): void
                    {
                        $str .= "foo";
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar($f);

                        return $f;
                    }',
            ],
            'unusedNamedByReferenceFunctionCall' => [
                'code' => '<?php
                    function bar(string $c = "", string &$str = ""): string
                    {
                        $c .= $str;
                        $str .= $c;

                        return $c;
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar(str: $f);

                        return $f;
                    }',
            ],
            'unusedNamedByReferenceFunctionCallV2' => [
                'code' => '<?php
                    function bar(string &$st, string &$str = ""): string
                    {
                        $st .= $str;

                        return $st;
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar(st: $f);

                        return $f;
                    }',
            ],
            'unusedNamedByReferenceFunctionCallV3' => [
                'code' => '<?php
                    function bar(string &$st, ?string &$str = ""): string
                    {
                        $st .= (string) $str;

                        return $st;
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar(st: $f, str: $c);

                        return $f;
                    }',
            ],
            'unusedNamedByReferenceVariadicFunctionCall' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function bar(string &...$strings): int
                    {
                        return count($strings);
                    }

                    function baz(): string
                    {
                        $f = "foo";
                        bar(str: $f);

                        return $f;
                    }',
            ],
            'functionCallUsedInThrow' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function getException(): \Exception
                    {
                        return new \Exception();
                    }

                    throw getException();',
            ],
            'nullableMethodCallIsUsed' => [
                'code' => '<?php
                    final class Test {
                        public function test(): void {
                        }
                    }

                    final class TestFactory {
                        /**
                         * @psalm-pure
                         */
                        public function create(bool $returnNull): ?Test {
                            if ($returnNull) {
                                return null;
                            }

                            return new Test();
                        }
                    }

                    $factory = new TestFactory();
                    $factory->create(false)?->test();

                    $exception = new \Exception();

                    throw ($exception->getPrevious() ?? $exception);',
            ],
            'publicPropertyReadInFile' => [
                'code' => '<?php
                    final class A {
                        public string $a;

                        public function __construct() {
                            $this->a = "hello";
                        }
                    }

                    $foo = new A();
                    echo $foo->a;',
            ],
            'publicPropertyReadInMethod' => [
                'code' => '<?php
                    final class A {
                        public string $a = "hello";
                    }

                    final class B {
                        public function foo(A $a): void {
                            if ($a->a === "goodbye") {}
                        }
                    }

                    (new B)->foo(new A());',
            ],
            'privatePropertyReadInMethod' => [
                'code' => '<?php
                    final class A {
                        private string $a;

                        public function __construct() {
                            $this->a = "hello";
                        }

                        public function emitA(): void {
                            echo $this->a;
                        }
                    }

                    (new A())->emitA();',
            ],
            'fluentMethodsAllowed' => [
                'code' => '<?php
                    final class A {
                        public function foo(): static {
                            return $this;
                        }

                        public function bar(): static {
                            return $this;
                        }
                    }

                    (new A())->foo()->bar();',
            ],
            'fluentMethodDelegatingToAnotherFluentCallAllowed' => [
                'code' => '<?php
                    final class Query {
                        /** @return $this */
                        public function where(string $column): static {
                            echo $column;
                            return $this;
                        }

                        /** @return $this */
                        public function active() {
                            return $this->where("active");
                        }
                    }

                    $query = new Query();
                    $query->where("a");
                    $query->active();',
            ],
            'overrideInheritingReturnsThisDelegatingToAnotherFluentCallAllowed' => [
                'code' => '<?php
                    class ParentQ {
                        /** @return $this */
                        public function a() {
                            echo "p";
                            return $this;
                        }

                        /** @return $this */
                        public function b() {
                            echo "b";
                            return $this;
                        }
                    }

                    final class ChildQ extends ParentQ {
                        public function a(): static {
                            return $this->b();
                        }
                    }

                    (new ChildQ())->a();
                    (new ParentQ())->a();
                    (new ParentQ())->b();',
            ],
            'unusedInterfaceReturnValueWithImplementingClassSuppressed' => [
                'code' => '<?php
                    interface IWorker {
                        /** @psalm-suppress PossiblyUnusedReturnValue */
                        public function work(): bool;
                    }

                    final class Worker implements IWorker{
                        public function work(): bool {
                            return true;
                        }
                    }

                    function f(IWorker $worker): void {
                        $worker->work();
                    }

                    f(new Worker());',
            ],
            'interfaceReturnValueWithImplementingAndAbstractClass' => [
                'code' => '<?php
                    interface IWorker {
                        public function work(): int;
                    }

                    abstract class AbstractWorker implements IWorker {
                        public function work(): int {
                            return 0;
                        }
                    }

                    final class Worker extends AbstractWorker {
                        public function work(): int {
                            return 1;
                        }
                    }

                    final class AnotherWorker extends AbstractWorker {}

                    function f(IWorker $worker): void {
                        echo $worker->work();
                    }

                    f(new Worker());
                    f(new AnotherWorker());',
            ],
            'methodReturnValueUsedInThrow' => [
                'code' => '<?php
                    final class A {
                        public function foo() : Exception {
                            return new Exception;
                        }
                    }
                    throw (new A)->foo();
                ',
            ],
            'staticMethodReturnValueUsedInThrow' => [
                'code' => '<?php
                    final class A {
                        public static function foo() : Exception {
                            return new Exception;
                        }
                    }
                    throw A::foo();
                ',
            ],
            'variableUsedAsUnaryMinusOperand' => [
                'code' => '<?php
                    function f(): int
                    {
                        $a = 1;
                        $b = -$a;
                        return $b;
                    }
                ',
            ],
            'variableUsedAsUnaryPlusOperand' => [
                'code' => '<?php
                    function f(): int
                    {
                        $a = 1;
                        $b = +$a;
                        return $b;
                    }
                ',
            ],
            'variableUsedInBacktick' => [
                'code' => '<?php
                    $used = "echo";
                    /** @psalm-suppress ForbiddenCode */
                    `$used`;
                ',
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'notUnevaluatedFunction' => [
                'code' => '<?php
                    /** @return never */
                    function neverReturns(){
                        die();
                    }
                    unrelated();
                    neverReturns();

                    function unrelated():void{
                        echo "hello";
                    }',
            ],
            'NotUnusedWhenAssert' => [
                'code' => '<?php

                    final class A {
                        public function getVal(?string $val): string {
                            $this->assert($val);

                            return $val;
                        }

                        /**
                         * @psalm-assert string $val
                         * @psalm-mutation-free
                         */
                        private function assert(?string $val): void {
                            if (null === $val) {
                                throw new Exception();
                            }
                        }
                    }

                    $a = new A();
                    echo $a->getVal(null);',
            ],
            'NotUnusedWhenAssertIsInheritedByAnUndocumentedOverride' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    abstract class Checker {
                        /** @psalm-assert string $val */
                        abstract public function check(?string $val): void;
                    }

                    /** @psalm-immutable */
                    final class StringChecker extends Checker {
                        public function check(?string $val): void {
                            if ($val === null) {
                                throw new Exception();
                            }
                        }
                    }

                    function getVal(StringChecker $checker, ?string $val): string {
                        $checker->check($val);

                        return $val;
                    }

                    echo getVal(new StringChecker(), null);',
            ],
            'NotUnusedWhenAssertIsInheritedByAnUndocumentedStaticOverride' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    abstract class Checker {
                        /** @psalm-assert string $val */
                        abstract public static function check(?string $val): bool;
                    }

                    /** @psalm-immutable */
                    final class StringChecker extends Checker {
                        public static function check(?string $val): bool {
                            return $val !== null;
                        }
                    }

                    function getVal(?string $val): string {
                        StringChecker::check($val);

                        return $val;
                    }

                    echo getVal(null);',
            ],
            'NotUnusedWhenThrows' => [
                'code' => '<?php
                    declare(strict_types=1);

                    /** @psalm-immutable */
                    final class UserList
                    {
                        /**
                         * @throws InvalidArgumentException
                         */
                        public function validate(): void
                        {
                            // Some validation happens here
                            throw new \InvalidArgumentException();
                        }
                    }

                    $a = new UserList();
                    $a->validate();
                    ',
            ],
            '__halt_compiler_no_usage_check' => [
                'code' => '<?php
                    exit(0);
                    __halt_compiler();
                    foobar
                ',
            ],
            'privatePropertyReadByALiteralNameInMethod' => [
                'code' => '<?php
                    final class A {
                        private int $foo = 1;
                        private int $bar = 2;

                        public function sum(): int {
                            $name = "bar";

                            return $this->{"foo"} + $this->$name;
                        }
                    }

                    echo (new A())->sum();',
            ],
            'privateStaticPropertyReadAfterExtract' => [
                'code' => '<?php
                    final class A {
                        private static int $foo = 1;

                        /** @param array<string, mixed> $values */
                        public static function show(array $values): void {
                            extract($values);
                            print_r(self::$foo);
                        }
                    }

                    A::show([]);',
            ],
            'usedPropertyAsAssignmentKey' => [
                'code' => '<?php
                    final class A {
                        public string $foo = "bar";
                        public array $bar = [];
                    }

                    $a = new A();
                    $a->bar[$a->foo] = "bar";
                    print_r($a->bar);',
            ],
            'psalm-api with unused class' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class A {}
                    PHP,
            ],
            'psalm-api with unused public and protected property' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    class A {
                        public int $b = 0;
                        protected int $c = 0;
                    }
                    PHP,
            ],
            'psalm-api with unused public and protected method' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    class A {
                        public function b(): void {}
                        protected function c(): void {}
                    }
                    PHP,
            ],
            'psalm-api on unused public method' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @psalm-api */
                        public function b(): void {}
                    }
                    new A;
                    PHP,
            ],
            'api with unused class' => [
                'code' => <<<'PHP'
                    <?php
                    /** @api */
                    final class A {}
                    PHP,
            ],
            'api on unused public method' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @api */
                        public function b(): void {}
                    }
                    new A;
                    PHP,
            ],
            'callNeverReturnsSuppressed' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return never
                     */
                    function foo() : void {}

                    /** @psalm-suppress NoValue */
                    $a = foo();
                    print_r($a);',
            ],
            'useNeverReturnsAsArgSuppressed' => [
                'code' => '<?php
                    namespace Foo;
                    /**
                     * @psalm-suppress InvalidReturnType
                     * @return never
                     */
                    function foo() : void {}

                    /** @psalm-suppress UnusedParam */
                    function bar(string $s) : void {}

                    /** @psalm-suppress NoValue */
                    bar(foo());
                    echo "hello";',
            ],
            'newRelicCallsWithDiscardedResultAreUsed' => [
                'code' => '<?php
                    function report(): void {
                        newrelic_custom_metric("Custom/Foo", 1.0);
                        newrelic_record_datastore_segment(static fn (): int => 1, ["product" => "x", "collection" => 12345, "databaseName" => null]);
                        newrelic_set_user_attributes("u", "a", "p");
                        newrelic_get_browser_timing_header(false);
                        newrelic_set_user_id("id");
                        newrelic_notice_error(new Exception("e"));
                        $h = [];
                        newrelic_insert_distributed_trace_headers(headers: $h);
                    }

                    report();',
            ],
            'propertyReadInDestructorIsUsed' => [
                'code' => '<?php
                    final class Greeter {
                        public function __construct(private string $name) {
                            echo "Hello, {$this->name}!\n";
                        }

                        public function __destruct() {
                            echo "Goodbye, {$this->name}!\n";
                        }
                    }

                    $greeter = new Greeter("World");
                    unset($greeter);',
            ],
            'privateMethodCalledOnlyFromDestructorIsUsed' => [
                'code' => '<?php
                    final class A {
                        public function __destruct() {
                            $this->close();
                        }

                        private function close(): void {
                            echo "closed";
                        }
                    }

                    new A();',
            ],
            'privateMethodsOnlyCalledOnASubclassAreUsed' => [
                'code' => '<?php
                    class Shape {
                        private function area(): int { return 1; }
                        private static function count(): int { return 1; }

                        public static function test(Square $square): int {
                            return $square->area() + Square::count();
                        }
                    }

                    final class Square extends Shape {}

                    echo Shape::test(new Square());',
            ],
            'destructorInheritedFromAbstractParentIsUsed' => [
                'code' => '<?php
                    abstract class P {
                        public function __destruct() {
                            $this->close();
                        }

                        abstract protected function close(): void;
                    }

                    final class Q extends P {
                        private string $name = "q";

                        protected function close(): void {
                            echo $this->name;
                        }
                    }

                    new Q();',
            ],
            'destructorFromTraitIsUsed' => [
                'code' => '<?php
                    trait T {
                        public function __destruct() {
                            $this->close();
                        }
                    }

                    final class A {
                        use T;

                        private function close(): void {
                            echo "closed";
                        }
                    }

                    new A();',
            ],
            'propertyReadInImplicitlyCalledMagicMethodsIsUsed' => [
                'code' => '<?php
                    final class A {
                        private string $a = "a";
                        private string $b = "b";
                        private string $c = "c";
                        private string $d = "d";
                        private string $e = "e";
                        private string $f = "f";
                        private string $g = "g";
                        private static string $h = "h";

                        /** @return list<string> */
                        public function __sleep(): array { return [$this->a]; }
                        public function __wakeup(): void { echo $this->b; }
                        /** @return array<string, string> */
                        public function __serialize(): array { return ["c" => $this->c]; }
                        /** @param array<string, string> $data */
                        public function __unserialize(array $data): void { echo $this->d, $data["c"]; }
                        /** @return array<string, string> */
                        public function __debugInfo(): array { return ["e" => $this->e]; }
                        public function __isset(string $name): bool { return $name === $this->f; }
                        public function __unset(string $name): void { echo $this->g, $name; }
                        /** @param array<string, string> $_properties */
                        public static function __set_state(array $_properties): self { echo self::$h; return new self(); }
                    }

                    echo serialize(new A());',
            ],
            'implicitlyCalledMagicMethodsOfUsedClassAreNotReported' => [
                'code' => '<?php
                    final class Single {
                        private static ?self $instance = null;
                        private function __construct() {}
                        private function __clone() {}
                        public static function get(): self { return self::$instance ??= new self(); }
                    }

                    final class AllMagic {
                        public function __destruct() {}
                        public function __clone() {}
                        public function __invoke(): void {}
                        public function __isset(string $k): bool { return $k === ""; }
                        public function __unset(string $k): void { echo $k; }
                        /** @return list<string> */
                        public function __sleep(): array { return []; }
                        public function __wakeup(): void {}
                        /** @return array<string, mixed> */
                        public function __serialize(): array { return []; }
                        /** @param array<string, mixed> $data */
                        public function __unserialize(array $data): void { echo count($data); }
                        /** @param array<string, mixed> $a */
                        public static function __set_state(array $a): self { echo count($a); return new self(); }
                        /** @return array<string, mixed> */
                        public function __debugInfo(): array { return []; }
                        public function __toString(): string { return ""; }
                    }

                    echo get_class(Single::get());
                    new AllMagic();',
            ],
            'callStaticReachedByPseudoStaticCallIsUsed' => [
                'code' => '<?php
                    /**
                     * @method static string make(string $name)
                     */
                    final class Factory {
                        private static string $prefix = "made: ";

                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return self::$prefix . $name;
                        }
                    }

                    echo Factory::make("x");',
            ],
            'callStaticReachedByFirstClassCallableIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }
                    }

                    $make = Factory::make(...);
                    echo $make("x");',
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callStaticReachedByPseudoStaticFirstClassCallableIsUsed' => [
                'code' => '<?php
                    /**
                     * @method static string make(string $name)
                     */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }
                    }

                    $make = Factory::make(...);
                    echo $make("x");',
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callStaticReachedByLiteralNameFirstClassCallableIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }
                    }

                    $name = "make";
                    $make = Factory::$name(...);
                    $make("x");',
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callStaticReachedByPrivateAndProtectedMethodCallsFromOutsideIsUsed' => [
                'code' => '<?php
                    final class Factory {
                        private static function make(): string {
                            return "private";
                        }

                        protected static function build(): string {
                            return "protected";
                        }

                        public static function hidden(): string {
                            return self::make() . self::build();
                        }

                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }
                    }

                    echo Factory::hidden();
                    echo Factory::make();
                    echo Factory::build();',
                'ignored_issues' => ['InaccessibleMethod'],
            ],
            'callStaticReachedByUndeclaredStaticCallOnChildIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    abstract class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name;
                        }
                    }

                    final class Child extends Base {}

                    Child::make("x");',
            ],
            'callStaticReachedByParentCallWithoutCallIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    abstract class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name;
                        }
                    }

                    final class Child extends Base {
                        public function run(): void {
                            parent::make();
                        }
                    }

                    (new Child())->run();',
            ],
            'callStaticReachedFromStaticMethodOfClassWithCallIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name;
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name;
                        }

                        public static function run(): void {
                            self::make();
                            static::other();
                        }
                    }

                    Factory::run();
                    (new Factory())->other();',
            ],
            'callStaticReachedFromClosureWithoutThisInStaticMethodIsUsed' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name;
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name;
                        }

                        public static function run(): void {
                            $create = function (): Closure {
                                return self::make(...);
                            };
                            $create()();
                        }
                    }

                    Factory::run();
                    (new Factory())->other();',
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callStaticReachedFromParentInstanceMethodWherePossiblyNotInstanceIsUsed' => [
                'code' => '<?php
                    class Base {
                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name;
                        }

                        public function run(): void {
                            Child::make();
                        }
                    }

                    /** @psalm-no-seal-methods */
                    final class Child extends Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name;
                        }
                    }

                    (new Base())->run();
                    (new Child())->other();',
            ],
            'suppressUnusedPropertyOnTheConstructorOfAPromotedProperty' => [
                'code' => '<?php
                    final class Test
                    {
                        /** @psalm-suppress PossiblyUnusedProperty */
                        public function __construct(public bool $result)
                        {
                        }
                    }

                    new Test(true);',
            ],
            'suppressUnusedPrivatePropertyOnTheConstructorOfAPromotedProperty' => [
                'code' => '<?php
                    final class Test
                    {
                        /** @psalm-suppress UnusedProperty */
                        public function __construct(private bool $result)
                        {
                        }
                    }

                    new Test(true);',
            ],
            'suppressUnusedPropertyOnAPromotedProperty' => [
                'code' => '<?php
                    final class Test
                    {
                        public function __construct(
                            /** @psalm-suppress PossiblyUnusedProperty */
                            public bool $result,
                        ) {
                        }
                    }

                    new Test(true);',
            ],
            'variableReadThroughAVariableVariableInAnIfIsUsed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    function read(bool $flag): void {
                        $demo = 'hello world!';
                        $name = 'demo';

                        if ($flag) {
                            echo (string) $$name;
                        }
                    }
                    PHP,
                'ignored_issues' => ['MixedAssignment'],
            ],
            'variableReadThroughAVariableVariableIsUsed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    function read(): void {
                        $demo = 'hello world!';
                        $name = 'demo';

                        echo (string) $$name;
                    }
                    PHP,
                'ignored_issues' => ['MixedAssignment'],
            ],
            'variableReadThroughABracedVariableVariableIsUsed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    function read(): void {
                        $demo = 'hello world!';
                        $name = 'demo';

                        echo (string) ${$name};
                    }
                    PHP,
                'ignored_issues' => ['MixedAssignment'],
            ],
            'paramOfAMethodIsNotUnusedAfterEval' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class Demo
                    {
                        public function run(): void
                        {
                            $this->test(['k' => '1']);
                        }

                        protected function test(array $in): void
                        {
                            echo count($in);
                            eval('1;');
                        }
                    }
                    PHP,
            ],
            'paramOfAMethodIsNotUnusedAfterExtract' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class Demo
                    {
                        public function run(): void
                        {
                            $this->test(['k' => '1']);
                        }

                        protected function test(array $in): void
                        {
                            echo count($in);
                            extract($_GET);
                        }
                    }
                    PHP,
            ],
            'assignmentInABranchThatBreaksIsSeenAfterTheLoop' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        foreach ([1, 2] as $_) {
                            try {
                                if ($b) {
                                    $test = "broke";
                                    break;
                                }
                            } catch (Exception $e) {
                            }
                        }

                        return $test;
                    }

                    echo test(true);',
            ],
            'assignmentUsedInACatchThatAlwaysReturnsIsNotUnused' => [
                'code' => '<?php
                    function test(): string {
                        $x = "initial";

                        try {
                            $x = "modified";
                            throw new RuntimeException();
                        } catch (RuntimeException $e) {
                            return $x;
                        }
                    }

                    echo test();',
            ],
            'assignmentInABranchUsedInACatchThatAlwaysReturnsIsNotUnused' => [
                'code' => '<?php
                    function test(bool $flag): string {
                        $x = "initial";

                        try {
                            if ($flag) {
                                $x = "modified";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            return $x;
                        }

                        return "done";
                    }

                    echo test(true);',
            ],
            'assignmentBeforeAThrowIsSeenAfterTheTryWhereAnotherMatchingCatchGoesOn' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $x = "initial";

                        try {
                            if ($b) {
                                $x = "thrown";
                                throw new RuntimeException();
                            }
                        } catch (LogicException $e) {
                            return "logic";
                        } catch (RuntimeException $e) {
                        }

                        return $x;
                    }

                    echo test(true);',
            ],
            'assignmentInABranchThatThrowsIsSeenAfterTheCatch' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            if ($b) {
                                $test .= " true";
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }

                        return $test . "\n";
                    }

                    echo test(false);
                    echo test(true);',
            ],
            'assignmentInABranchThatThrowsIsSeenInTheCatch' => [
                'code' => '<?php
                    function test(bool $b): void {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                            echo $test;
                        }
                    }

                    test(true);',
            ],
            'assignmentInABranchThatThrowsIsSeenInTheLaterCatchThatTakesIt' => [
                'code' => '<?php
                    function test(bool $b): void {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new RuntimeException();
                            }
                        } catch (LogicException $e) {
                        } catch (RuntimeException $e) {
                            echo $test;
                        }
                    }

                    test(true);',
            ],
            'assignmentInABranchThatThrowsInANestedTryIsSeenAfterTheOuterTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            try {
                                if ($b) {
                                    $test = "thrown";
                                    throw new Exception();
                                }
                            } catch (InvalidArgumentException $e) {
                            }
                        } catch (Exception $e) {
                        }

                        return $test;
                    }

                    echo test(true);',
            ],
            'methodOnlyCalledFromPromotedPropertyHook' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public string $foo {
                                set(string $value) {
                                    $this->foo = self::sanitized($value);
                                }
                            }
                        ) {}

                        protected static function sanitized(string $value): string {
                            return ucfirst(trim($value));
                        }
                    }

                    $foo = new Foo(" foo ");
                    echo $foo->foo;',
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'privateMethodOnlyCalledFromPropertyHook' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            get => $this->compute();
                        }
                        private function compute(): string { return "a"; }
                    }
                    echo (new Foo())->name;',
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'returnValueOfAnInheritedMethodIsUsedThroughTheChild' => [
                'code' => '<?php
                    class P {
                        public function foo(): int {
                            return 1;
                        }
                    }
                    final class C extends P {}

                    echo (new C())->foo();',
            ],
            'traitMethodOfAParentClassCalledThroughTheChild' => [
                'code' => '<?php
                    trait T {
                        public function foo(): void {}
                    }
                    class P {
                        use T;
                    }
                    class C extends P {}
                    final class D extends C {}

                    (new D())->foo();',
            ],
            'methodsNamedByCallablesGivenToAClosureParamAreUsed' => [
                'code' => '<?php
                    final class Handler
                    {
                        public function method(): void {}
                        public static function named(): void {}
                    }

                    function takesClosure(Closure $closure): void { $closure(); }

                    takesClosure([new Handler(), "method"]);
                    takesClosure("Handler::named");',
                'ignored_issues' => ['InvalidArgument', 'ArgumentTypeCoercion'],
            ],
        ];
    }

    /**
     * @return array<string,array{code:string,error_message:string,error_levels?:list<string>,php_version?:string}>
     * @psalm-pure
     */
    public static function providerInvalidCodeParse(): array
    {
        return [
            'globalBoundBeforeACallThatWritesItIsUnusedWithoutAReadAfterTheCall' => [
                'code' => '<?php
                    function write(): void {
                        /** @var int $x */
                        global $x;
                        $x = 2;
                    }

                    function read(): void {
                        /** @var int $x */
                        global $x;
                        write();
                    }

                    read();',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'unusedConstructorOfAClassWhoseParentIsInstantiatedByName' => [
                'code' => '<?php
                    class Shape {}

                    final class Square extends Shape {
                        public function __construct(public float $side) {}
                    }

                    interface Task {}

                    /** @param class-string<Task> $task */
                    function run(string $task): string {
                        return (new $task())::class;
                    }

                    function area(Square $square): float {
                        return $square->side;
                    }

                    /** @var class-string<Task> $task */
                    $task = $_ENV["task"];
                    /** @var Square $square */
                    $square = unserialize("");

                    echo (new Shape())::class, run($task), area($square);',
                'error_message' => 'Cannot find any calls to method Square::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unusedConstructorOfAClassWhoseParentWithAConstructorIsInstantiatedByName' => [
                'code' => '<?php
                    class Shape {
                        public function __construct(public float $size) {}

                        public static function unit(): self {
                            return new self(1.0);
                        }
                    }

                    final class Square extends Shape {
                        public function __construct(public float $side) {
                            parent::__construct($side);
                        }
                    }

                    function area(Square $square): float {
                        return $square->side;
                    }

                    /** @var Square $square */
                    $square = unserialize("");

                    echo (new Shape(2.0))->size, Shape::unit()->size, area($square);',
                'error_message' => 'Cannot find any calls to method Square::__construct',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unusedConstructorOfAClassWhoseSiblingIsInstantiatedByNewStatic' => [
                'code' => '<?php
                    abstract class Shape {}

                    /** @api */
                    class Circle extends Shape {
                        public function __construct(public float $radius) {}

                        public static function make(): static {
                            return new static(2.0);
                        }
                    }

                    final class Square extends Shape {
                        public function __construct(public float $side) {}
                    }

                    /** @var Square $square */
                    $square = unserialize("");

                    echo Circle::make()->radius, $square->side;',
                'error_message' => 'Cannot find any calls to method Square::__construct',
                'error_levels' => ['UnsafeInstantiation'],
                'php_version' => '8.0',
            ],
            'unusedConstructorWhenOnlyThatOfASiblingIsCalled' => [
                'code' => '<?php
                    interface Task {}

                    final class Greet implements Task {
                        public function __construct() {
                            echo "hello";
                        }
                    }

                    final class Leave implements Task {
                        public function __construct() {
                            echo "bye";
                        }
                    }

                    echo (new Greet())::class, Leave::class;',
                'error_message' => 'Cannot find any calls to method Leave::__construct',
            ],
            'unusedConstructorOfAChildOfAnInternalClass' => [
                'code' => '<?php
                    final class Leave extends stdClass {
                        public function __construct() {
                            echo "bye";
                        }
                    }

                    echo Leave::class;',
                'error_message' => 'Cannot find any calls to method Leave::__construct',
            ],
            'unusedPrivateConstructorWithABody' => [ // #10075
                'code' => '<?php
                    final class Events {
                        public const POST_SET_DATA = "form.post_set_data";

                        private function __construct()
                        {
                            echo "created";
                        }
                    }

                    echo Events::POST_SET_DATA;',
                'error_message' => 'UnusedConstructor',
            ],
            'unusedPrivateConstructorWithAParameter' => [ // #10075
                'code' => '<?php
                    final class Events {
                        public const POST_SET_DATA = "form.post_set_data";

                        private function __construct(int $id)
                        {
                        }
                    }

                    echo Events::POST_SET_DATA;',
                'error_message' => 'UnusedConstructor',
                'error_levels' => ['UnusedParam'],
            ],
            'privateMethodNotNamedByALiteralIsUnused' => [
                'code' => '<?php
                    final class Foo {
                        private function a(): void {}
                        private function b(): void {}

                        public function run(): void {
                            $m = "a";
                            $this->$m();
                        }
                    }

                    (new Foo())->run();',
                'error_message' => 'UnusedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:42',
            ],
            'methodNamedAsThePrivateOneItsParentCallsIsUnused' => [
                'code' => '<?php
                    class Shape {
                        private function area(): int { return 1; }
                        public static function test(Square $square): int { return $square->area(); }
                    }

                    final class Square extends Shape {
                        public function area(): int { return 2; }
                    }

                    echo Shape::test(new Square());',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'privatePropertyNamedAsAColumnOutsideItsClassIsUnused' => [
                'code' => '<?php
                    final class Row {
                        public function __construct(public int $id, private string $secret) {}
                    }

                    /**
                     * @param list<Row> $rows
                     * @return array<int, mixed>
                     */
                    function secrets(array $rows): array {
                        return array_column($rows, "secret", "id");
                    }

                    echo count(secrets([new Row(1, "a")]));',
                'error_message' => 'UnusedProperty',
                'php_version' => '8.0',
            ],
            'privatePropertyReadByVariableNameHasPotentialReferences' => [
                'code' => '<?php
                    final class A {
                        private int $foo = 1;

                        public function get(string $name): mixed { return $this->$name; }
                    }

                    echo (string) (new A)->get("foo");',
                'error_message' => 'Cannot find explicit references to private property A::$foo (but did find some potential references',
                'php_version' => '8.0',
            ],
            'protectedPropertyOfAChildReadAsAColumnFromASiblingScopeIsUnused' => [
                'code' => '<?php
                    class Row {
                        public function __construct(public int $id) {}
                    }

                    final class ChildRow extends Row {
                        public function __construct(int $id, protected string $note) {
                            parent::__construct($id);
                        }
                    }

                    final class Sibling extends Row {
                        /**
                         * @param list<ChildRow> $rows
                         * @return array<int, mixed>
                         */
                        public function notes(array $rows): array {
                            return array_column($rows, "note", "id");
                        }
                    }

                    echo count((new Sibling(1))->notes([new ChildRow(1, "a")]));',
                'error_message' => 'Cannot find any references to property ChildRow::$note',
                'php_version' => '8.0',
            ],
            'propertyNotDeclaredByAnInterfaceOfItsClassIsUnused' => [
                'code' => '<?php
                    interface Named
                    {
                        public string $name { get; }
                    }

                    final class Book implements Named
                    {
                        public string $name = "b";
                        public string $isbn = "x";
                    }

                    function title(Named $n): string
                    {
                        return $n->name;
                    }

                    echo title(new Book());',
                'error_message' => 'PossiblyUnusedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:39 - Cannot find any references to property Book::$isbn',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyOfAParentRedeclaredByAChildImplementingAnInterfacePropertyIsUnused' => [
                'code' => '<?php
                    interface Shape
                    {
                        public int $sides { get; }
                    }

                    abstract class Base
                    {
                        public int $sides = 4;
                    }

                    final class Square extends Base implements Shape
                    {
                        public int $sides = 5;
                    }

                    function describe(Shape $shape): string
                    {
                        return $shape->sides . " sides";
                    }

                    echo describe(new Square());',
                'error_message' => 'PossiblyUnusedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Cannot find any references to property Base::$sides',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyOnlyWrittenAtAStringOffset' => [
                'code' => '<?php
                    final class A {
                        public string $s = "abc";
                    }

                    function f(A $a): void {
                        $a->s[0] = "x";
                    }

                    f(new A());',
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'propertyNotReadAsAColumnByArrayColumnIsUnused' => [
                'code' => '<?php
                    final class Row {
                        public function __construct(public int $id, public string $name, public string $unused) {}
                    }

                    /**
                     * @param list<Row> $rows
                     * @return list<string>
                     */
                    function names(array $rows): array {
                        return array_column($rows, "name");
                    }

                    echo count(names([new Row(1, "a", "b")]));',
                'error_message' => 'PossiblyUnusedProperty',
                'php_version' => '8.0',
            ],
            'variableAssignedAfterAVariableVariableIsStillChecked' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    function read(): void {
                        $demo = 'hello world!';
                        $name = 'demo';

                        echo (string) $$name;

                        $later = 'unused';
                    }
                    PHP,
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:5',
            ],
            'undefinedVariableAfterAVariableVariableIsStillReported' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    function read(): void {
                        $demo = 'hello world!';
                        $name = 'demo';

                        echo (string) $$name;
                        echo $missing;
                    }
                    PHP,
                'error_message' => 'UndefinedVariable',
            ],
            'postIncrementAsArrayKeyIsAnUnusedAssignment' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): array {
                        $i = 0;

                        return [$i++ => 1];
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'preIncrementStatementIsAnUnusedAssignment' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        $i = 0;
                        ++$i;
                    }',
                'error_message' => 'UnusedVariable',
            ],
            'assignmentNotCapturedByAClosureStaysUnused' => [
                'code' => '<?php
                    function clos(int $other): void {
                        $current = 2;
                        (function () use ($other): void { echo $other; })();
                    }

                    clos(1);',
                'error_message' => 'UnusedVariable',
            ],
            'undefinedClassStaticFirstClassCallable' => [
                'code' => '<?php
                    $callable = Nope::stat(...);',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classExistsGuardedStaticCallAnalysesItsArguments' => [
                'code' => '<?php
                    if (class_exists("Nope")) {
                        Nope::stat($undefined);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'functionExistsGuardedCallAnalysesItsArguments' => [
                'code' => '<?php
                    if (function_exists("nope_fn")) {
                        nope_fn($undefined);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'methodOfAShadowedMixinIsReportedAsUnused' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first() { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Post {
                        /** @psalm-api */
                        public function __call(string $name, array $args) { return null; }
                    }

                    echo (new Labels)::class;
                    echo (new Post)->first() ? "a" : "b";',
                'error_message' => 'PossiblyUnusedMethod - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:41 - Cannot find any calls to method Labels::first',
            ],
            'callStaticOfAClassWithoutStaticMagicCallsIsReportedAsUnused' => [
                'code' => '<?php
                    final class Forwarder {
                        /** @param mixed[] $arguments */
                        public static function __callStatic(string $name, array $arguments): string
                        {
                            return $name;
                        }

                        public static function real(): string
                        {
                            return "real";
                        }
                    }

                    echo Forwarder::real();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'unusedParamOfARegularPublicMethodIsStillReported' => [
                'code' => '<?php
                    final class Reader {
                        public function read(string $path, string $unused): string
                        {
                            return $path;
                        }
                    }

                    echo (new Reader())->read("x", "y");',
                'error_message' => 'UnusedParam',
            ],
            'unusedVariableSuppressionDoesNotReachOtherStatements' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        /** @psalm-suppress UnusedVariable */
                        $a = 1;
                        $b = 2;
                    }',
                'error_message' => 'b is never referenced',
            ],
            'unusedVariableIsNotSuppressedByAnotherIssueType' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        /** @psalm-suppress UnusedForeachValue */
                        $a = 1;
                    }',
                'error_message' => 'a is never referenced',
            ],
            'unusedVariableSuppressionOfAnUsedVariableIsUnused' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): int {
                        /** @psalm-suppress UnusedVariable */
                        $a = 1;

                        return $a;
                    }',
                'error_message' => 'UnusedPsalmSuppress',
            ],
            'unusedMethodCallAfterArraySplice' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-mutation-free */
                        public function get(): int {
                            return 1;
                        }
                    }

                    /** @param list<int> $list */
                    function f(array $list, A $a): array {
                        array_splice($list, 1);
                        $a->get();

                        return $list;
                    }

                    f([1], new A());',
                'error_message' => 'UnusedMethodCall',
            ],
            'unusedResultOfAPureStaticMethodCall' => [
                'code' => '<?php
                    final class Math
                    {
                        /** @psalm-pure */
                        public static function addOne(int $number): int
                        {
                            return $number + 1;
                        }
                    }

                    Math::addOne(5);',
                'error_message' => 'UnusedMethodCall',
            ],
            'argumentStillReportsPossiblyInvalidArgumentWithUnusedCode' => [
                'code' => '<?php
                    /**
                     * @param array|string $s
                     * @psalm-api
                     */
                    function a($s): string {
                        return ucfirst($s);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'argumentStillReportsInvalidArgumentWithUnusedCode' => [
                'code' => '<?php
                    /** @psalm-api */
                    function a(array $s): string {
                        return ucfirst($s);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'explicitStringCastStillReportsPossiblyInvalidCastWithUnusedCode' => [
                'code' => '<?php
                    /**
                     * @param array|string $s
                     * @psalm-api
                     */
                    function a($s): string {
                        return (string) $s;
                    }',
                'error_message' => 'PossiblyInvalidCast',
            ],
            'explicitStringCastStillReportsInvalidCastWithUnusedCode' => [
                'code' => '<?php
                    /** @psalm-api */
                    function a(array $s): string {
                        return (string) $s;
                    }',
                'error_message' => 'InvalidCast',
            ],
            'interpolationStillReportsPossiblyInvalidCastWithUnusedCode' => [
                'code' => '<?php
                    /**
                     * @param array|string $s
                     * @psalm-api
                     */
                    function a($s): string {
                        return "$s";
                    }',
                'error_message' => 'PossiblyInvalidCast',
            ],
            'paramReferencedByUnusedVariable' => [
                'code' => '<?php
                    function f(int $value): void {
                        $ref = &$value;
                    }

                    f(1);',
                'error_message' => 'UnusedParam',
                'error_levels' => ['UnusedVariable'],
            ],
            'unevaluatedCodeAfterExitInNamespaceWithShebang' => [
                'code' => '#!/usr/bin/env php
<?php
                    namespace Foo;

                    exit(1);
                    echo "unreachable";',
                'error_message' => 'UnevaluatedCode',
            ],
            'codeAfterATryThatReturnsWhoseCatchCallsANeverFunctionIsNotEvaluated' => [
                'code' => '<?php
                    /** @return never */
                    function fail(): void {
                        exit(1);
                    }

                    function f(): int {
                        try {
                            return random_int(0, 1);
                        } catch (Exception $e) {
                            fail();
                        }

                        echo "never reached";
                    }',
                'error_message' => 'UnevaluatedCode - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25',
            ],
            'unusedClass' => [
                'code' => '<?php
                    final class A { }',
                'error_message' => 'UnusedClass',
            ],
            'unusedClassThatOnlyTheConstructorOfATraitOfAClassNeverCreatedUses' => [
                'code' => '<?php
                    final class Tool { public function run(): void { echo 1; } }
                    trait Creates {
                        private string $name;
                        public function __construct() { $this->name = "a"; (new Tool())->run(); }
                        public function name(): string { return $this->name; }
                    }
                    final class User { use Creates; public static function stat(): int { return 1; } }
                    echo User::stat();',
                'error_message' => 'UnusedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
                'error_levels' => ['PossiblyUnusedMethod', 'PossiblyUnusedProperty'],
            ],
            'unusedClassThatOnlyTheInheritedConstructorOfAClassNeverCreatedUses' => [
                'code' => '<?php
                    final class Tool { public function run(): void { echo 1; } }
                    abstract class Provider {
                        protected string $name;
                        public function __construct() { $this->name = "a"; (new Tool())->run(); }
                        public function name(): string { return $this->name; }
                    }
                    final class User extends Provider { public static function stat(): int { return 1; } }
                    echo User::stat();',
                'error_message' => 'UnusedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
                'error_levels' => ['PossiblyUnusedMethod', 'PossiblyUnusedProperty'],
            ],
            'unusedClassWhoseStaticMethodTheConstructorOfItsParentCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            echo static::make();
                        }
                        protected static function make(): string { return "a"; }
                        public function name(): string { return $this->name; }
                    }
                    final class CacheProvider extends Provider {
                        protected static function make(): string { return "b"; }
                    }
                    final class UsedProvider extends Provider {}
                    echo (new UsedProvider())->name();',
                'error_message' => 'Class CacheProvider is never used',
                'error_levels' => ['MissingOverrideAttribute'],
            ],
            'unusedClassWhoseParentCallsItsOwnPrivateMethodThroughStatic' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            echo static::make();
                        }
                        private static function make(): string { return "a"; }
                        public function name(): string { return $this->name; }
                    }
                    final class CacheProvider extends Provider {
                        public function __construct() { parent::__construct(); }
                    }
                    final class UsedProvider extends Provider {}
                    echo (new UsedProvider())->name();',
                'error_message' => 'Class CacheProvider is never used',
                'error_levels' => ['UnsafeStaticAccess'],
            ],
            'unusedClassWhoseMethodTheConstructorOfItsParentCalls' => [
                'code' => '<?php
                    abstract class Provider {
                        protected string $name;
                        public function __construct() {
                            $this->name = "a";
                            if (method_exists($this, "boot")) { $this->boot(); }
                        }
                        public function name(): string { return $this->name; }
                    }
                    final class CacheProvider extends Provider {
                        public function boot(): void { echo "boot"; }
                    }
                    final class UsedProvider extends Provider {}
                    echo (new UsedProvider())->name();',
                'error_message' => 'Class CacheProvider is never used',
                'error_levels' => ['MixedMethodCall'],
            ],
            'unusedClassWhoseStaticMethodTheConstructorOfAnUnusedClassCalls' => [
                'code' => '<?php
                    final class Tool { public static function y(): int { return 1; } }
                    final class Dead {
                        private int $n;
                        public function __construct(int $a) {
                            if ($a > 1) { throw new Exception((string) Tool::y()); }
                            $this->n = $a;
                        }
                        public function n(): int { return $this->n; }
                    }',
                'error_message' => 'Class Tool is never used',
            ],
            'unusedStaticMethodThatAnUnusedConstructorCalls' => [
                'code' => '<?php
                    final class Number {
                        /** @return list<int> */
                        public static function types(): array { return [1]; }
                        public int $n;
                        public function __construct(int $a) {
                            if (!in_array($a, self::types(), true)) { throw new Exception(); }
                            $this->n = $a;
                        }
                        public static function used(): int { return 1; }
                    }
                    echo Number::used();',
                'error_message' => 'Cannot find any calls to method Number::types',
                'error_levels' => ['PossiblyUnusedProperty'],
            ],
            'unusedReturnValueOfAMethodCalledByAMethodWhoseResultTheConstructorUses' => [
                'code' => '<?php
                    final class Out {
                        public function write(): string { echo "a"; return "a"; }
                    }
                    final class Cursor {
                        private int $p;
                        public function __construct(private readonly Out $o) { $this->p = $this->actual(); }
                        private function actual(): int { $this->o->write(); return 1; }
                        public function p(): int { return $this->p; }
                    }
                    echo (new Cursor(new Out()))->p();',
                'error_message' => 'The return value for this method is never used',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classOnlyInTheParamTypeOfAnUnusedClass' => [
                'code' => '<?php
                    final class Item {}

                    /** @psalm-suppress UnusedClass */
                    final class Box {
                        public function add(?Item $item): void {
                            echo $item === null ? 1 : 2;
                        }
                    }',
                'error_message' => 'UnusedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33',
            ],
            'suppressedUnusedClassIsNotAnEntryPoint' => [
                'code' => '<?php
                    interface Entry {
                        public function __invoke(): void;
                    }

                    final class Hook {
                        public function fire(): void {}
                    }

                    // suppressing UnusedClass only silences Plugin: it does not make
                    // Plugin an entry point that keeps the code it references alive
                    /** @psalm-suppress UnusedClass */
                    final class Plugin implements Entry {
                        public function __invoke(): void {
                            (new Hook)->fire();
                        }
                    }

                    function load(Entry $entry): void {
                        $entry();
                    }',
                'error_message' => 'UnusedClass',
            ],
            'suppressedUnusedMethodIsNotAnEntryPoint' => [
                'code' => '<?php
                    final class Hook {
                        public function fire(): void {}
                    }

                    final class A {
                        // suppressing the unused-method issue does not make api() an
                        // entry point: Hook, reachable only from it, is still unused
                        /** @psalm-suppress PossiblyUnusedMethod */
                        public function api(): void {
                            (new Hook)->fire();
                        }
                    }

                    new A();',
                'error_message' => 'UnusedClass',
            ],
            'unusedClassesReferencingEachOther' => [
                'code' => '<?php
                    final class A {
                        public function foo(): B {
                            return new B();
                        }
                    }

                    final class B {
                        public function bar(): A {
                            return new A();
                        }
                    }',
                'error_message' => 'UnusedClass',
            ],
            'unusedMethodsCallingEachOther' => [
                'code' => '<?php
                    final class A {
                        public function foo(): void {
                            $this->bar();
                        }

                        public function bar(): void {
                            $this->foo();
                        }
                    }

                    new A();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'unusedPrivateMethodsCallingEachOther' => [
                'code' => '<?php
                    final class A {
                        private function foo(): void {
                            $this->bar();
                        }

                        private function bar(): void {
                            $this->foo();
                        }
                    }

                    new A();',
                'error_message' => 'UnusedMethod',
            ],
            'unusedMethodOnlyReachedThroughUnusedImplementation' => [
                'code' => '<?php
                    interface Entry {
                        public function __invoke(): void;
                    }

                    final class Hook {
                        public function fire(): void {}
                    }

                    final class Plugin implements Entry {
                        public function __invoke(): void {
                            (new Hook)->fire();
                        }
                    }

                    function load(Entry $entry): void {
                        $entry();
                    }

                    new Hook();',
                'error_message' => 'Cannot find any calls to method Hook::fire',
            ],
            'unusedMethodCalledOnlyFromUnusedClass' => [
                'code' => '<?php
                    final class A {
                        public function foo(): void {}
                    }

                    final class B {
                        public function __construct() {
                            (new A)->foo();
                        }
                    }

                    new A();',
                'error_message' => 'Cannot find any calls to method A::foo',
            ],
            'publicUnusedMethod' => [
                'code' => '<?php
                    final class A {
                        /** @return void */
                        public function foo() {}
                    }

                    new A();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'possiblyUnusedParam' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function foo(int $i) {}
                    }

                    (new A)->foo(4);',
                'error_message' => 'PossiblyUnusedParam - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:49 - Param #1 is never referenced in this method',
            ],
            'possiblyUnusedParamOfMethodInheritedByChildWithUnrelatedInterface' => [
                'code' => '<?php
                    interface Hook {
                        public function stop(): void;
                    }

                    class Base {
                        public function run(string $name): void {}
                    }

                    final class Child extends Base implements Hook {
                        public function stop(): void {}
                    }

                    function callStop(Hook $hook): void {
                        $hook->stop();
                    }

                    callStop(new Child());
                    (new Child())->run("a");',
                'error_message' => 'PossiblyUnusedParam - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:52 - Param #1 is never referenced in this method',
            ],
            'unusedParam' => [
                'code' => '<?php
                    function foo(int $i) {}

                    foo(4);',
                'error_message' => 'UnusedParam',
            ],
            'possiblyUnusedProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    $a = new A();',
                'error_message' => 'PossiblyUnusedProperty',
                'error_levels' => ['UnusedVariable'],
            ],
            'possiblyUnusedPropertyWrittenNeverRead' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    $a = new A();
                    $a->foo = "bar";',
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'possiblyUnusedPropertyWithArrayWrittenNeverRead' => [
                'code' => '<?php
                    final class A {
                        /** @var list<string> */
                        public array $foo = [];
                    }

                    $a = new A();
                    $a->foo[] = "bar";',
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'unusedProperty' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        private $foo = "hello";
                    }

                    $a = new A();',
                'error_message' => 'UnusedProperty',
                'error_levels' => ['UnusedVariable'],
            ],
            'privateUnusedMethod' => [
                'code' => '<?php
                    final class A {
                        /** @return void */
                        private function foo() {}
                    }

                    new A();',
                'error_message' => 'UnusedMethod',
            ],
            'unevaluatedCode' => [
                'code' => '<?php
                    function foo(): void {
                        return;
                        $a = "foo";
                    }',
                'error_message' => 'UnevaluatedCode',
            ],
            'traitMethodMadePrivate' => [
                'code' => '<?php
                    trait T {
                        public function shown(): void {}
                    }

                    /** @api */
                    final class A {
                        use T { shown as private; }
                    }',
                'error_message' => 'Cannot find any calls to private method A::shown',
            ],
            'privateTraitMethodWithAnotherPrivateName' => [
                'code' => '<?php
                    trait T {
                        private function hidden(): void {}
                    }

                    /** @api */
                    final class A {
                        use T { hidden as private other; }
                    }',
                'error_message' => 'Cannot find any calls to private method A::hidden',
            ],
            'privateStaticPropertyOfAClassWithGet' => [
                'code' => '<?php
                    /** @api */
                    final class A {
                        private static int $a = 1;

                        public function __get(string $name): string {
                            return $name;
                        }
                    }',
                'error_message' => 'UnusedProperty',
            ],
            'protectedStaticPropertyOfAClassWithGet' => [
                'code' => '<?php
                    final class A {
                        protected static int $a = 1;

                        public function __get(string $name): string {
                            return $name;
                        }
                    }
                    echo (new A)->foo;',
                'error_message' => 'PossiblyUnusedProperty',
                'error_levels' => ['UndefinedMagicPropertyFetch', 'MixedArgument'],
            ],
            'unusedTraitMethodInParent' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }
                    trait T {
                        public function foo() : void {}

                        public function bar() : void {}
                    }
                    final class B extends A {
                        use T;
                    }
                    function takesA(A $a) : void {
                        $a->foo();
                    }
                    takesA(new B);',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'resultOfARecursiveCallUsedOnlyForTheReturnValue' => [
                'code' => '<?php
                    final class Factorials {
                        public function run(): void {
                            $this->factorial(3);
                        }

                        private function factorial(int $id): int {
                            if ($id === 1) {
                                return 1;
                            }

                            return $id * $this->factorial($id - 1);
                        }
                    }

                    (new Factorials)->run();',
                'error_message' => 'UnusedReturnValue',
            ],
            'resultOfARecursiveCallPassedToACallInTheReturnValueIsUnused' => [
                'code' => '<?php
                    final class Factorials {
                        public function run(): void {
                            $this->factorial(3);
                        }

                        private function factorial(int $id): int {
                            if ($id === 1) {
                                return 1;
                            }

                            return max(1, $id * $this->factorial($id - 1));
                        }
                    }

                    (new Factorials)->run();',
                'error_message' => 'UnusedReturnValue',
            ],
            'resultOfARecursiveCallTestedInTheReturnValueIsUnused' => [
                'code' => '<?php
                    final class Counter {
                        public function run(): void {
                            $this->count(3);
                        }

                        private function count(int $id): int {
                            if ($id === 1) {
                                return 1;
                            }

                            return $this->count($id - 1) > 0 ? $id : 0;
                        }
                    }

                    (new Counter)->run();',
                'error_message' => 'UnusedReturnValue',
            ],
            'resultOfACallInAClosureIsUnused' => [
                'code' => '<?php
                    final class Counter {
                        public function run(): void {
                            $count = function (): void {
                                $this->next();
                            };
                            $count();
                        }

                        private function next(): int {
                            return 1;
                        }
                    }

                    (new Counter)->run();',
                'error_message' => 'UnusedReturnValue',
            ],
            'methodThatOnlyUsesItsOwnResultIsUnused' => [
                'code' => '<?php
                    final class Factorials {
                        public function run(): void {}

                        private function show(int $id): int {
                            if ($id > 1) {
                                echo $this->show($id - 1);
                            }

                            return $id;
                        }
                    }

                    (new Factorials)->run();',
                'error_message' => 'UnusedMethod',
            ],
            'unusedRecursivelyUsedMethodIndirect' => [
                'code' => '<?php
                    final class C {
                        public function foo(int $v) : void {
                            if ($v) {
                                $this->bar($v-1);
                            }
                        }
                        public function bar(int $v) : void {
                            $this->foo($v);
                        }

                        public function baz() : void {}
                    }

                    (new C)->baz();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'unusedRecursivelyUsedMethod' => [
                'code' => '<?php
                    final class C {
                        public function foo() : void {
                            if (rand(0, 1)) {
                                $this->foo();
                            }
                        }

                        public function bar() : void {}
                    }

                    (new C)->bar();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'unusedRecursivelyUsedStaticMethod' => [
                'code' => '<?php
                    final class C {
                        public static function foo() : void {
                            if (rand(0, 1)) {
                                self::foo();
                            }
                        }

                        public function bar() : void {}
                    }

                    (new C)->bar();',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'unusedFunctionCall' => [
                'code' => '<?php
                    strlen("goodbye");',
                'error_message' => 'UnusedFunctionCall',
            ],
            'unusedExpression' => [
                'code' => '<?php
                    function f(int $a, int $b): bool {
                        $a + $b;
                        return $a > $b;
                    }',
                'error_message' => 'UnusedExpression - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - The expression has no effect, its result is not used',
            ],
            'unusedFunctionCallWithAClosureCapturingByValue' => [
                'code' => '<?php
                    $min = rand(0, 5);
                    array_filter([1, 2], function (int $x) use ($min): bool {
                        return $x > $min;
                    });',
                'error_message' => 'UnusedFunctionCall',
            ],
            'unusedMethodCallSimple' => [
                'code' => '<?php
                    final class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        public function getFoo() : string {
                            return $this->foo;
                        }
                    }

                    $a = new A("hello");
                    $a->getFoo();',
                'error_message' => 'UnusedMethodCall',
            ],
            'propertyOverriddenDownstreamAndNotUsed' => [
                'code' => '<?php
                    class A {
                        /** @var string */
                        public $foo = "hello";
                    }

                    final class B extends A {
                        /** @var string */
                        public $foo = "goodbye";
                    }

                    new B();',
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'propertyUsedOnlyInConstructor' => [
                'code' => '<?php
                    final class A {
                        /** @var int */
                        private $used;

                        /** @var int */
                        private $unused;

                        /** @var int */
                        private static $staticUnused;

                        public function __construct() {
                            $this->used = 4;
                            $this->unused = 4;
                            self::$staticUnused = 4;
                        }

                        public function handle(): void
                        {
                            $this->used++;
                        }
                    }
                    (new A())->handle();',
                'error_message' => 'UnusedProperty',
            ],
            'unusedMethodCallForExternalMutationFreeClass' => [
                'code' => '<?php
                    /**
                     * @api
                     * @psalm-external-mutation-free
                     */
                    final class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        public function setFoo(string $foo) : void {
                            $this->foo = $foo;
                        }

                        public function getFoo() : string {
                            return $this->foo;
                        }
                    }

                    function foo() : void {
                        (new A("hello"))->getFoo();
                    }',
                'error_message' => 'UnusedMethodCall',
            ],
            'unusedMethodCallForGeneratingMethod' => [
                'code' => '<?php
                    /**
                     * @api
                     * @psalm-external-mutation-free
                     */
                    final class A {
                        private string $foo;

                        public function __construct(string $foo) {
                            $this->foo = $foo;
                        }

                        /** @psalm-mutation-free */
                        public function getFoo() : string {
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
                        makeA("hello")->getFoo();
                    }',
                'error_message' => 'UnusedMethodCall',
            ],
            'annotatedMutationFreeUnused' => [
                'code' => '<?php
                    final class A {
                        private string $s;

                        public function __construct(string $s) {
                            $this->s = $s;
                        }

                        /** @psalm-mutation-free */
                        public function getShort() : string {
                            return substr($this->s, 0, 5);
                        }
                    }

                    $a = new A("hello");
                    $a->getShort();',
                'error_message' => 'UnusedMethodCall',
            ],
            'dateTimeImmutable' => [
                'code' => '<?php
                    function foo(DateTimeImmutable $dt) : void {
                        $dt->modify("+1 day");
                    }',
                'error_message' => 'UnusedMethodCall',
            ],
            'unusedPureFunctionCallExplainsThatItHasNoEffect' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(string $s): void {
                        strlen($s);
                    }',
                'error_message' => 'UnusedFunctionCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:25 - The call to strlen seems to have no effect, its result is not used',
            ],
            'unusedMutationFreeMethodCallExplainsThatItHasNoEffect' => [
                'code' => '<?php
                    final class Reader {
                        /** @psalm-pure */
                        public function read(): string {
                            return "x";
                        }
                    }

                    /** @psalm-api */
                    function f(Reader $reader): void {
                        $reader->read();
                    }',
                'error_message' => 'UnusedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:34 - The call to Reader::read seems to have no effect, its result is not used',
            ],
            'unusedNewException' => [
                'code' => '<?php
                    /** @psalm-api */
                    function f(): void {
                        new Exception("not thrown");
                    }',
                'error_message' => 'UnusedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:25 - The Exception instance created here is never thrown or used',
            ],
            'unusedNewExceptionWithImpureConstructor' => [
                'code' => '<?php
                    final class LoggedException extends RuntimeException {
                        public function __construct(string $message) {
                            echo $message;
                            parent::__construct($message);
                        }
                    }

                    /** @psalm-api */
                    function f(): void {
                        new LoggedException("not thrown");
                    }',
                'error_message' => 'UnusedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:25 - The LoggedException instance created here is never thrown or used',
            ],
            'unusedClassReferencesItself' => [
                'code' => '<?php
                    class A {}

                    final class AChild extends A {
                        public function __construct() {
                            self::foo();
                        }
                        public static function foo() : void {}
                    }',
                'error_message' => 'UnusedClass',
            ],
            'returnInBothIfConditions' => [
                'code' => '<?php

                    function doAThing(): bool {
                        if (rand(0, 1)) {
                            return true;
                        } else {
                            return false;
                        }
                        return false;
                    }',
                'error_message' => 'UnevaluatedCode',
            ],
            'unevaluatedCodeAfterReturnInFinally' => [
                'code' => '<?php
                    function noOp(): void {
                        return;
                    }

                    function doAThing(): bool {
                        try {
                            noOp();
                        } finally {
                            return true;
                        }

                        return false;
                    }',
                'error_message' => 'UnevaluatedCode',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'UnusedFunctionCallWithOptionalByReferenceParameter' => [
                'code' => '<?php
                    /**
                     * @pure
                     */
                    function bar(string $c, string &$str = ""): string
                    {
                        $c .= $str;

                        return $c;
                    }

                    /**
                     * @pure
                     */
                    function baz(): string
                    {
                        $f = "foo";
                        bar($f);

                        return $f;
                    }',
                'error_message' => 'UnusedFunctionCall',
            ],
            'UnusedFunctionCallWithOptionalByReferenceParameterV2' => [
                'code' => '<?php
                    /**
                     * @pure
                     */
                    function bar(string $st, string &$str = ""): string
                    {
                        $st .= $str;

                        return $st;
                    }

                    /**
                     * @pure
                     */
                    function baz(): string
                    {
                        $f = "foo";
                        bar(st: $f);

                        return $f;
                    }',
                'error_message' => 'UnusedFunctionCall',
            ],
            'propertyWrittenButNotRead' => [
                'code' => '<?php
                    final class A {
                        public string $a = "hello";
                        public string $b = "world";

                        public function __construct() {
                            $this->a = "hello";
                            $this->b = "world";
                        }
                    }

                    $foo = new A();
                    echo $foo->a;',
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'delegatingMethodNotMarkedAsReturningThisIsReported' => [
                'code' => '<?php
                    final class Query {
                        public function where(string $column): static {
                            echo $column;
                            return $this;
                        }

                        /** @return static */
                        public function active() {
                            return $this->where("active");
                        }
                    }

                    $query = new Query();
                    $query->where("a");
                    $query->active();',
                'error_message' => 'PossiblyUnusedReturnValue',
            ],
            'returnValueDiscardedNextToAMethodNamedByACallableIsUnused' => [
                'code' => '<?php
                    final class A {
                        public function passed(): string { return "a"; }
                        public function discarded(): string { return "b"; }
                    }

                    /** @param mixed $action */
                    function route($action): void { echo gettype($action); }

                    route([new A, "passed"]);
                    (new A)->discarded();',
                'error_message' => 'PossiblyUnusedReturnValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:',
            ],
            'returnValueOfAPrivateMethodDiscardedNextToAMethodNamedByACallableIsUnused' => [
                'code' => '<?php
                    final class A {
                        public function register(): void {
                            route([$this, "passed"]);
                            $this->discarded();
                        }

                        private function passed(): string { return "a"; }
                        private function discarded(): string { return "b"; }
                    }

                    /** @param mixed $action */
                    function route($action): void { echo gettype($action); }

                    (new A)->register();',
                'error_message' => 'UnusedReturnValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:',
            ],
            'unusedInterfaceReturnValue' => [
                'code' => '<?php
                    interface I {
                        public function work(): bool;
                    }

                    function f(I $worker): void {
                        $worker->work();
                    }',
                'error_message' => 'PossiblyUnusedReturnValue',
            ],
            'unusedInterfaceReturnValueWithImplementingClass' => [
                'code' => '<?php
                    interface IWorker {
                        public function work(): bool;
                    }

                    final class Worker implements IWorker{
                        public function work(): bool {
                            return true;
                        }
                    }

                    function f(IWorker $worker): void {
                        $worker->work();
                    }

                    f(new Worker());',
                'error_message' => 'PossiblyUnusedReturnValue',
            ],
            'interfaceWithImplementingClassMethodUnused' => [
                'code' => '<?php
                    interface IWorker {
                        public function work(): void;
                    }

                    final class Worker implements IWorker {
                        public function work(): void {}
                    }

                    function f(IWorker $worker): void {
                        echo get_class($worker);
                    }

                    f(new Worker());',
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'UnusedFunctionInDoubleConditional' => [
                'code' => '<?php
                    $list = [];

                    if (rand(0,1) && rand(0,1)) {
                        array_merge($list, []);
                    };
                ',
                'error_message' => 'UnusedFunctionCall',
            ],
            'functionNeverUnevaluatedCode' => [
                'code' => '<?php
                    /** @return never */
                    function neverReturns() {
                        die();
                    }

                    function f(): void {
                        neverReturns();
                        echo "hello";
                    }
                ',
                'error_message' => 'UnevaluatedCode',
            ],
            'variableMethodIgnoredAroundAnotherIgnoredOne' => [
                'code' => '<?php
                    final class A {
                        private function foo(): void {}

                        public function f(string $m): void {
                            /** @psalm-ignore-variable-method */
                            if (rand(0, 1)) {
                                /** @psalm-ignore-variable-method */
                                $this->$m();
                                $this->$m();
                            }
                        }
                    }

                    (new A())->f("foo");',
                'error_message' => 'Cannot find any calls to private method A::foo',
                'error_levels' => ['MixedMethodCall'],
            ],
            'variablePropertyIgnoredAroundAnotherIgnoredOne' => [
                'code' => '<?php
                    final class A {
                        private int $foo = 1;

                        public function f(string $p): void {
                            /** @psalm-ignore-variable-property */
                            if (rand(0, 1)) {
                                /** @psalm-ignore-variable-property */
                                echo (string) $this->$p;
                                echo (string) $this->$p;
                            }
                        }
                    }

                    (new A())->f("foo");',
                'error_message' => 'Cannot find any references to private property A::$foo',
                'error_levels' => ['MixedPropertyFetch'],
            ],
            'methodNeverUnevaluatedCode' => [
                'code' => '<?php
                    final class A{
                        /** @return never */
                        function neverReturns() {
                            die();
                        }

                        function f(): void {
                            $this->neverReturns();
                            echo "hello";
                        }
                    }
                ',
                'error_message' => 'UnevaluatedCode',
            ],
            'exitNeverUnevaluatedCode' => [
                'code' => '<?php
                    function f(): void {
                        exit();
                        echo "hello";
                    }
                ',
                'error_message' => 'UnevaluatedCode',
            ],
            'exitInlineHtml' => [
                'code' => '<?php
                    exit(0);
                    ?' . '>foo
                ',
                'error_message' => 'UnevaluatedCode',
            ],
            'noCrashOnReadonlyStaticProp' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class C { public int $val = 2; }

                    final class A {
                        private static C $prop;
                        public static function f()
                        {
                            self::$prop->val = 1;
                        }
                    }
                ',
                'error_message' => 'InaccessibleProperty',
            ],
            'psalm-api with unused private property' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class A {
                        private int $b = 0;
                    }
                    PHP,
                'error_message' => 'UnusedProperty',
            ],
            'psalm-api with final class and unused protected property' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class A {
                        protected int $b = 0;
                    }
                    PHP,
                'error_message' => 'PossiblyUnusedProperty',
            ],
            'psalm-api with unused private method' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class A {
                        private function b(): void {}
                    }
                    PHP,
                'error_message' => 'UnusedMethod',
            ],
            'psalm-api with final class and unused protected method' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    final class A {
                        protected function b(): void {}
                    }
                    PHP,
                'error_message' => 'PossiblyUnusedMethod',
            ],
            'psalm-api with unused class and unused param' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-api */
                    class A {
                        public function b(int $c): void {}
                    }
                    PHP,
                'error_message' => 'PossiblyUnusedParam',
            ],
            'unused param' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-suppress UnusedClass */
                    class A {
                        public function b(int $c): void {}
                    }
                    PHP,
                'error_message' => 'PossiblyUnusedParam',
            ],
            'unused param tag' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param string $param
                     */
                    function f(): void {}
                    PHP,
                'error_message' => 'UnusedDocblockParam',
            ],
            'nonFinalClass' => [
                'code' => '<?php
                    class a {}
                    new a;',
                'error_message' => 'ClassMustBeFinal',
            ],
            'unusedClassWithDestructorDoesNotMakeItsReferencesUsed' => [
                'code' => '<?php
                    final class Helper {
                        public function run(): void {}
                    }

                    final class Dead {
                        public function __destruct() {
                            (new Helper())->run();
                        }
                    }',
                'error_message' => 'Class Helper is never used',
            ],
            'callStaticNotReachedByCallToVisibleMethodWithPseudoTag' => [
                'code' => '<?php
                    /**
                     * @method static string make(string $name)
                     */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }

                        public static function make(string $name): string {
                            return $name;
                        }
                    }

                    echo Factory::make("x");',
                'error_message' => 'Cannot find any calls to method Factory::__callStatic',
            ],
            'callStaticNotReachedByParentCallInInstanceMethodWithCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    abstract class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }
                    }

                    final class Child extends Base {
                        public function run(): void {
                            parent::make();
                        }
                    }

                    (new Child())->run();',
                'error_message' => 'Cannot find any calls to method Base::__callStatic',
            ],
            'callStaticNotReachedByParentFirstClassCallableInInstanceMethodWithCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    abstract class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }
                    }

                    final class Child extends Base {
                        public function run(): Closure {
                            return parent::make(...);
                        }
                    }

                    $make = (new Child())->run();
                    $make("x");',
                'error_message' => 'Cannot find any calls to method Base::__callStatic',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callStaticNotReachedByNarrowedThisInParentInstanceMethodWithCall' => [
                'code' => '<?php
                    class Base {
                        public function run(): void {
                            if ($this instanceof Child) {
                                Child::make();
                            }
                        }
                    }

                    /** @psalm-no-seal-methods */
                    final class Child extends Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }
                    }

                    (new Base())->run();
                    (new Child())->run();',
                'error_message' => 'Cannot find any calls to method Child::__callStatic',
            ],
            'callStaticNotReachedByClosureWithThisInInstanceMethodWithCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Factory {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }

                        /** @param list<mixed> $_arguments */
                        public function __call(string $name, array $_arguments): void {
                            echo $name, count($_arguments);
                        }

                        public function run(): void {
                            $create = function (): Closure {
                                return self::make(...);
                            };
                            $create()();
                        }
                    }

                    (new Factory())->run();',
                'error_message' => 'Cannot find any calls to method Factory::__callStatic',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'suppressOnTheConstructorDoesNotCoverADeclaredProperty' => [
                'code' => '<?php
                    final class Test
                    {
                        public bool $result = false;

                        /** @psalm-suppress PossiblyUnusedProperty */
                        public function __construct(bool $result)
                        {
                            echo $result;
                        }
                    }

                    new Test(true);',
                'error_message' => 'PossiblyUnusedProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:37',
                'php_version' => '8.0',
            ],
            'suppressOfAnotherIssueOnTheConstructorDoesNotCoverAPromotedProperty' => [
                'code' => '<?php
                    final class Test
                    {
                        /** @psalm-suppress PossiblyUnusedMethod */
                        public function __construct(public bool $result)
                        {
                        }
                    }

                    new Test(true);',
                'error_message' => 'PossiblyUnusedProperty',
                'php_version' => '8.0',
            ],
            'suppressOnAPromotedPropertyDoesNotCoverTheNextOne' => [
                'code' => '<?php
                    final class Test
                    {
                        public function __construct(
                            /** @psalm-suppress PossiblyUnusedProperty */
                            public bool $result,
                            public bool $other,
                        ) {
                        }
                    }

                    new Test(true, false);',
                'error_message' => 'PossiblyUnusedProperty',
                'php_version' => '8.0',
            ],
            'assignmentBeforeAnUncaughtThrowInATryFinallyIsNotSeenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new RuntimeException();
                            }
                        } finally {
                            echo "done";
                        }

                        return $test;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
            'assignmentBeforeAThrowThatTheMatchingCatchAlwaysLeavesIsNotSeenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $x = "initial";

                        try {
                            if ($b) {
                                $x = "unused";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            return "caught";
                        }

                        return $x;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
                'error_levels' => [],
            ],
            'assignmentBeforeAThrowThatTheMatchingCatchAlwaysThrowsIsNotSeenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $x = "initial";

                        try {
                            if ($b) {
                                $x = "unused";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                            throw new LogicException("caught");
                        }

                        return $x;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
                'error_levels' => [],
            ],
            'assignmentBeforeAThrowThatNoCatchTakesIsNotSeenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new RuntimeException();
                            }
                        } catch (LogicException $e) {
                        }

                        return $test;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
            'assignmentBeforeAThrowIsNotSeenInACatchThatCannotTakeIt' => [
                'code' => '<?php
                    function test(bool $b): void {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new RuntimeException();
                            }
                        } catch (RuntimeException $e) {
                        } catch (LogicException $e) {
                            echo $test;
                        }
                    }

                    test(true);',
                'error_message' => 'UnusedVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33',
                'error_levels' => [],
            ],
            'assignmentBeforeAThrowThatOnlyTheOuterTryCatchesIsNotSeenAfterTheInnerTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            try {
                                if ($b) {
                                    $test = "thrown";
                                    throw new RuntimeException();
                                }
                            } catch (LogicException $e) {
                            }

                            return $test;
                        } catch (RuntimeException $e) {
                            return "caught";
                        }
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
            'assignmentInABranchThatReturnsIsNotSeenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "returned";
                                return "early";
                            }
                        } catch (Exception $e) {
                        }

                        return $test;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
            'assignmentInABranchThatReturnsAndOneThatThrowsInTheSameTry' => [
                'code' => '<?php
                    function test(int $b): string {
                        $test = "test";

                        try {
                            if ($b === 1) {
                                $test = "returned";
                                return "early";
                            }

                            if ($b === 2) {
                                $test = "thrown";
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }

                        $test = "done";

                        return $test;
                    }

                    echo test(1);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
            'assignmentInABranchThatThrowsIsOverwrittenAfterTheTry' => [
                'code' => '<?php
                    function test(bool $b): string {
                        $test = "test";

                        try {
                            if ($b) {
                                $test = "thrown";
                                throw new Exception();
                            }
                        } catch (Exception $e) {
                        }

                        $test = "done";

                        return $test;
                    }

                    echo test(true);',
                'error_message' => 'UnusedVariable',
                'error_levels' => [],
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Config\Plugin\EventHandler\RemoveTaints;

use LogicException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Perf\Collector;
use Psalm\Internal\Provider\AddRemoveTaints\HtmlFunctionTainter;
use Psalm\Internal\Provider\AddRemoveTaints\JsonFunctionTainter;
use Psalm\Internal\Provider\Providers;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveTaintsInterface;
use Psalm\Report\ReportOptions;
use Psalm\Tests\Config\InitializesFilePluginsTrait;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function array_column;
use function define;
use function defined;
use function dirname;
use function getcwd;
use function sort;

use const DIRECTORY_SEPARATOR;

final class RemoveTaintsInterfaceTest extends DeferredAnalyzerTestCase
{
    use InitializesFilePluginsTrait;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        new TestConfig();

        if (!defined('PSALM_VERSION')) {
            define('PSALM_VERSION', '4.0.0');
        }

        if (!defined('PHP_PARSER_VERSION')) {
            define('PHP_PARSER_VERSION', '4.0.0');
        }

        parent::setUpBeforeClass();
    }

    private function getProjectAnalyzerWithConfig(Config $config): ProjectAnalyzer
    {
        $config->setIncludeCollector(new IncludeCollector());
        $p = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
            new ReportOptions(),
        );
        $p->initExtraFiles();
        $p->initProjectFiles();
        return $p;
    }


    public function testRemoveAllTaints(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 5) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="tests/Config/Plugin/EventHandler/RemoveTaints/RemoveAllTaintsPlugin.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            /**
             * @psalm-mutation-free
             * @psalm-taint-sink html $string
             */
            function output($string) {}

            echo $_POST["username"];',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());
    }

    public function testRemoveTaintsSafeArrayKeyChecker(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 5) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="examples/plugins/SafeArrayKeyChecker.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            /**
             * @psalm-mutation-free
             * 
             * @psalm-taint-sink html $build
             */
            function output(array $build) {}

            $build = [
                "nested" => [
                    "safe_key" => $_GET["input"],
                ],
            ];
            output($build);',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());

        $this->addFile(
            $file_path,
            '<?php // --taint-analysis

            /**
             * @psalm-mutation-free
             * @psalm-taint-sink html $build
             */
            function output(array $build) {}

            $build = [
                "nested" => [
                    "safe_key" => $_GET["input"],
                    "a" => $_GET["input"],
                ],
            ];
            output($build);',
        );

        $this->project_analyzer->trackTaintedInputs();

        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeFile($file_path, new Context());
    }

    public function testHandlersAreNotCalledWithoutTaintAnalysis(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 5) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="8"
                    runTaintAnalysis="false"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->reportUnusedVariables();
        $codebase->config->eventDispatcher->registerClass((new class implements RemoveTaintsInterface {
            #[Override]
            public static function removeTaints(AddRemoveTaintsEvent $event): int
            {
                throw new LogicException('Called for ' . $event->getExpr()->getType());
            }
        })::class);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
            final class A {
                public string $name = "";
                public static string $last = "";

                public function get(string $s): string {
                    return $s;
                }

                public static function make(string $s): string {
                    return $s;
                }
            }

            /** @psalm-taint-specialize */
            final class B {
                public string $name;

                public function __construct(string $name) {
                    $this->name = $name;
                }
            }

            /** @param array<int, string> $pair */
            function show(A $a, B $b, array $pair, string $s): string {
                [$first, $second] = $pair;
                $a->name = $s;
                A::$last = $s;
                $concat = $first . $second;

                return "$concat " . strtolower($a->get($s)) . A::make($pair[0]) . $b->name;
            }',
        );

        $this->analyzeFile($file_path, new Context());
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string, list<class-string>}>
     * @psalm-pure
     */
    public static function providerCallsAndTheHandlersOfPsalmAskedAboutThem(): iterable
    {
        yield 'another function' => ['echo strlen((string) $_GET["x"]);', []];
        yield 'a function given by a variable' => ['$f = "strlen"; echo $f((string) $_GET["x"]);', []];
        yield 'htmlspecialchars()' => [
            'echo htmlspecialchars((string) $_GET["x"], ENT_QUOTES);',
            [HtmlFunctionTainter::class, JsonFunctionTainter::class],
        ];
        yield 'an import of htmlentities()' => [
            'use function htmlentities as e; echo e((string) $_GET["x"], ENT_QUOTES);',
            [HtmlFunctionTainter::class, JsonFunctionTainter::class],
        ];
        yield 'json_encode()' => [
            'echo json_encode((string) $_GET["x"], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_APOS);',
            [HtmlFunctionTainter::class, JsonFunctionTainter::class],
        ];
    }

    /**
     * @param list<class-string> $expected_handlers
     */
    #[DataProvider('providerCallsAndTheHandlersOfPsalmAskedAboutThem')]
    public function testHandlersOfPsalmAreOnlyAskedAboutTheFunctionsTheyKnow(
        string $code,
        array $expected_handlers,
    ): void {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 5) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="8"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                </psalm>',
            ),
        );

        // without the plugins installed, whose handlers may take any expression
        $config = $this->project_analyzer->getCodebase()->config;
        $config->eventDispatcher->registerClass(HtmlFunctionTainter::class);
        $config->eventDispatcher->registerClass(JsonFunctionTainter::class);
        $config->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, '<?php ' . $code);
        $this->project_analyzer->trackTaintedInputs();

        Collector::start(null, []);

        try {
            $this->analyzeFile($file_path, new Context(), false);
            $result = Collector::finish(0, 0);
        } finally {
            Collector::reset();
        }

        $this->assertNotNull($result);
        $handlers = array_column($result['hooks'], 'handler');
        sort($handlers);
        $this->assertSame($expected_handlers, $handlers);
    }

    private function analyzeWithSafeVariablePlugin(string $code): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 5) . DIRECTORY_SEPARATOR,
                '<?xml version="1.0"?>
                <psalm
                    errorLevel="6"
                    runTaintAnalysis="true"
                >
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    <plugins>
                        <plugin filename="tests/Config/Plugin/EventHandler/RemoveTaints/RemoveTaintsOfSafeVariablePlugin.php" />
                    </plugins>
                </psalm>',
            ),
        );

        self::initializeFilePlugins($this->project_analyzer);

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->project_analyzer->trackTaintedInputs();

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * What a plugin removes from the result of a call of an inherited method isn't removed from those of the
     * other calls, which share the path from the body of the method.
     */
    public function testRemoveTaintsOfOneCallOfInheritedMethod(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedHtml/');

        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                public function get(): string {
                    return (string) $_GET["x"];
                }
            }
            class B extends A {}

            $tainted = new B();
            $safe = new B();
            echo $tainted->get();
            echo $safe->get();',
        );
    }

    public function testRemoveTaintsOfCallOfDeclaredMethod(): void
    {
        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                public function get(): string {
                    return (string) $_GET["x"];
                }
            }

            $safe = new A();
            echo $safe->get();',
        );
    }

    public function testRemoveTaintsOfCallOfInheritedMethod(): void
    {
        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                public function get(): string {
                    return (string) $_GET["x"];
                }
            }
            class B extends A {}

            $safe = new B();
            echo $safe->get();',
        );
    }

    public function testRemoveTaintsOfSpecializedCallOfDeclaredMethod(): void
    {
        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                /** @psalm-taint-specialize */
                public function get(): string {
                    return (string) $_GET["x"];
                }
            }

            $safe = new A();
            echo $safe->get();',
        );
    }

    /**
     * What a plugin removes from the result of a call is removed from what the overrides the call may run return
     */
    public function testRemoveTaintsOfWhatOverridesReturn(): void
    {
        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                public function get(): string {
                    return (string) $_GET["x"];
                }
            }
            class C extends A {
                public function get(): string {
                    return (string) $_GET["y"];
                }
            }

            function show(A $safe): void {
                echo $safe->get();
            }',
        );
    }

    /**
     * What a plugin removes from the result of a conditionally escaped call isn't removed from those of the other
     * calls, which share the return node of the function
     */
    public function testRemoveTaintsOfOneConditionallyEscapedFunctionCall(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedShell/');

        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            /**
             * @psalm-impure
             * @psalm-taint-escape ($escape is true ? "html" : null)
             */
            function escape(string $s, bool $escape): string {
                return $s;
            }

            $tainted = (string) $_GET["x"];
            $safe = (string) $_GET["y"];
            $result = escape($tainted, true);
            escape($safe, true);
            shell_exec($result);',
        );
    }

    public function testRemoveTaintsOfOneConditionallyEscapedStaticCall(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessageMatches('/TaintedShell/');

        $this->analyzeWithSafeVariablePlugin(
            '<?php // --taint-analysis
            class A {
                public static int $calls = 0;

                /** @psalm-taint-escape ($escape is true ? "html" : null) */
                public static function escape(string $s, bool $escape): string {
                    self::$calls++;
                    return $s;
                }
            }

            $tainted = (string) $_GET["x"];
            $safe = (string) $_GET["y"];
            $result = A::escape($tainted, true);
            A::escape($safe, true);
            shell_exec($result);',
        );
    }
}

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
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function dirname;
use function getcwd;
use function implode;

final class ForbiddenCodeTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'varDump' => [
                'code' => '<?php
                    var_dump("hello");',
                'error_message' => 'ForbiddenCode',
            ],
            'varDumpCased' => [
                'code' => '<?php
                    vAr_dUMp("hello");',
                'error_message' => 'ForbiddenCode',
                'error_levels' => ['WrongCaseFunction'],
            ],
            'execTicks' => [
                'code' => '<?php
                    `rm -rf`;',
                'error_message' => 'ForbiddenCode',
                'error_levels' => ['DeprecatedSyntax'],
            ],
            'exec' => [
                'code' => '<?php
                    shell_exec("rm -rf");',
                'error_message' => 'ForbiddenCode',
            ],
            'execCased' => [
                'code' => '<?php
                    sHeLl_EXeC("rm -rf");',
                'error_message' => 'ForbiddenCode',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'execWithSuppression' => [
                'code' => '<?php
                    @exec("pwd 2>&1", $output, $returnValue);
                    if ($returnValue === 0) {
                        echo "success";
                    }',
            ],
            'execWithoutSuppression' => [
                'code' => '<?php
                    exec("pwd 2>&1", $output, $returnValue);
                    if ($returnValue === 0) {
                        echo "success";
                    }',
            ],
        ];
    }

    public function testAllowedEchoFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm></psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo "hello";',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenCodeFunctionViaFunctions(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="echo" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                echo "hello";',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenCodeFunctionGetDefinedVars(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="get_defined_vars" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(): array { return get_defined_vars(); }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenCodeFunctionFuncGetArgs(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="func_get_args" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(): array { return func_get_args(); }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenFunctionsWithAMeaningOfTheirOwn(): void
    {
        $this->assertSame(
            [
                'You have forbidden the use of extract',
                'You have forbidden the use of compact',
                'You have forbidden the use of get_class',
                'You have forbidden the use of gettype',
                'You have forbidden the use of method_exists',
                'You have forbidden the use of class_exists',
                'You have forbidden the use of function_exists',
                'You have forbidden the use of file_exists',
                'You have forbidden the use of extension_loaded',
                'You have forbidden the use of defined',
                'You have forbidden the use of is_callable',
                'You have forbidden the use of strrev',
                'Unsafe var_dump',
            ],
            $this->getIssueMessages(
                [
                    'extract', 'compact', 'get_class', 'gettype', 'method_exists', 'class_exists', 'function_exists',
                    'file_exists', 'extension_loaded', 'defined', 'is_callable', 'strrev',
                ],
                '<?php
                    extract(["a" => 1]);
                    echo count(compact("a"));
                    echo get_class(new stdClass());
                    echo gettype(1);
                    echo (int) method_exists(new stdClass(), "f");
                    echo (int) class_exists("stdClass");
                    echo (int) function_exists("strlen");
                    echo (int) file_exists("a.php");
                    echo (int) extension_loaded("json");
                    echo (int) defined("PHP_VERSION");
                    echo (int) is_callable("strlen");
                    $reverse = strrev(...);
                    echo $reverse("a");
                    $dump = var_dump(...);
                    $dump("a");',
            ),
        );
    }

    public function testForbiddenDefineStillDefinesTheConstant(): void
    {
        $this->assertSame(
            ['You have forbidden the use of define'],
            $this->getIssueMessages(['define'], '<?php define("LIMIT", 5); echo LIMIT;'),
        );
    }

    /**
     * @param list<string> $forbidden_functions
     * @return list<string>
     */
    private function getIssueMessages(array $forbidden_functions, string $code): array
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="' . implode('" /><function name="', $forbidden_functions) . '" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );
        Config::getInstance()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        return array_map(
            static fn(IssueData $issue): string => $issue->message,
            IssueBuffer::getIssuesDataForFile($file_path),
        );
    }

    public function testForbiddenCodeConstantViaConstant(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenConstants>
                        <constant name="FILTER_VALIDATE_URL" />
                    </forbiddenConstants>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                filter_var("http://example.com/image.jpg", FILTER_VALIDATE_URL);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenConstantReadInADifferentlyCasedNamespace(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenConstants>
                        <constant name="App\LEGACY" />
                    </forbiddenConstants>
                </psalm>',
            ),
        );
        Config::getInstance()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                namespace App { const LEGACY = 1; }

                namespace Other {
                    echo \App\LEGACY;
                    echo \APP\LEGACY;
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [[5, 'ForbiddenCode'], [6, 'ForbiddenCode']],
            array_map(
                static fn(IssueData $issue): array => [$issue->line_from, $issue->type],
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testForbiddenConstantIsTheOneRead(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenConstants>
                        <constant name="E_ALL" />
                        <constant name="STDIN" />
                        <constant name="App\LEGACY" />
                        <constant name="CURRENT" />
                    </forbiddenConstants>
                </psalm>',
            ),
        );
        Config::getInstance()->throw_exception = false;

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                namespace App;

                use const E_ALL as EVERYTHING;

                const LEGACY = 1;
                const CURRENT = 2;

                /** @psalm-check-type-exact $legacy = 1 */
                $legacy = LEGACY;
                echo CURRENT;
                echo EVERYTHING;
                echo fgets(STDIN);',
        );
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            [
                'You have forbidden the use of App\LEGACY',
                'You have forbidden the use of E_ALL',
                'You have forbidden the use of STDIN',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAllowedPrintFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm></psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                print "hello";',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenPrintFunction(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="print" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                print "hello";',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testAllowedVarExportFunction(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm></psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = [1, 2, 3];
                var_export($a);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenVarExportFunction(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="var_export" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                $a = [1, 2, 3];
                var_export($a);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testSwitchCasesDoNotCallTheFunctionsTheirComparisonsAreAnalysedWith(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="in_array" />
                        <function name="rand" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function f(string $s): void {
                    switch ($s) {
                        case "a":
                        case "b":
                        case "c":
                            echo 1;
                            break;
                        case "d":
                        default:
                        case "e":
                            echo 2;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testNoExceptionWithMatchingNameButDifferentNamespace(): void
    {
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                <<<'XML'
                    <?xml version="1.0"?>
                    <psalm>
                        <forbiddenFunctions>
                            <function name="strlen"/>
                        </forbiddenFunctions>
                    </psalm>
                    XML,
            ),
        );
        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                namespace Foo {
                    /** @psalm-mutation-free */
                    function strlen(): int {
                        return 0;
                    }
                }
                namespace {
                    use function Foo\strlen;
                    strlen();
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenEmptyFunction(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="empty" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                empty(false);',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenExitFunction(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="exit" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                exit(2);
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenDieFunction(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="die" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                die(2);
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    public function testForbiddenEvalExpression(): void
    {
        $this->expectExceptionMessage('ForbiddenCode');
        $this->expectException(CodeException::class);
        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>
                        <function name="eval" />
                    </forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                eval("foo bar");
            ',
        );

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function providerForbiddenMethods(): iterable
    {
        $class = '<?php
            namespace Lib;
            class Base {
                public function evil(): void {}
                public function good(): void {}
                public static function staticEvil(): void {}
            }
            class Child extends Base {}
            class GrandChild extends Child {}
            trait T { public function traitEvil(): void {} }
            class UsesT { use T; }
            class UsesT2 extends UsesT {}
            class Ctor { public function __construct() {} }
        ';

        return [
            'instanceCallWithMessage' => [
                '<function name="Lib\Base::evil" message="Use good() instead." />',
                $class . '(new Base)->evil();',
                'Use good() instead.',
            ],
            'instanceCallDefaultMessage' => [
                '<function name="Lib\Base::evil" />',
                $class . '(new Base)->evil();',
                'You have forbidden the use of lib\base::evil',
            ],
            'staticCall' => [
                '<function name="Lib\Base::staticEvil" message="No static." />',
                $class . 'Base::staticEvil();',
                'No static.',
            ],
            'leadingBackslashAndCase' => [
                '<function name="\Lib\BASE::Evil" message="Banned." />',
                $class . '(new Base)->evil();',
                'Banned.',
            ],
            'inheritedMethodCalledOnSubclass' => [
                '<function name="Lib\Base::evil" message="Banned." />',
                $class . '(new Child)->evil();',
                'Banned.',
            ],
            'staticCallOnSubclass' => [
                '<function name="Lib\Base::staticEvil" message="Banned." />',
                $class . 'Child::staticEvil();',
                'Banned.',
            ],
            'constructor' => [
                '<function name="Lib\Ctor::__construct" message="No new." />',
                $class . 'new Ctor();',
                'No new.',
            ],
            'builtinConstructor' => [
                '<function name="DateTimeImmutable::__construct" message="No new." />',
                '<?php new DateTimeImmutable();',
                'No new.',
            ],
            'constructorOfClassWithoutOne' => [
                '<function name="Lib\Base::__construct" />',
                $class . 'new Base();',
                null,
            ],
            'firstClassCallable' => [
                '<function name="Lib\Base::evil" message="Banned." />',
                $class . '(new Base)->evil(...);',
                'Banned.',
            ],
            'builtinMethod' => [
                '<function name="DateTimeImmutable::format" message="No format." />',
                '<?php (new DateTimeImmutable())->format("Y");',
                'No format.',
            ],
            'functionMessage' => [
                '<function name="strrev" message="Use the logger." />',
                '<?php strrev("a");',
                'Use the logger.',
            ],
            'functionWithLeadingBackslash' => [
                '<function name="\strrev" />',
                '<?php strrev("a");',
                'You have forbidden the use of strrev',
            ],
            'inheritedMethodForbiddenOnSubclass' => [
                '<function name="Lib\Child::evil" message="Banned." />',
                $class . '(new Child)->evil();',
                'Banned.',
            ],
            'grandChildOfForbiddenIntermediateClass' => [
                '<function name="Lib\Child::evil" message="Banned." />',
                $class . '(new GrandChild)->evil();',
                'Banned.',
            ],
            'traitMethodOnUsingClass' => [
                '<function name="Lib\UsesT::traitEvil" message="Banned." />',
                $class . '(new UsesT)->traitEvil();',
                'Banned.',
            ],
            'traitMethodOnSubclassOfUsingClass' => [
                '<function name="Lib\UsesT::traitEvil" message="Banned." />',
                $class . '(new UsesT2)->traitEvil();',
                'Banned.',
            ],
            'closureCall' => [
                '<function name="Closure::call" message="Banned." />',
                '<?php $f = function (): int { return 1; }; $f->call(new stdClass);',
                'Banned.',
            ],
            'closureInvoke' => [
                '<function name="Closure::__invoke" message="Banned." />',
                '<?php $f = function (): int { return 1; }; $f->__invoke();',
                'Banned.',
            ],
            'baseCallAllowedWhenSubclassForbidden' => [
                '<function name="Lib\Child::evil" />',
                $class . '(new Base)->evil();',
                null,
            ],
            'echo' => [
                '<function name="echo" message="No echo." />',
                '<?php echo "a";',
                'No echo.',
            ],
            'print' => [
                '<function name="print" message="No print." />',
                '<?php print "a";',
                'No print.',
            ],
            'eval' => [
                '<function name="eval" message="No eval." />',
                '<?php eval("1;");',
                'No eval.',
            ],
            'empty' => [
                '<function name="empty" message="No empty." />',
                '<?php $a = []; if (empty($a)) {}',
                'No empty.',
            ],
            'exit' => [
                '<function name="exit" message="No exit." />',
                '<?php exit(1);',
                'No exit.',
            ],
            'die' => [
                '<function name="die" message="No die." />',
                '<?php die(1);',
                'No die.',
            ],
            'otherMethodOfSameClassAllowed' => [
                '<function name="Lib\Base::evil" />',
                $class . '(new Base)->good();',
                null,
            ],
            'overridingMethodAllowed' => [
                '<function name="Lib\Base::evil" />',
                $class . 'class Other extends Base { public function evil(): void {} }
                    (new Other)->evil();',
                null,
            ],
        ];
    }

    #[DataProvider('providerForbiddenMethods')]
    public function testForbiddenMethod(string $forbidden, string $code, ?string $expected_message): void
    {
        if ($expected_message !== null) {
            $this->expectException(CodeException::class);
            $this->expectExceptionMessage($expected_message);
        }

        $this->project_analyzer = $this->getProjectAnalyzerWithConfig(
            TestConfig::loadFromXML(
                dirname(__DIR__, 2),
                '<?xml version="1.0"?>
                <psalm>
                    <forbiddenFunctions>' . $forbidden . '</forbiddenFunctions>
                </psalm>',
            ),
        );

        $file_path = (string) getcwd() . '/src/somefile.php';

        $this->addFile($file_path, $code);

        $this->analyzeFile($file_path, new Context());

        if ($expected_message === null) {
            $this->addToAssertionCount(1);
        }
    }

    private function getProjectAnalyzerWithConfig(Config $config): ProjectAnalyzer
    {
        $p = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );
        $p->initExtraFiles();
        $p->initProjectFiles();

        $p->setPhpVersion('8.1', 'tests');

        return $p;
    }
}

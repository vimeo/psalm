<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Init;

use Closure;
use Composer\Autoload\ClassLoader;
use DOMDocument;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Config\Creator;
use Psalm\Config\IssueHandler;
use Psalm\Internal\Init\ConfigGuard;
use Psalm\Internal\Init\NewConfig;
use Psalm\Internal\Init\PluginAnswer;
use Psalm\Issue\SecurityIssue;
use Psalm\Plugin\ConfigElement;
use Psalm\Plugin\InitConfig;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;

use function array_keys;
use function array_values;
use function basename;
use function dirname;
use function file_put_contents;
use function is_a;
use function mkdir;
use function preg_quote;
use function sort;
use function str_contains;
use function str_replace;
use function symlink;

use const PHP_EOL;

/**
 * How the changes of the plugins are put together, and which ones are refused. The plugins that answer from another
 * process are in PsalmInitPluginsEndToEndTest.
 */
final class NewConfigTest extends TestCase
{
    /**
     * The attributes of `<psalm>` in config.xsd: a value that a plugin can't set, or null if it can set any, as none
     * hides or loses security issues or parts of the source. Add a rule to ConfigGuard for a new one that does.
     */
    private const ATTRIBUTES = [
        'addParamDefaultToDocblockType' => null,
        'allConstantsGlobal' => null,
        'allFunctionsGlobal' => null,
        'allowAddBaselineEntries' => null,
        'allowBoolToLiteralBoolComparison' => null,
        'allowFileIncludes' => 'false',
        'allowInternalNamedArgumentCalls' => null,
        'allowNamedArgumentCalls' => null,
        'allowStringToStandInForClass' => null,
        'arrayCache' => null,
        'assumeGettersMutationFree' => null,
        'autoloader' => 'src',
        'cacheDirectory' => 'src/Billing',
        'checkForThrowsDocblock' => null,
        'checkForThrowsInGlobalScope' => null,
        'compressor' => null,
        'disableSuppressAll' => 'false',
        'disableVarParsing' => null,
        'disallowLiteralKeysOnUnshapedArrays' => null,
        'docblockPropertyTypesSealProperties' => null,
        'ensureArrayIntOffsetsExist' => null,
        'ensureArrayStringOffsetsExist' => null,
        'ensureOverrideAttribute' => null,
        'ensureStringOffsetsExist' => null,
        'errorBaseline' => 'psalm-baseline.xml',
        'errorLevel' => '2',
        'findUnusedBaselineEntry' => null,
        'findUnusedCode' => null,
        'findUnusedIssueHandlerSuppression' => null,
        'findUnusedPsalmSuppress' => null,
        'findUnusedVariablesAndParams' => null,
        'forceJit' => null,
        'hideAllErrorsExceptPassedFiles' => 'true',
        'hideExternalErrors' => 'true',
        'hoistConstants' => null,
        'ignoreIncludeSideEffects' => 'true',
        'ignoreInternalFunctionFalseReturn' => null,
        'ignoreInternalFunctionNullReturn' => null,
        'includePhpVersionsInErrorBaseline' => null,
        'inferPropertyTypesFromConstructor' => null,
        'limitMethodComplexity' => null,
        'loadLibraryPlugins' => 'false',
        'loadLibraryStubs' => 'false',
        'longScanWarning' => null,
        'markAllNonInternalCodeAsApi' => null,
        'maxDisjointShapes' => null,
        'maxShapedArraySize' => null,
        'maxStringLength' => null,
        'memoizeMethodCallResults' => null,
        'minTypeCoverage' => null,
        'name' => null,
        'noCache' => null,
        'phpVersion' => 'latest',
        'rememberPropertyAssignmentsAfterCall' => null,
        'reportInfo' => 'false',
        'reportMissingIterableValueType' => null,
        'reportMixedIssues' => null,
        'resolveFromConfigFile' => 'false',
        'respectIncludeOnce' => null,
        'restrictReturnTypes' => null,
        'runTaintAnalysis' => 'false',
        'scanThreads' => null,
        'sealAllMethods' => null,
        'sealAllProperties' => null,
        'serializer' => null,
        'skipChecksOnUnresolvableIncludes' => null,
        'strictBinaryOperands' => null,
        'strictNullableComparison' => null,
        'strictOptionalCallableParams' => null,
        'suggestPurityAnnotations' => null,
        'threads' => null,
        'throwExceptionOnError' => 'true',
        'triggerErrorExits' => 'always',
        'useDocblockPropertyTypes' => null,
        'useDocblockTypes' => 'false',
        'usePhpDocMethodsWithoutMagicCall' => null,
        'usePhpDocPropertiesWithoutMagicCall' => null,
        'usePhpStormMetaPath' => null,
    ];

    /**
     * The elements of `<psalm>` in config.xsd, and whether ConfigGuard limits what a plugin can write in them (see
     * provideRefusedChanges()). PsalmInitPluginsEndToEndTest measures that the others lose no security issue. Only a
     * stub can, by leaving out what an annotation says, as the code of a plugin can too.
     */
    public const ELEMENTS = [
        'classesComparedByValue' => false,
        'disableExtensions' => false,
        'enableExtensions' => false,
        'extraFiles' => false,
        'fileExtensions' => true,
        'forbiddenConstants' => false,
        'forbiddenFunctions' => false,
        'globals' => true,
        'ignoreExceptions' => false,
        'issueHandlers' => true,
        'mockClasses' => true,
        'plugins' => true,
        'projectFiles' => true,
        'stubs' => false,
        'taintAnalysis' => true,
        'universalObjectCrates' => true,
        'unsuppressibleIssues' => false,
    ];

    private string $dir = '';

    #[Override]
    protected function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('psalm_new_config_');
        foreach (['src/Billing', 'src/Empty', 'lib', 'tests', 'var'] as $directory) {
            mkdir($this->dir . '/' . $directory, 0777, true);
        }
        foreach (['src/A.php', 'src/Billing/B.php', 'lib/L.php', 'tests/T.php'] as $file) {
            file_put_contents($this->dir . '/' . $file, "<?php\n");
        }
        file_put_contents($this->dir . '/stub.phpstub', "<?php\n");
        // each test loads a class of its own
        file_put_contents(
            $this->dir . '/var/Checker.php',
            '<?php class ' . basename($this->dir) . ' extends \Psalm\Internal\Analyzer\FileAnalyzer {}',
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @param array<string, Closure(ConfigElement, InitConfig): mixed> $plugins what each does, by package
     */
    private function compose(array $plugins, ?string $source_dir = null): NewConfig
    {
        $found = [];
        $answers = [];
        foreach ($plugins as $package => $configure) {
            $init = new InitConfig($this->dir, ['src']);
            $configure($init->psalm, $init);
            $found[$package] = ['class' => $package, 'is_enabled' => true, 'is_required' => true];
            $answers[$package] = new PluginAnswer($init->psalm->getChanges(), $init->getNotes());
        }

        return $this->composeAnswers($found, $answers, $source_dir);
    }

    /**
     * @param array<string, array{class: string, is_enabled: bool, is_required: bool}> $plugins
     * @param array<string, PluginAnswer> $answers
     */
    private function composeAnswers(array $plugins, array $answers, ?string $source_dir = null): NewConfig
    {
        $guard = null;

        return NewConfig::compose(
            $this->getDefault($source_dir),
            $plugins,
            $answers,
            function (string $original, string $contents) use ($source_dir, &$guard): ?string {
                $guard ??= new ConfigGuard(
                    $this->dir,
                    $source_dir,
                    $original,
                    array_values(ClassLoader::getRegisteredLoaders()),
                );

                return $guard->findProblem($contents);
            },
        );
    }

    /**
     * @return non-empty-string
     */
    private function getDefault(?string $source_dir = null): string
    {
        return Creator::getContents($this->dir, $source_dir, 1, 'vendor');
    }

    /**
     * @return iterable<string, array{0: Closure(ConfigElement): mixed, 1: string, 2?: ?string}>
     */
    public static function provideRefusedChanges(): iterable
    {
        $source = 'a plugin cannot ignore ';
        $ignore = self::ignore(...);
        yield 'the source is ignored' => [$ignore('./src/'), $source . 'src, as src has to be analysed'];
        yield 'a parent of the source is ignored' => [$ignore('.'), $source . '., as the project'];
        yield 'the source is ignored by a wildcard' => [$ignore('s*'), $source . 's*, as src'];
        yield 'a directory in the source is ignored' => [$ignore('src/Billing'), $source . 'src/Billing, as src'];
        yield 'a directory in the source is ignored at any depth' => [$ignore('**/Billing'), $source . '**/Billing'];
        yield 'the directory given to --init is ignored' => [$ignore('lib'), $source . 'lib, as lib', 'lib'];
        yield 'all of the project is ignored' => [
            $ignore('*'),
            $source . '*, as the project',
            '.',
        ];
        yield 'the source is removed' => [
            static fn(ConfigElement $psalm) => $psalm->child('projectFiles')
                ->child('directory', ['name' => 'src'])->remove(),
            'src has to be analysed',
        ];
        yield 'another directory than the one given to --init' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('projectFiles')->child('directory', ['name' => 'tests']),
            'psalm --init src analyses only that directory',
            'src',
        ];
        yield 'taints of the source are ignored' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('taintAnalysis')->child('ignoreFiles')
                ->child('directory', ['name' => 'src/Billing']),
            $source . 'src/Billing, as src',
        ];
        yield 'the cache is above the source' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('cacheDirectory', '.'),
            $source . '., as the project',
        ];
        yield '.php files are not analysed' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('fileExtensions')->child('extension', ['name' => '.twig']),
            'Psalm would not analyse .php files',
        ];
        yield '.php files have a checker' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('fileExtensions')->child('extension', ['name' => '.php', 'checker' => 'var/Checker.php']),
            'the scanner or the checker would replace the analysis',
        ];
        $global = static fn(string $name): Closure => static fn(ConfigElement $psalm): ConfigElement
            => $psalm->child('globals')->child('var', ['name' => $name, 'type' => 'array<string, int>']);
        yield 'a type of $_GET' => [$global('_GET'), 'Psalm would take what the user sends for safe'];
        yield 'a type of $argv' => [$global('argv'), 'Psalm would take what the user sends for safe'];
        yield 'universal object crates' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('universalObjectCrates')->child('class', ['name' => 'ArrayObject']),
            'Psalm would not follow tainted input through these classes',
        ];
        yield 'mock classes' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('mockClasses')->child('class', ['name' => 'App\Repository']),
            'Psalm would not follow tainted input through these classes',
        ];

        $handle =
            /** @param array<string, string> $attributes */
            static fn(string $issue, array $attributes): Closure => static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child($issue, $attributes);
        $scope = static fn(string $issue, string $level): Closure
            => static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child($issue)->child('errorLevel', ['type' => $level])
                    ->child('directory', ['name' => 'tests']);
        $security = ' is a security issue, or not an issue of Psalm: a plugin cannot lower its level';
        yield 'a security issue is suppressed' => [
            $handle('TaintedHtml', ['errorLevel' => 'suppress']),
            'TaintedHtml' . $security,
        ];
        yield 'a security issue is suppressed somewhere' => [
            $scope('TaintedHtml', 'suppress'),
            'TaintedHtml' . $security,
        ];
        yield 'an issue that is not of Psalm' => [
            $handle('PluginIssue', ['name' => 'UglyTemplat', 'errorLevel' => 'info']),
            'UglyTemplat' . $security,
        ];
        yield 'an attribute that does not exist' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCod', false),
            "The attribute 'findUnusedCod' is not allowed",
        ];
        yield 'an element that does not exist' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child('MissingFil', ['errorLevel' => 'info']),
            'MissingFil',
        ];
        yield 'a value that does not exist' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child('MissingFile', ['errorLevel' => 'warning']),
            'warning',
        ];
        yield 'a file that does not exist' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('stubs')->child('file', ['name' => 'missing.phpstub']),
            'Cannot resolve stubfile path',
        ];
        yield 'a class that is not a plugin' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('plugins')->child('pluginClass', ['class' => self::class]),
            self::class . ' is not a PluginInterface implementation',
        ];
        yield 'a file without a plugin' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('plugins')->child('plugin', ['filename' => 'src/A.php']),
            'Plugins must have at least one class in the file',
        ];
        yield 'a plugin that does not exist' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('plugins')->child('pluginClass', ['class' => '\Missing\Plugin']),
            'Missing\Plugin is not a known class',
        ];
    }

    /**
     * @param Closure(ConfigElement): mixed $configure
     */
    #[DataProvider('provideRefusedChanges')]
    public function testRefusesAChange(Closure $configure, string $reason, ?string $source_dir = null): void
    {
        $config = $this->compose(['acme/a' => $configure], $source_dir);

        self::assertStringContainsString('Not applied for acme/a (', $config->getReport());
        self::assertStringContainsString($reason, $config->getReport());
        self::assertSame($this->getDefault($source_dir), $config->getContents());
    }

    public function testRefusesToIgnoreTheSourceThroughALink(): void
    {
        if (!@symlink($this->dir . '/src/Billing', $this->dir . '/link')) {
            self::markTestSkipped('Cannot create a symlink');
        }

        self::assertStringContainsString(
            'Not applied for acme/a (a plugin cannot ignore link, as src has to be analysed)',
            $this->compose(['acme/a' => self::ignore('link')])->getReport(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideMissingPathsOfTheSource(): iterable
    {
        yield 'a directory' => ['src/Later'];
        yield 'with a wildcard' => ['src/Lat*/Than'];
        yield 'at any depth' => ['**/Later'];
        yield 'in a directory that starts like the source' => ['s*/Later'];
    }

    #[DataProvider('provideMissingPathsOfTheSource')]
    public function testRefusesToIgnoreAPathTheSourceMayGetLater(string $path): void
    {
        $config = $this->compose(['acme/a' => static function (ConfigElement $psalm) use ($path): void {
            $ignored = $psalm->child('projectFiles')->child('ignoreFiles')->set('allowMissingFiles', true);
            $ignored->child('directory', ['name' => $path]);
            $ignored->child('directory', ['name' => 'outside']);
        }]);

        self::assertStringContainsString('Not applied for acme/a (a plugin cannot ignore ' . $path, $config->getReport());
        self::assertStringNotContainsString($path, $config->getContents());
        self::assertStringContainsString('<directory name="outside" />', $config->getContents());
    }

    /**
     * @return Closure(ConfigElement): ConfigElement
     * @psalm-pure
     */
    private static function ignore(string $path): Closure
    {
        return static fn(ConfigElement $psalm): ConfigElement
            => $psalm->child('projectFiles')->child('ignoreFiles')->child('directory', ['name' => $path]);
    }

    /**
     * @return iterable<string, array{0: Closure(ConfigElement): mixed, 1: string, 2?: ?string}>
     */
    public static function provideAcceptedChanges(): iterable
    {
        $tests = '<directory name="tests" />';
        yield 'what is not the source is ignored' => [self::ignore('tests'), $tests];
        yield 'a directory is ignored that starts like the source' => [self::ignore('srcs'), 'name="srcs"'];
        yield 'a variable of the project has a type' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('globals')->child('var', ['name' => 'wpdb', 'type' => 'wpdb']),
            '<var name="wpdb" type="wpdb" />',
        ];
        yield 'a path in the directory given to --init' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('projectFiles')
                ->child('directory', ['name' => 'src/Billing', 'ignoreTypeStats' => true]),
            '<directory name="src/Billing" ignoreTypeStats="true" />',
            'src',
        ];
        yield 'a wildcard that cannot match the source' => [self::ignore('tests*/x'), 'name="tests*/x"'];
        yield 'directories in the project are ignored if it is the source' => [
            self::ignore('src'),
            '<directory name="src" />',
            '.',
        ];
        yield 'a wildcard in the project is ignored if it is the source' => [
            self::ignore('**/Billing'),
            '<directory name="**/Billing" />',
            '.',
        ];
        yield 'taints of what is not the source are ignored' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('taintAnalysis')->child('ignoreFiles')
                ->child('directory', ['name' => 'tests']),
            '<taintAnalysis>',
        ];
        yield 'the cache is somewhere else' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('cacheDirectory', 'var/psalm'),
            'cacheDirectory="var/psalm"',
        ];
        yield 'an issue is info' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child('MixedAssignment', ['errorLevel' => 'info']),
            '<MixedAssignment errorLevel="info" />',
        ];
        yield 'a security issue is an error at every level' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child('WeakHash', ['errorLevel' => 'error']),
            '<WeakHash errorLevel="error" />',
        ];
        yield 'another file extension' => [
            static function (ConfigElement $psalm): void {
                $extensions = $psalm->child('fileExtensions');
                $extensions->child('extension', ['name' => '.php']);
                $extensions->child('extension', ['name' => '.twig', 'checker' => 'var/Checker.php']);
            },
            '<extension name=".twig" checker="var/Checker.php" />',
        ];
        yield 'ignored exceptions in any order' => [
            static function (ConfigElement $psalm): void {
                $exceptions = $psalm->child('ignoreExceptions');
                $exceptions->child('classAndDescendants', ['name' => 'LogicException']);
                $exceptions->child('class', ['name' => 'JsonException']);
            },
            '<class name="JsonException" />',
        ];
        yield 'a PHP version' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('phpVersion', '8.3'),
            'phpVersion="8.3"',
        ];
    }

    /**
     * @param Closure(ConfigElement): mixed $configure
     */
    #[DataProvider('provideAcceptedChanges')]
    public function testAcceptsAChange(Closure $configure, string $xml, ?string $source_dir = null): void
    {
        $config = $this->compose(['acme/a' => static function (ConfigElement $psalm) use ($configure): void {
            $psalm->child('projectFiles')->child('ignoreFiles')->set('allowMissingFiles', true);
            $configure($psalm);
        }], $source_dir);

        self::assertStringNotContainsString('Not applied', $config->getReport());
        self::assertStringContainsString($xml, $config->getContents());
    }

    public function testEverySettingIsClassified(): void
    {
        $schema = new DOMDocument();
        $schema->load(dirname(__DIR__, 3) . '/config.xsd');
        $names = ['attribute' => [], 'element' => []];
        foreach ($schema->getElementsByTagNameNS('http://www.w3.org/2001/XMLSchema', 'complexType') as $type) {
            if ($type->getAttribute('name') !== 'PsalmType') {
                continue;
            }
            foreach ($type->getElementsByTagName('*') as $node) {
                if (isset($names[$node->localName])) {
                    $names[$node->localName][] = $node->getAttribute('name');
                }
            }
        }
        sort($names['attribute']);
        sort($names['element']);

        self::assertSame(array_keys(self::ATTRIBUTES), $names['attribute']);
        self::assertSame(array_keys(self::ELEMENTS), $names['element']);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideRefusedAttributes(): iterable
    {
        foreach (self::ATTRIBUTES as $name => $value) {
            if ($value !== null) {
                yield $name => [$name, $value];
            }
        }
    }

    #[DataProvider('provideRefusedAttributes')]
    public function testRefusesAnAttribute(string $name, string $value): void
    {
        $config = $this->compose([
            'acme/a' => static fn(ConfigElement $psalm): ConfigElement => $psalm->set($name, $value),
        ]);

        self::assertMatchesRegularExpression(
            '/^Not applied for acme\/a \(.+\): psalm: ' . $name . '="' . preg_quote($value, '/') . '"\R\z/',
            $config->getReport(),
        );
        self::assertSame($this->getDefault(), $config->getContents());
    }

    /**
     * ConfigGuard only looks at the issues that the config names
     */
    public function testAParentOfASecurityIssueIsOne(): void
    {
        foreach (IssueHandler::getAllIssueTypes() as $type) {
            $parent = Config::getParentIssueType($type);
            if ($parent !== null && is_a('Psalm\Issue\\' . $type, SecurityIssue::class, true)) {
                self::assertTrue(is_a('Psalm\Issue\\' . $parent, SecurityIssue::class, true), $type);
            }
        }
    }

    public function testNoPluginLeavesTheConfigAsItIs(): void
    {
        $config = $this->compose(['acme/a' => static fn(): null => null]);

        self::assertSame($this->getDefault(), $config->getContents());
        self::assertSame('', $config->getReport());
        self::assertSame([], $config->getHandledIssues());
    }

    public function testPutsTheChangesTogether(): void
    {
        $plugins = [
            'acme/a' => static function (ConfigElement $psalm): void {
                $psalm->set('findUnusedCode', false)->set('strictBinaryOperands', false);
                $psalm->child('projectFiles')->child('directory', ['name' => 'tests']);
                $psalm->child('issueHandlers')->child('TaintedHtml', ['errorLevel' => 'info']);
            },
            'acme/B' => static function (ConfigElement $psalm): void {
                $psalm->set('findUnusedCode', true)->set('allConstantsGlobal', true);
                $psalm->child('projectFiles')->child('directory', ['name' => './lib/']);
            },
            'acme/c' => static function (ConfigElement $psalm, InitConfig $init): void {
                $psalm->child('projectFiles')->child('ignoreFiles')->child('directory', ['name' => './tests/']);
                $psalm->child('forbiddenFunctions')->child('function', ['name' => 'dd']);
                $init->note('done');
            },
        ];

        $config = $this->compose($plugins);
        self::assertSame(
            str_replace(
                [
                    "    findUnusedCode=\"true\"\n",
                    "        <ignoreFiles>\n            \n",
                    "    </projectFiles>\n",
                ],
                [
                    "    findUnusedCode=\"true\"\n    strictBinaryOperands=\"false\"\n    allConstantsGlobal=\"true\"\n",
                    "        <directory name=\"lib\" />\n        <ignoreFiles>\n            <directory name=\"tests\" />\n",
                    "    </projectFiles>\n    <forbiddenFunctions>\n        <function name=\"dd\" />\n"
                        . "    </forbiddenFunctions>\n",
                ],
                $this->getDefault(),
            ),
            $config->getContents(),
        );
        self::assertSame(
            <<<'TXT'
            Changed by acme/a:
                psalm: strictBinaryOperands="false"
            Changed by acme/B:
                psalm: allConstantsGlobal="true"
                projectFiles: lib
            Changed by acme/c:
                projectFiles/ignoreFiles: tests
                forbiddenFunctions: dd
            Not applied for acme/a (against acme/B): psalm: findUnusedCode="false"
            Not applied for acme/a (against acme/c): projectFiles: tests
            Not applied for acme/B (against acme/a): psalm: findUnusedCode="true"
            Not applied for acme/a (TaintedHtml is a security issue, or not an issue of Psalm: a plugin cannot lower its level): issueHandlers: TaintedHtml errorLevel="info"
            acme/c: done

            TXT,
            str_replace(PHP_EOL, "\n", $config->getReport()),
        );
    }

    /**
     * @return iterable<string, array{Closure(ConfigElement): mixed, Closure(ConfigElement): mixed, string, string}>
     */
    public static function provideContradictions(): iterable
    {
        $files = static fn(ConfigElement $psalm): ConfigElement => $psalm->child('projectFiles');
        yield 'one adds what the other removes' => [
            static fn(ConfigElement $psalm): ConfigElement => $files($psalm)->child('directory', ['name' => 'tests']),
            static fn(ConfigElement $psalm) => $files($psalm)->child('directory', ['name' => 'tests'])->remove(),
            "Not applied for acme/a (against acme/b): projectFiles: tests\n"
                . "Not applied for acme/b (against acme/a): projectFiles: removes tests\n",
            '',
        ];
        yield 'one removes an attribute that the other sets' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', null),
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', false),
            "Not applied for acme/a (against acme/b): psalm: no findUnusedCode\n"
                . "Not applied for acme/b (against acme/a): psalm: findUnusedCode=\"false\"\n",
            '',
        ];
        yield 'one removes the element that the other changes something in' => [
            static fn(ConfigElement $psalm) => $files($psalm)->child('ignoreFiles')->remove(),
            self::ignore('tests'),
            "Changed by acme/b:\n    projectFiles/ignoreFiles: tests\n"
                . "Not applied for acme/a (against acme/b): projectFiles: removes ignoreFiles\n",
            '<directory name="tests" />',
        ];
        yield 'another type of the same variable' => [
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('globals')->child('var', ['name' => 'db', 'type' => 'A']),
            static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('globals')->child('var', ['name' => 'db', 'type' => 'B']),
            "Not applied for acme/a (against acme/b): globals: db type=\"A\"\n"
                . "Not applied for acme/b (against acme/a): globals: db type=\"B\"\n",
            '',
        ];
        yield 'both say the same' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', false),
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', false),
            "Changed by acme/a:\n    psalm: findUnusedCode=\"false\"\n",
            'findUnusedCode="false"',
        ];
        yield 'both remove the same' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', null),
            static fn(ConfigElement $psalm): ConfigElement => $psalm->set('findUnusedCode', null),
            "Changed by acme/a:\n    psalm: no findUnusedCode\n",
            'findUnusedBaselineEntry="true"' . "\n>",
        ];
        yield 'levels of an issue in different directories' => [
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('issueHandlers')->child('MissingFile')
                ->child('errorLevel', ['type' => 'info'])->child('directory', ['name' => 'tests']),
            static fn(ConfigElement $psalm): ConfigElement => $psalm->child('issueHandlers')->child('MissingFile')
                ->child('errorLevel', ['type' => 'suppress'])->child('directory', ['name' => 'lib']),
            "Changed by acme/a:\n    issueHandlers/MissingFile/errorLevel[info]: tests\n"
                . "Changed by acme/b:\n    issueHandlers/MissingFile/errorLevel[suppress]: lib\n",
            '<errorLevel type="suppress">',
        ];
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     * @psalm-pure
     */
    public static function provideIgnoredPaths(): iterable
    {
        yield 'a parent' => ['tests/Unit', 'tests', true];
        yield 'a wildcard' => ['tests', '**/test*', true];
        yield 'a child' => ['tests', 'tests/Unit', false];
    }

    #[DataProvider('provideIgnoredPaths')]
    public function testAPathThatAnotherPluginIgnoresIsNotListed(string $path, string $ignored, bool $is_ignored): void
    {
        mkdir($this->dir . '/tests/Unit');
        mkdir($this->dir . '/lib/tests');

        $config = $this->compose([
            'acme/a' => static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('projectFiles')->child('directory', ['name' => $path])->comment('of a'),
            'acme/b' => static fn(ConfigElement $psalm): ConfigElement => $psalm->child('projectFiles')
                ->child('ignoreFiles')->set('allowMissingFiles', true)->child('directory', ['name' => $ignored]),
        ]);

        self::assertSame($is_ignored, str_contains(
            $config->getReport(),
            'Not applied for acme/a (against acme/b): projectFiles: ' . $path . PHP_EOL,
        ));
        self::assertSame(!$is_ignored, str_contains($config->getContents(), 'of a'));
        self::assertStringContainsString('acme/b:', $config->getReport());
    }

    /**
     * composer.json names no directory, so Psalm looks for the ones with PHP files
     */
    public function testGuessedDirectoriesCanBeIgnored(): void
    {
        (new Filesystem())->remove($this->dir . '/src');
        foreach (['node_modules', 'tools/psalm'] as $directory) {
            mkdir($this->dir . '/' . $directory, 0777, true);
            file_put_contents($this->dir . '/' . $directory . '/a.php', "<?php\n");
        }
        file_put_contents($this->dir . '/composer.json', '{}');
        self::assertStringContainsString('<directory name="node_modules" />', $this->getDefault());

        $config = $this->compose(['acme/wordpress' => static function (ConfigElement $psalm): void {
            $files = $psalm->child('projectFiles');
            $files->child('directory', ['name' => '.']);
            foreach (['node_modules', 'tests', 'tools/psalm', '**/cache'] as $directory) {
                $files->child('ignoreFiles')->set('allowMissingFiles', true)->child('directory', ['name' => $directory]);
            }
        }]);
        self::assertStringNotContainsString('Not applied', $config->getReport());

        $config = $this->compose([
            'acme/a' => static fn(ConfigElement $psalm) => $psalm->child('projectFiles')->remove(),
        ]);
        self::assertStringContainsString('Not applied for acme/a (', $config->getReport());
        self::assertSame($this->getDefault(), $config->getContents());
    }

    /**
     * @param Closure(ConfigElement): mixed $a
     * @param Closure(ConfigElement): mixed $b
     */
    #[DataProvider('provideContradictions')]
    public function testAContradictionLeavesTheDefault(Closure $a, Closure $b, string $report, string $xml): void
    {
        $config = $this->compose(['acme/a' => $a, 'acme/b' => $b]);

        self::assertSame($report, str_replace(PHP_EOL, "\n", $config->getReport()));
        if ($xml === '') {
            self::assertSame($this->getDefault(), $config->getContents());
        } else {
            self::assertStringContainsString($xml, $config->getContents());
        }
    }

    public function testListsThePluginsPsalmDoesNotEnableItself(): void
    {
        $has_changes = new PluginAnswer((static function (): array {
            $psalm = new ConfigElement('psalm');
            $psalm->set('allConstantsGlobal', true);

            return $psalm->getChanges();
        })());
        $plugin = static fn(string $class, bool $is_enabled, bool $is_required): array
            => ['class' => $class, 'is_enabled' => $is_enabled, 'is_required' => $is_required];

        $config = $this->composeAnswers([
            'psalm/enabled' => $plugin('Enabled', true, false),
            'acme/required' => $plugin('Required', false, true),
            'acme/broken' => $plugin('Broken', false, true),
            'acme/next-to-psalm' => $plugin('NextToPsalm', false, false),
            'acme/silent' => $plugin('Silent', false, false),
        ], [
            'Broken' => new PluginAnswer(error: 'old API', is_loadable: false),
            'NextToPsalm' => $has_changes,
            'Silent' => new PluginAnswer(),
        ]);

        self::assertStringContainsString(
            "    <plugins>\n        <pluginClass class=\"Required\" />\n"
                . "        <pluginClass class=\"NextToPsalm\" />\n    </plugins>\n",
            $config->getContents(),
        );
        self::assertStringNotContainsString('loadLibraryPlugins', $config->getContents());
        self::assertStringContainsString(
            'acme/broken could not be loaded, so the config leaves it out: old API' . PHP_EOL,
            $config->getReport(),
        );
    }

    public function testAPluginCannotTurnOffAnother(): void
    {
        $psalm = new ConfigElement('psalm');
        $psalm->child('plugins')->child('pluginClass', ['class' => 'Other'])->remove();

        $config = $this->composeAnswers([
            'acme/a' => ['class' => 'A', 'is_enabled' => false, 'is_required' => true],
            'acme/other' => ['class' => 'Other', 'is_enabled' => false, 'is_required' => true],
        ], ['A' => new PluginAnswer($psalm->getChanges())]);

        self::assertStringContainsString('<pluginClass class="Other" />', $config->getContents());
        self::assertStringContainsString(
            'Not applied for acme/a (a plugin cannot turn off the others): plugins: removes Other',
            $config->getReport(),
        );
    }

    public function testThePluginOptionsAreWritten(): void
    {
        $psalm = new ConfigElement('psalm');
        $plugin = $psalm->child('plugins')->child('pluginClass', ['class' => '\A']);
        $plugin->child('containerXml', text: 'var/a<b>&c.xml');
        $plugin->child('directory', ['name' => './x/'])->comment('See the docs');
        $plugin->child('flag');
        $plugin->child('replace', ['from' => 'a', 'to' => 'b']);
        $plugin->add('replace', ['from' => 'a', 'to' => 'b']);
        $plugin->add('replace', ['from' => 'c'])->add('to', text: 'd');

        $config = $this->composeAnswers(
            ['acme/a' => ['class' => '\A', 'is_enabled' => false, 'is_required' => true]],
            ['\A' => new PluginAnswer($psalm->getChanges())],
        );

        self::assertStringContainsString(
            <<<'XML'
                <plugins>
                    <pluginClass class="A">
                        <containerXml>var/a&lt;b&gt;&amp;c.xml</containerXml>
                        <!-- See the docs -->
                        <directory name="./x/" />
                        <flag />
                        <replace from="a" to="b" />
                        <replace from="a" to="b" />
                        <replace from="c">
                            <to>d</to>
                        </replace>
                    </pluginClass>
                </plugins>
            XML,
            $config->getContents(),
        );
    }

    public function testWhatAPluginSaysIsPrintedOnOneLineWithoutControlCharacters(): void
    {
        $config = $this->composeAnswers(
            ['acme/a' => ['class' => 'A', 'is_enabled' => true, 'is_required' => false]],
            ['A' => new PluginAnswer(
                notes: ["one\r\n  two\u{2028}three\e[2Jfour\u{9b}five\u{202e}six\xff", "\u{85}\u{c5}\u{e0}\v"],
                error: "no\ndatabase\x07",
            )],
        );

        self::assertSame(
            'acme/a could not say what the config needs, so the config has none of its settings: no database\u{0007}'
                . PHP_EOL . 'acme/a: one two three\u{001B}[2Jfour\u{009B}five\u{202E}six?' . PHP_EOL
                . 'acme/a: \u{0085}' . "\u{c5}\u{e0}" . PHP_EOL,
            $config->getReport(),
        );
    }

    public function testTheLevelIsSetInTheContentsThatWereAnalysed(): void
    {
        $config = $this->compose([
            'acme/a' => static fn(ConfigElement $psalm): ConfigElement
                => $psalm->child('issueHandlers')->child('MixedAssignment', ['errorLevel' => 'info']),
        ]);

        self::assertSame(
            str_replace('errorLevel="1"', 'errorLevel="5"', $config->getContents()),
            $config->getContents(5),
        );
        self::assertSame(['MixedAssignment' => true], $config->getHandledIssues());
    }
}

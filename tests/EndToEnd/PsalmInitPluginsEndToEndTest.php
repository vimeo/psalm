<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Init\ConfigChange;
use Psalm\Internal\Init\InitWorker;
use Psalm\Internal\Init\PluginAnswer;
use Psalm\Issue\SecurityIssue;
use Psalm\Tests\Internal\Init\NewConfigTest;
use Psalm\Tests\TemporaryDirectory;
use SimpleXMLElement;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_filter;
use function array_keys;
use function basename;
use function count;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_a;
use function json_decode;
use function json_encode;
use function mkdir;
use function rename;
use function sprintf;
use function str_replace;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * Plugins that change the config `psalm --init` creates, or fail to: Psalm asks them in a process of its own
 */
final class PsalmInitPluginsEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private const OTHER_PLUGIN = '$init->psalm->set("allConstantsGlobal", true);';

    private string $dir = '';

    #[Override]
    protected function setUp(): void
    {
        $this->dir = TemporaryDirectory::create('PsalmInitPlugins_');
        mkdir($this->dir . '/src');
        file_put_contents(
            $this->dir . '/src/a.php',
            "<?php\nfunction a(mixed \$m): mixed {\n    \$a = \$m;\n    return \$a;\n}\n",
        );
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    /**
     * @param string $vendor_dir of the project, or of the installation of Psalm
     * @param array<string, string> $plugins the code of configureInit(), or a whole file, by the name of the class
     */
    private function installPlugins(string $vendor_dir, array $plugins): void
    {
        mkdir($vendor_dir . '/composer', 0777, true);
        $packages = [];
        $requirements = [];
        foreach ($plugins as $name => $code) {
            mkdir($vendor_dir . '/acme/' . $name, 0777, true);
            file_put_contents(
                $vendor_dir . '/acme/' . $name . '/Plugin.php',
                str_replace(['%name', '%code'], [$name, $code], <<<'PHP'
                    <?php
                    namespace Acme\%name;

                    final class Plugin implements \Psalm\Plugin\PluginInitInterface
                    {
                        public function configureInit(\Psalm\Plugin\InitConfig $init): void
                        {
                            %code
                        }
                    }
                    PHP),
            );
            $packages[] = [
                'name' => 'acme/' . $name,
                'install-path' => '../acme/' . $name,
                'extra' => ['psalm' => ['pluginClass' => 'Acme\\' . $name . '\\Plugin']],
            ];
            $requirements['acme/' . $name] = '*';
        }
        file_put_contents($vendor_dir . '/composer/installed.json', json_encode(['packages' => $packages], JSON_THROW_ON_ERROR));
        file_put_contents(dirname($vendor_dir) . '/composer.json', json_encode(['require-dev' => $requirements], JSON_THROW_ON_ERROR));
        file_put_contents(
            $vendor_dir . '/autoload.php',
            str_replace('%file', var_export(self::getVendorDir() . '/composer/ClassLoader.php', true), <<<'PHP'
                <?php
                if (!class_exists(Composer\Autoload\ClassLoader::class, false)) {
                    require %file;
                }
                $loader = new Composer\Autoload\ClassLoader(__DIR__);
                $loader->setPsr4('Acme\\', __DIR__ . '/acme');
                $loader->register();
                return $loader;
                PHP),
        );
    }

    /**
     * @psalm-pure
     */
    private static function getVendorDir(): string
    {
        return dirname(__DIR__, 2) . '/vendor';
    }

    /**
     * @param list<string> $arguments
     * @param list<string> $php_arguments
     */
    private function init(array $arguments, ?string $psalm = null, array $php_arguments = []): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, ...$php_arguments, $psalm ?? $this->psalm, '--init', '--no-cache', ...$arguments],
            $this->dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringNotContainsString('Uncaught', $process->getErrorOutput());

        return $process;
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     * @psalm-pure
     */
    public static function provideFailures(): iterable
    {
        $has_none = 'acme/Fails could not say what the config needs, so the config has none of its settings: ';

        yield 'an exception' => ['throw new \RuntimeException("no\ndatabase \e[31m");', $has_none . 'no database \u{001B}[31m', true];
        yield 'exit' => ['exit(0);', $has_none . 'the code it ran called exit() or die().', true];
        yield 'a fatal error' => [
            'eval("interface A { function a(int \$x); } class B implements A { function a(string \$x) {} }");',
            $has_none . 'Declaration of B::a(string $x) must be compatible with A::a(int $x) in ',
            true,
        ];
        yield 'an invalid name' => [
            '$init->psalm->set("strictBinaryOperands", false)->set("a b", true);',
            $has_none . '"a b" is not the name of an element or attribute',
            true,
        ];
        $not_loaded = 'acme/Fails could not be loaded, so the config leaves it out: ';
        yield 'an exception of its file' => ['} } throw new \LogicException("old API"); {{', $not_loaded . 'old API', false];
        yield 'exit in its file' => [
            '} } exit; {{',
            $not_loaded . 'the code it ran called exit() or die().',
            false,
        ];
    }

    #[DataProvider('provideFailures')]
    public function testAPluginThatFailsDoesNotStopTheInit(string $code, string $message, bool $is_listed): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Fails' => $code, 'Other' => self::OTHER_PLUGIN]);

        $process = $this->init(['--error-level=3']);

        self::assertStringContainsString($message, $process->getOutput());
        self::assertSame(
            '<?xml version="1.0"?>
<psalm
    errorLevel="3"
    resolveFromConfigFile="true"
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    findUnusedBaselineEntry="true"
    findUnusedCode="true"
    allConstantsGlobal="true"
>
    <projectFiles>
        <directory name="src" />
        <ignoreFiles>
            <directory name="vendor" />
        </ignoreFiles>
    </projectFiles>
    <plugins>
' . ($is_listed ? "        <pluginClass class=\"Acme\\Fails\\Plugin\" />\n" : '')
                . '        <pluginClass class="Acme\Other\Plugin" />
    </plugins>
</psalm>
',
            file_get_contents($this->dir . '/psalm.xml'),
        );
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideLoops(): iterable
    {
        yield 'silent' => ['while (true) { usleep(1000); }'];
        yield 'that writes lines' => ['while (true) { fwrite(STDOUT, "x\n"); }'];
    }

    #[DataProvider('provideLoops')]
    public function testAPluginThatHangsIsStopped(string $code): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Hangs' => $code, 'Other' => self::OTHER_PLUGIN]);
        file_put_contents(
            $this->dir . '/vendor/acme/Hangs/Named.php',
            '<?php ' . $code,
        );
        $worker = new InitWorker($this->dir, 1.0);
        $config = '<psalm xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="src" />'
            . '</projectFiles>%s</psalm>';

        try {
            self::assertEquals(
                new PluginAnswer(error: 'no answer within 1 seconds'),
                $worker->ask('Acme\Hangs\Plugin', ['src']),
            );
            self::assertSame('no answer within 1 seconds', $worker->check(null, sprintf($config, ''), sprintf(
                $config,
                '<plugins><pluginClass class="Acme\Hangs\Named" /></plugins>',
            )));
            self::assertEquals(
                new PluginAnswer([new ConfigChange([], ['allConstantsGlobal' => 'true'])]),
                $worker->ask('Acme\Other\Plugin', ['src']),
            );
        } finally {
            $worker->stop();
        }
    }

    /**
     * What a plugin adds to the config, whose code ends the process or is not what the config needs
     *
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function provideNamedCode(): iterable
    {
        $list = '$init->psalm->child("plugins")->child("pluginClass", ["class" => "Acme\\\\Fails\\\\Named"]);';
        yield 'a plugin that ends the process' => [
            $list,
            'namespace Acme\Fails; exit; class Named {}',
            'Not applied for acme/Fails (the code it ran called exit() or die()',
        ];
        yield 'a class that is not a plugin' => [
            $list,
            'namespace Acme\Fails; class Named {}',
            'Not applied for acme/Fails (Acme\Fails\Named is not a PluginInterface implementation): plugins: ',
        ];
        yield 'a scanner that ends the process' => [
            '$extensions = $init->psalm->child("fileExtensions");
            $extensions->child("extension", ["name" => ".php"]);
            $extensions->child("extension", ["name" => ".twig", "scanner" => "vendor/acme/Fails/Named.php"]);',
            'exit; class Named extends \Psalm\Internal\Scanner\FileScanner {}',
            'Not applied for acme/Fails (the code it ran called exit() or die()',
        ];
    }

    #[DataProvider('provideNamedCode')]
    public function testTheCodeThatAPluginNamesDoesNotStopTheInit(string $change, string $code, string $report): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Fails' => $change, 'Other' => self::OTHER_PLUGIN]);
        file_put_contents($this->dir . '/vendor/acme/Fails/Named.php', '<?php ' . $code);

        // the analysis that picks the level loads the classes of the config
        $output = $this->init([])->getOutput();

        self::assertStringContainsString($report, $output);
        $config = (string) file_get_contents($this->dir . '/psalm.xml');
        self::assertStringNotContainsString('Named', $config);
        self::assertStringContainsString('allConstantsGlobal="true"', $config);
    }

    public function testARequiredPluginThatCannotBeLoadedIsLeftOut(): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Old' => '', 'NoPlugin' => '']);
        file_put_contents(
            $this->dir . '/vendor/acme/Old/Plugin.php',
            '<?php namespace Acme\Old; exit; class Plugin implements \Psalm\Plugin\PluginEntryPointInterface {}',
        );
        file_put_contents($this->dir . '/vendor/acme/NoPlugin/Plugin.php', '<?php namespace Acme\NoPlugin; class Plugin {}');

        $output = $this->init(['--error-level=3'])->getOutput();

        self::assertStringContainsString('acme/Old could not be loaded, so the config leaves it out: the code', $output);
        self::assertStringContainsString('acme/NoPlugin could not be loaded, so the config leaves it out: Acme', $output);
        self::assertStringNotContainsString('<plugins>', (string) file_get_contents($this->dir . '/psalm.xml'));
    }

    /**
     * Installs a plugin that Psalm enables itself
     */
    private function installEnabledPlugin(string $file, string $more = ''): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Enabled' => '']);
        file_put_contents($this->dir . '/vendor/acme/Enabled/Plugin.php', "<?php\nnamespace Acme\\Enabled;\n" . $file);
        file_put_contents($this->dir . '/vendor/acme/Enabled/More.php', '<?php namespace Acme\Enabled; ' . $more);
        $installed_json = $this->dir . '/vendor/composer/installed.json';
        file_put_contents(
            $installed_json,
            str_replace('acme\/Enabled"', 'webmozart\/assert"', (string) file_get_contents($installed_json)),
        );
        file_put_contents($this->dir . '/composer.json', '{}');
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideHooks(): iterable
    {
        $hook = 'public function configureInit(\Psalm\Plugin\InitConfig $init): void { ' . self::OTHER_PLUGIN . ' }';

        yield 'an interface that extends it' => [
            'class Plugin implements More { ' . $hook . ' }',
            'interface More extends \Psalm\Plugin\PluginInitInterface {}',
        ];
        yield 'a class after another one' => [
            "use Psalm\\Plugin\\PluginEntryPointInterface;\nfinal class Support implements PluginEntryPointInterface\n{ public function __invoke(\\Psalm\\Plugin\\RegistrationInterface \$r, ?\\SimpleXMLElement \$c = null): void {} }\n"
                . 'class Plugin implements \Psalm\Plugin\PluginInitInterface { ' . $hook . ' }',
            '',
        ];
        yield 'a trait' => [
            "use Psalm\\Plugin\\PluginInitInterface as Hook;\n" . 'class Plugin implements Hook { use More; }',
            'trait More { ' . $hook . ' }',
        ];
    }

    #[DataProvider('provideHooks')]
    public function testAsksAPluginThatPsalmEnables(string $plugin, string $more): void
    {
        $this->installEnabledPlugin($plugin, $more);

        self::assertStringContainsString(
            'Changed by webmozart/assert:' . PHP_EOL . '    psalm: allConstantsGlobal="true"' . PHP_EOL,
            $this->init(['--error-level=3'])->getOutput(),
        );
    }

    public function testStartsNoProcessForAPluginThatPsalmEnablesAndThatHasNoHook(): void
    {
        $this->installEnabledPlugin(
            "exit;\nfinal class Plugin implements PluginEntryPointInterface,\n    PluginFileReadsInterface\n{\n}\n",
        );

        $process = $this->init(['--error-level=3'], null, ['-d', 'disable_functions=proc_open,putenv']);

        self::assertStringNotContainsString('No plugin could be asked', $process->getOutput());
        self::assertStringNotContainsString('<plugins>', (string) file_get_contents($this->dir . '/psalm.xml'));
    }

    public function testAPluginThatPsalmEnablesAndThatCannotBeLoadedIsReported(): void
    {
        $this->installEnabledPlugin('class Plugin extends Missing {}');

        self::assertStringContainsString(
            'webmozart/assert could not be loaded, and Psalm enables it: Class "Acme\Enabled\Missing" not found',
            $this->init(['--error-level=3'])->getOutput(),
        );
        self::assertStringNotContainsString('lugins', (string) file_get_contents($this->dir . '/psalm.xml'));
    }

    public function testEachPluginStartsInTheProjectAndInTheOrderOfTheirNames(): void
    {
        $code = '$init->note(basename((string) getcwd()) . " " . (getenv("LAST") ?: "none") . getenv("PSALM_INIT_WORKER"));'
            . 'putenv("LAST=" . __NAMESPACE__); chdir("/");';
        $this->installPlugins($this->dir . '/vendor', ['B' => $code, 'A' => $code]);

        $output = $this->init(['--error-level=3'])->getOutput();

        $dir = basename($this->dir);
        self::assertStringContainsString(
            'acme/A: ' . $dir . ' none' . PHP_EOL . 'acme/B: ' . $dir . ' Acme\A' . PHP_EOL,
            $output,
        );
    }

    /**
     * Each element of NewConfigTest::ELEMENTS that a plugin may write as it likes, with what is most likely to hide
     * a security issue
     */
    public function testTheElementsWithoutARuleHideNoSecurityIssue(): void
    {
        $extensions = '';
        foreach ((new SimpleXMLElement((string) file_get_contents(dirname(__DIR__, 2) . '/config.xsd')))->xpath(
            '//*[@name="ExtensionType"]//*[local-name()="enumeration"]',
        ) ?: [] as $extension) {
            $extensions .= '<extension name="' . (string) $extension['value'] . '" />';
        }
        self::assertNotSame('', $extensions);

        $elements = [
            'classesComparedByValue' => '<class name="Repo" />',
            'disableExtensions' => $extensions,
            'enableExtensions' => $extensions,
            'extraFiles' => '<directory name="src" />',
            'forbiddenConstants' => '<constant name="INI_ALL" />',
            'forbiddenFunctions' => '<function name="system" /><function name="echo" /><function name="unserialize" />',
            'ignoreExceptions' => '<classAndDescendants name="Exception" />',
            'stubs' => '<file name="other.phpstub" />',
            'unsuppressibleIssues' => '<issue name="TaintedHtml" allowSuppressions="true" /><issue name="MixedIssue" />',
        ];
        self::assertSame(
            array_keys(array_filter(NewConfigTest::ELEMENTS, static fn(bool $has_rule): bool => !$has_rule)),
            array_keys($elements),
        );

        file_put_contents($this->dir . '/other.phpstub', '<?php class Other {}');
        file_put_contents($this->dir . '/src/a.php', <<<'PHP'
            <?php
            final class Repo {
                public function __construct(private string $q) {}
                public function get(): string { return $this->q; }
                /** @psalm-taint-sink html $x */
                public function out(string $x): void {}
            }
            function run(\PDO $pdo, \mysqli $db, \Redis $redis): void {
                $q = (string) $_GET['q'];
                $pdo->query($q);
                $db->query($q);
                mysqli_query($db, $q);
                $redis->eval($q);
                system($q);
                unserialize($q);
                header('Location: ' . $q);
                curl_init($q);
                file_get_contents($q);
                ldap_search(ldap_connect(), 'a', $q);
                simplexml_load_string($q, null, LIBXML_NOENT);
                echo (new Repo($q))->get();
                (new Repo($q))->out($q);
                try { echo $q; } catch (\Exception $e) { echo $q; }
                if (new Repo('a') == new Repo($q)) { echo INI_ALL . $q; }
                include $q;
            }
            PHP);

        $issues = $this->findSecurityIssues('');
        self::assertGreaterThan(15, count($issues));
        $xml = '';
        foreach ($elements as $name => $content) {
            $xml .= '<' . $name . '>' . $content . '</' . $name . '>';
        }
        self::assertSame([], array_diff($issues, $this->findSecurityIssues($xml)));
    }

    /**
     * @return list<string>
     */
    private function findSecurityIssues(string $elements): array
    {
        file_put_contents(
            $this->dir . '/psalm.xml',
            '<psalm errorLevel="1" xmlns="https://getpsalm.org/schema/config"><projectFiles><directory name="src" />'
                . '</projectFiles>' . $elements . '</psalm>',
        );
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', '--threads=1', '--output-format=json'],
            $this->dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();
        $issues = [];
        /** @var array{type: string, line_from: int, column_from: int} $issue */
        foreach (json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR) as $issue) {
            if (is_a('Psalm\Issue\\' . $issue['type'], SecurityIssue::class, true)) {
                $issues[] = $issue['type'] . ':' . $issue['line_from'] . ':' . $issue['column_from'];
            }
        }

        return $issues;
    }

    public function testWithoutAProcessNoPluginIsAsked(): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Other' => self::OTHER_PLUGIN]);

        $process = $this->init(['--error-level=3'], null, ['-d', 'disable_functions=proc_open']);

        self::assertStringContainsString(
            'No plugin could be asked what the config needs: ',
            $process->getOutput(),
        );
        self::assertStringNotContainsString('<plugins>', (string) file_get_contents($this->dir . '/psalm.xml'));
    }

    public function testAnalysesWithTheConfigThatIsWritten(): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Other' => <<<'PHP'
            echo "noise";
            fwrite(STDOUT, "more noise");
            $init->psalm->set('findUnusedCode', false);
            $init->psalm->child('issueHandlers')->child('MixedAssignment', ['errorLevel' => 'info']);
            $init->note(basename($init->projectDir) . ' analyses ' . implode(',', $init->sourcePaths));
            PHP]);

        $output = $this->init([])->getOutput();

        // it is 2 if MixedAssignment counts
        self::assertSame(
            'Created psalm.xml with errorLevel 1 (picked from the issues found; 1 is the strictest, 8 the most lenient)
Changed by acme/Other:
    plugins: Acme\Other\Plugin
    psalm: findUnusedCode="false"
    issueHandlers: MixedAssignment errorLevel="info"
acme/Other: ' . basename($this->dir) . ' analyses src
Run Psalm again to analyze the project
',
            str_replace(PHP_EOL, "\n", $output),
        );
        $analysed = file_get_contents($this->dir . '/psalm.xml');
        self::assertStringContainsString('<MixedAssignment errorLevel="info" />', (string) $analysed);

        $this->init(['--force', '--error-level=1']);
        self::assertSame($analysed, file_get_contents($this->dir . '/psalm.xml'));
    }

    /**
     * Psalm and the plugin are installed in tools/psalm, and the project has no composer.json
     */
    public function testAPluginInstalledNextToPsalmMayKnowTheSource(): void
    {
        rename($this->dir . '/src', $this->dir . '/includes');
        $tools = $this->dir . '/tools/psalm';
        $this->installPlugins($tools . '/vendor', [
            'Known' => <<<'PHP'
                $init->psalm->child('projectFiles')->child('directory', ['name' => 'includes']);
                $init->note('source: ' . json_encode($init->sourcePaths));
                PHP,
            'Silent' => '',
        ]);
        $psalm = $this->installPsalm($tools . '/vendor');

        $output = $this->init(['--error-level=3'], $psalm)->getOutput();

        self::assertStringContainsString('acme/Known: source: []' . PHP_EOL, $output);
        self::assertStringNotContainsString('Silent', $output);
        self::assertStringContainsString(
            '    <projectFiles>
        <directory name="includes" />
        <ignoreFiles>
            ' . '
        </ignoreFiles>
    </projectFiles>
    <plugins>
        <pluginClass class="Acme\Known\Plugin" />
    </plugins>
',
            (string) file_get_contents($this->dir . '/psalm.xml'),
        );
    }

    /**
     * Copies what `psalm --init` needs, as Psalm finds its packages from the directory of its files
     *
     * @return string the command
     */
    private function installPsalm(string $vendor_dir): string
    {
        $root = dirname(__DIR__, 2);
        $files = new Filesystem();
        $files->mirror($root . '/src', $vendor_dir . '/vimeo/psalm/src');
        foreach (['psalm', 'config.xsd', 'composer.json'] as $file) {
            $files->copy($root . '/' . $file, $vendor_dir . '/vimeo/psalm/' . $file);
        }
        $files->copy(self::getVendorDir() . '/composer/InstalledVersions.php', $vendor_dir . '/composer/InstalledVersions.php');
        file_put_contents($vendor_dir . '/composer/installed.php', '<?php return ' . var_export([
            'root' => ['name' => '__root__', 'install_path' => dirname($vendor_dir)],
            'versions' => [],
        ], true) . ';');
        file_put_contents(
            $vendor_dir . '/autoload.php',
            str_replace('%vendor', var_export(self::getVendorDir(), true), <<<'PHP'
                <?php
                $vendor = %vendor;
                require $vendor . '/composer/ClassLoader.php';
                require __DIR__ . '/composer/InstalledVersions.php';
                $loader = new Composer\Autoload\ClassLoader(__DIR__);
                foreach (require $vendor . '/composer/autoload_psr4.php' as $prefix => $directories) {
                    $loader->setPsr4($prefix, $directories);
                }
                $loader->setPsr4('Psalm\\', __DIR__ . '/vimeo/psalm/src/Psalm');
                $loader->setPsr4('Acme\\', __DIR__ . '/acme');
                $loader->register();
                foreach (require $vendor . '/composer/autoload_files.php' as $file) {
                    if (!str_starts_with($file, dirname($vendor) . '/src/')) {
                        require_once $file;
                    }
                }
                return $loader;
                PHP),
        );

        return $vendor_dir . '/vimeo/psalm/psalm';
    }
}

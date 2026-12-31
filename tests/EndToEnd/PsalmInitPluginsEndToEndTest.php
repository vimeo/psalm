<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function json_encode;
use function mkdir;
use function rename;
use function str_replace;
use function var_export;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_EOL;

/**
 * Plugins that change the config `psalm --init` creates, or fail to
 */
final class PsalmInitPluginsEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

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
                        public function configureInit(\SimpleXMLElement $psalm, string $projectDir): void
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
     */
    private function init(array $arguments, ?string $psalm = null): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, $psalm ?? $this->psalm, '--init', '--no-cache', ...$arguments],
            $this->dir,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringNotContainsString('Uncaught', $process->getErrorOutput());

        return $process;
    }

    public function testAPluginChangesTheConfigAndTellsTheUser(): void
    {
        mkdir($this->dir . '/tests');
        $this->installPlugins($this->dir . '/vendor', ['Strict' => <<<'PHP'
            $psalm['strictBinaryOperands'] = 'false';
            $psalm->projectFiles->ignoreFiles->addChild('directory')['name'] = 'tests';
            $handlers = $psalm->issueHandlers ?? $psalm->addChild('issueHandlers');
            $handlers->addChild('ClassMustBeFinal')['errorLevel'] = 'info';
            echo "tests/ is not analyzed\n";
            PHP]);

        $output = str_replace(PHP_EOL, "\n", $this->init(['--error-level=3'])->getOutput());

        self::assertStringContainsString(
            "\ntests/ is not analyzed\nChanged by acme/Strict\nRun Psalm again to analyze the project\n",
            $output,
        );
        self::assertSame(
            '<?xml version="1.0"?>
<psalm
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    errorLevel="3"
    resolveFromConfigFile="true"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    findUnusedBaselineEntry="true"
    findUnusedCode="true"
    strictBinaryOperands="false"
>
    <projectFiles>
        <directory name="src" />
        <ignoreFiles>
            <directory name="vendor" />
            <directory name="tests" />
        </ignoreFiles>
    </projectFiles>
    <plugins>
        <pluginClass class="Acme\Strict\Plugin" />
    </plugins>
    <issueHandlers>
        <ClassMustBeFinal errorLevel="info" />
    </issueHandlers>
</psalm>
',
            file_get_contents($this->dir . '/psalm.xml'),
        );
    }

    public function testAnalysesWithTheConfigThatThePluginsChange(): void
    {
        mkdir($this->dir . '/tests');
        $this->installPlugins($this->dir . '/vendor', [
            'B' => 'echo "note of B\n"; $psalm["allConstantsGlobal"] = $psalm["findUnusedCode"];',
            'A' => <<<'PHP'
                $psalm['errorLevel'] = '01';
                $psalm->projectFiles->ignoreFiles->addChild('directory')['name'] = 'tests';
                $psalm['findUnusedCode'] = 'false';
                $psalm->addChild('issueHandlers')->addChild('MixedAssignment')->addAttribute('errorLevel', 'info');
                PHP,
        ]);

        $output = $this->init([])->getOutput();

        // it is 2 if MixedAssignment counts
        self::assertStringStartsWith(
            'Created psalm.xml with errorLevel 1 (picked from the issues found; 1 is the strictest, 8 the most lenient)
Changed by acme/A
note of B
Changed by acme/B
Checked: src
Ignored: vendor, tests
Plugins: acme/A, acme/B

The next run reports no errors.
It also has 1 info issue, which --show-info=true shows.
',
            str_replace(PHP_EOL, "\n", $output),
        );
        $contents = (string) file_get_contents($this->dir . '/psalm.xml');
        self::assertStringContainsString('    errorLevel="1"' . "\n", $contents);
        self::assertStringContainsString('allConstantsGlobal="false"', $contents);
        self::assertStringContainsString('<MixedAssignment errorLevel="info" />', $contents);
    }

    /**
     * addChild() on a section that the config doesn't have only warns, and the change is lost
     */
    public function testAPluginThatFailsChangesNothing(): void
    {
        $this->installPlugins($this->dir . '/vendor', [
            'Fails' => '$psalm["findUnusedCode"] = "false"; $psalm->issueHandlers->addChild("MixedAssignment");',
            'Other' => '$psalm["allConstantsGlobal"] = "true";',
        ]);

        $output = $this->init(['--error-level=3'])->getOutput();

        self::assertStringContainsString('Not changed by acme/Fails: PHP Error: SimpleXMLElement::addChild()', $output);
        self::assertStringContainsString(
            '    errorLevel="3"
    resolveFromConfigFile="true"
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
        <pluginClass class="Acme\Fails\Plugin" />
        <pluginClass class="Acme\Other\Plugin" />
    </plugins>
</psalm>
',
            (string) file_get_contents($this->dir . '/psalm.xml'),
        );
    }

    public function testARequiredPluginThatCannotBeLoadedIsLeftOut(): void
    {
        $this->installPlugins($this->dir . '/vendor', ['Old' => '} } throw new \LogicException("old API"); {{']);

        $output = $this->init([])->getOutput();

        self::assertStringContainsString('Could not load acme/Old: old API' . PHP_EOL, $output);
        self::assertStringNotContainsString('<plugins>', (string) file_get_contents($this->dir . '/psalm.xml'));
    }

    /**
     * Psalm and the plugins are installed in tools/psalm, and the project has no composer.json
     */
    public function testAPluginInstalledNextToPsalmMayKnowTheSource(): void
    {
        rename($this->dir . '/src', $this->dir . '/includes');
        $tools = $this->dir . '/tools/psalm';
        $this->installPlugins($tools . '/vendor', [
            'Known' => '$psalm->projectFiles->addChild("directory")->addAttribute("name", "includes");',
            'Silent' => '',
        ]);
        $psalm = $this->installPsalm($tools . '/vendor');

        $output = $this->init(['--error-level=3'], $psalm)->getOutput();

        self::assertStringContainsString('Changed by acme/Known' . PHP_EOL . 'Run Psalm again', $output);
        self::assertStringContainsString(
            '    <projectFiles>
        <ignoreFiles />
        <directory name="includes" />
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

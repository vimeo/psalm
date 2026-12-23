<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Composer\Autoload\ClassLoader;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Config;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Cli\Psalm;
use Psalm\Internal\Provider\Providers;
use Psalm\Plugin\Shepherd;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;

use function clearstatcache;
use function dirname;
use function file_put_contents;
use function filemtime;
use function getenv;
use function hash_file;
use function mkdir;
use function putenv;
use function realpath;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const FILE_APPEND;

final class PluginCacheDependenciesTest extends TestCase
{
    /** One directory for the class, a project directory under it for each test */
    private static string $root;

    private string $project_dir;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-plugin-cache-key-', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_dir = self::$root . DIRECTORY_SEPARATOR . uniqid('', true);
        $this->write('src/User.php', "<?php\nfinal class User {}\n");
    }

    public function testABrokenLinkNextToAPluginClassIsSkipped(): void
    {
        $this->write('plugin/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        if (!@symlink($this->project_dir . '/missing.php', $this->project_dir . '/plugin/Broken.php')) {
            $this->markTestSkipped('Symbolic links cannot be created here');
        }
        $config = $this->newConfig(['Acme\\' => 'plugin']);
        $config->addPluginClass('Acme\Plugin');

        $this->assertNotSame([], $config->getPluginCacheDependencies());
    }

    public function testAPluginClassAmongTheProjectFilesDependsOnlyOnItsFile(): void
    {
        $this->write('src/PsalmPlugin.php', "<?php\nnamespace App;\nfinal class PsalmPlugin {}\n");
        $this->write('vendor/composer/installed.json', '{"packages": []}');
        // the path of Composer's autoloader
        $config = $this->newConfig(['App\\' => 'vendor/composer/../../src']);
        $config->addPluginClass('App\PsalmPlugin');

        $before = $config->getPluginCacheDependencies();
        $this->change('src/User.php');
        $this->assertSame($before, $config->getPluginCacheDependencies());

        $this->change('src/PsalmPlugin.php');
        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testUnchangedPluginsKeepTheDependencies(): void
    {
        $this->write('plugin/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $this->write('plugin/Hooks/Visitor.php', "<?php\nnamespace Acme\\Hooks;\nfinal class Visitor {}\n");
        $this->write('file_plugin.php', "<?php\nfinal class FilePlugin {}\n");
        $config = $this->newConfig(['Acme\\' => 'plugin']);
        $config->addPluginClass('Acme\Plugin');
        $config->addPluginClass('Acme\Unknown');
        $config->addPluginPath($this->project_dir . '/file_plugin.php');

        $this->assertSame($config->getPluginCacheDependencies(), $config->getPluginCacheDependencies());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?string}>
     * @psalm-pure
     */
    public static function provideShepherdSettings(): iterable
    {
        yield '--shepherd' => [['shepherd' => false], null];
        yield '--shepherd=<endpoint>' => [['shepherd' => 'http://127.0.0.1:9/'], null];
        yield 'PSALM_SHEPHERD' => [[], 'http://127.0.0.1:9/'];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('provideShepherdSettings')]
    public function testShepherdReadsTheResultsWithoutBeingAPlugin(array $options, ?string $environment_variable): void
    {
        $config = $this->newConfig([]);

        $outer_environment_variable = getenv('PSALM_SHEPHERD');
        putenv($environment_variable === null ? 'PSALM_SHEPHERD' : 'PSALM_SHEPHERD=' . $environment_variable);
        try {
            Psalm::configureShepherd($config, $options);
        } finally {
            putenv(
                $outer_environment_variable === false
                    ? 'PSALM_SHEPHERD'
                    : 'PSALM_SHEPHERD=' . $outer_environment_variable,
            );
        }

        $this->assertSame([], $config->getPluginCacheDependencies());

        $config->initializePlugins(
            new ProjectAnalyzer($config, new Providers($this->file_provider, new FakeParserCacheProvider())),
        );

        $this->assertSame([Shepherd::class], $config->eventDispatcher->after_analysis);
    }

    public function testAChangedHookFileOfAPluginClassChangesTheDependencies(): void
    {
        $this->write('plugin/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $this->write('plugin/Hooks/Visitor.php', "<?php\nnamespace Acme\\Hooks;\nfinal class Visitor {}\n");
        $config = $this->newConfig(['Acme\\' => 'plugin']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->change('plugin/Hooks/Visitor.php');

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    #[TestWith(['scanner'])]
    #[TestWith(['checker'])]
    public function testAChangedCustomFileScannerOrCheckerChangesTheDependencies(string $attribute): void
    {
        $this->write('tools/Template.php', "<?php\nfinal class Template {}\n");
        $config = $this->newConfig(
            [],
            '',
            '<fileExtensions><extension name=".tpl" ' . $attribute . '="tools/Template.php"/></fileExtensions>',
        );

        $before = $config->getPluginCacheDependencies();
        $this->change('tools/Template.php');

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testACacheBelowThePluginDirectoryIsNotPartOfThePlugin(): void
    {
        $this->write('tools/Plugin.php', "<?php\nfinal class Plugin {}\n");
        $this->write('tools/cache-reader.php', "<?php\n");
        $config = $this->newConfig([], 'cacheDirectory="tools/cache"');
        $config->addPluginPath($this->project_dir . '/tools/Plugin.php');

        $before = $config->getPluginCacheDependencies();
        $this->write('tools/cache/1/file_cache/2/lock', '');
        $this->assertSame($before, $config->getPluginCacheDependencies());

        $this->change('tools/cache-reader.php');
        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAnUpdateOfTheComposerPackageOfAPluginClassChangesTheDependencies(): void
    {
        $this->write('vendor/composer/installed.json', '{"packages": []}');
        $this->write('vendor/acme/plugin/src/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $config = $this->newConfig(['Acme\\' => 'vendor/acme/plugin/src']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->write('vendor/composer/installed.json', '{"packages": [{"name": "acme/plugin", "version": "1.0.1"}]}');

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAReinstallWithTheSameContentsKeepsTheDependencies(): void
    {
        $this->write('vendor/composer/installed.json', '{"packages": []}');
        $this->write('vendor/acme/plugin/src/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $this->write('vendor/acme/plugin/src/Hooks/Visitor.php', "<?php\nnamespace Acme\\Hooks;\nfinal class Visitor {}\n");
        $this->write('file_plugin.php', "<?php\nfinal class FilePlugin {}\n");
        $config = $this->newConfig(['Acme\\' => 'vendor/acme/plugin/src']);
        $config->addPluginClass('Acme\Plugin');
        $config->addPluginPath($this->project_dir . '/file_plugin.php');

        $before = $config->getPluginCacheDependencies();
        // what composer install on a CI runner, or a fresh checkout, does
        $this->touchLater('vendor/composer/installed.json');
        $this->touchLater('vendor/acme/plugin/src/Plugin.php');
        $this->touchLater('vendor/acme/plugin/src/Hooks/Visitor.php');
        $this->touchLater('file_plugin.php');

        $this->assertSame($before, $config->getPluginCacheDependencies());
    }

    public function testAPluginClassAtTheRootOfTheProjectDependsOnlyOnItsFile(): void
    {
        $this->write('Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $config = $this->newConfig(['Acme\\' => '']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->change('src/User.php');
        $this->assertSame($before, $config->getPluginCacheDependencies());

        $this->change('Plugin.php');
        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAChangeThatKeepsTheModificationTimeChangesTheDependencies(): void
    {
        $this->write('plugin/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $this->write('plugin_file.php', "<?php\nfinal class FilePlugin {}\n");
        $config = $this->newConfig(['Acme\\' => 'plugin']);
        $config->addPluginClass('Acme\Plugin');
        $config->addPluginPath($this->project_dir . '/plugin_file.php');

        $before = $config->getPluginCacheDependencies();
        $this->change('plugin/Plugin.php');
        $after_class = $config->getPluginCacheDependencies();
        $this->change('plugin_file.php');

        $this->assertNotSame($before, $after_class);
        $this->assertNotSame($after_class, $config->getPluginCacheDependencies());
    }

    public function testAChangedHookFileOfAPluginFileChangesTheDependencies(): void
    {
        $this->write('tools/Deprecator.php', "<?php\nrequire_once __DIR__ . '/Deprecation.php';\n");
        $this->write('tools/Deprecation.php', "<?php\nfinal class Deprecation { const DEPRECATED = true; }\n");
        $config = $this->newConfig([]);
        $config->addPluginPath($this->project_dir . '/tools/Deprecator.php');

        $before = $config->getPluginCacheDependencies();
        $this->write('tools/Deprecation.php', "<?php\nfinal class Deprecation { const DEPRECATED = false; }\n");

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAPluginFileOutsideTheProjectDependsOnlyOnItsFile(): void
    {
        $outside = self::$root . DIRECTORY_SEPARATOR . uniqid('outside-', true);
        mkdir($outside);
        file_put_contents($outside . '/plugin.php', "<?php\nfinal class OutsidePlugin {}\n");
        file_put_contents($outside . '/other.php', "<?php\nfinal class Other {}\n");
        $config = $this->newConfig([]);
        $config->addPluginPath($outside . '/plugin.php');

        $before = $config->getPluginCacheDependencies();
        file_put_contents($outside . '/other.php', "<?php\nfinal class Other { const A = 1; }\n");

        $this->assertSame($before, $config->getPluginCacheDependencies());
        $this->assertCount(1, $before);
    }

    public function testAPluginClassComposerDoesNotMapDependsOnItsFile(): void
    {
        $file = dirname(__DIR__) . '/fixtures/UnmappedPlugin/UnmappedPlugin.php';
        require_once $file;
        $config = $this->newConfig([]);
        $config->addPluginClass('UnmappedPlugin');

        $this->assertContains(
            (string) realpath($file) . "\0" . (string) hash_file('xxh128', $file),
            $config->getPluginCacheDependencies(),
        );
    }

    /** @param array<string, string> $psr4 namespace prefix => directory relative to the project */
    private function newConfig(array $psr4, string $attributes = '', string $elements = ''): Config
    {
        $config = Config::loadFromXML(
            $this->project_dir,
            <<<XML
                <?xml version="1.0"?>
                <psalm $attributes>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
                    $elements
                </psalm>
                XML,
        );

        $loader = new ClassLoader();
        foreach ($psr4 as $prefix => $directory) {
            $loader->addPsr4($prefix, $this->project_dir . DIRECTORY_SEPARATOR . $directory);
        }
        $config->setComposerClassLoader([$loader]);

        return $config;
    }

    private function write(string $path, string $contents): void
    {
        $path = $this->project_dir . DIRECTORY_SEPARATOR . $path;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);
    }

    /** Other contents than the file had, with the modification time it had */
    private function change(string $path): void
    {
        $path = $this->project_dir . DIRECTORY_SEPARATOR . $path;
        $mtime = (int) filemtime($path);
        file_put_contents($path, "// changed\n", FILE_APPEND);
        touch($path, $mtime);
        clearstatcache();
    }

    /** A later mtime than the file had, whatever the resolution of the file system */
    private function touchLater(string $path): void
    {
        touch($this->project_dir . DIRECTORY_SEPARATOR . $path, time() + 10);
        clearstatcache();
    }
}

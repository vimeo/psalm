<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Composer\Autoload\ClassLoader;
use Override;
use Psalm\Config;
use Psalm\Tests\TestCase;

use function clearstatcache;
use function dirname;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;

final class PluginCacheDependenciesTest extends TestCase
{
    private string $project_dir;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-plugin-cache-key-', true);
        $this->write('src/User.php', "<?php\nfinal class User {}\n");
    }

    #[Override]
    public function tearDown(): void
    {
        Config::removeCacheDirectory($this->project_dir);

        parent::tearDown();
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

    public function testAChangedHookFileOfAPluginClassChangesTheDependencies(): void
    {
        $this->write('plugin/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $this->write('plugin/Hooks/Visitor.php', "<?php\nnamespace Acme\\Hooks;\nfinal class Visitor {}\n");
        $config = $this->newConfig(['Acme\\' => 'plugin']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->touchLater('plugin/Hooks/Visitor.php');

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAnUpdateOfTheComposerPackageOfAPluginClassChangesTheDependencies(): void
    {
        $this->write('vendor/composer/installed.json', '{"packages": []}');
        $this->write('vendor/acme/plugin/src/Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $config = $this->newConfig(['Acme\\' => 'vendor/acme/plugin/src']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->touchLater('vendor/composer/installed.json');

        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    public function testAPluginClassAtTheRootOfTheProjectDependsOnlyOnItsFile(): void
    {
        $this->write('Plugin.php', "<?php\nnamespace Acme;\nfinal class Plugin {}\n");
        $config = $this->newConfig(['Acme\\' => '']);
        $config->addPluginClass('Acme\Plugin');

        $before = $config->getPluginCacheDependencies();
        $this->touchLater('src/User.php');
        $this->assertSame($before, $config->getPluginCacheDependencies());

        $this->touchLater('Plugin.php');
        $this->assertNotSame($before, $config->getPluginCacheDependencies());
    }

    /** @param array<string, string> $psr4 namespace prefix => directory relative to the project */
    private function newConfig(array $psr4): Config
    {
        $config = Config::loadFromXML(
            $this->project_dir,
            <<<XML
                <?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                    </projectFiles>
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

    /** A later mtime than the file had, whatever the resolution of the file system */
    private function touchLater(string $path): void
    {
        touch($this->project_dir . DIRECTORY_SEPARATOR . $path, time() + 10);
        clearstatcache();
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Composer\Autoload\ClassLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psalm\Config;
use Psalm\Exception\ConfigException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ClassLikeStorageCacheProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\FileStorageCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\Progress;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Psalm\Tests\Config\Plugin\FailingInputsPlugin;
use Psalm\Tests\Config\Plugin\UnconstructiblePlugin;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;

use function class_exists;
use function dirname;

use const PHP_EOL;

final class PluginInputsTest extends TestCase
{
    public function testAPluginThatDeclaresNoInputsIsNotConstructed(): void
    {
        $inputs = self::newConfig('<pluginClass class="' . UnconstructiblePlugin::class . '"/>')->getPluginInputs();

        $this->assertSame([], $inputs->getCacheDependencies());
        $this->assertSame(['UnconstructiblePlugin'], $inputs->getNotModelled());
    }

    public function testTheInputsDependOnTheConfigOfThePlugin(): void
    {
        // enabled twice: both configs count
        $config = self::newConfig(
            '<pluginClass class="' . FactsPlugin::class . '"><input>one.txt</input></pluginClass>'
                . '<pluginClass class="' . FactsPlugin::class . '"><input>two.txt</input></pluginClass>',
        );
        $inputs = $config->getPluginInputs();

        $this->assertSame('FactsPlugin', $inputs->getOwner(dirname(__DIR__, 2) . '/one.txt'));
        $this->assertSame('FactsPlugin', $inputs->getOwner(dirname(__DIR__, 2) . '/two.txt'));
        $this->assertNull($inputs->getOwner(dirname(__DIR__, 2) . '/three.txt'));
        // asked once
        $this->assertSame($inputs, $config->getPluginInputs());
    }

    public function testAPluginFileIsNotModelled(): void
    {
        $config = self::newConfig('<pluginClass class="' . FactsPlugin::class . '"/>');
        $config->addPluginPath('examples/plugins/InternalChecker.php');

        $this->assertSame(['examples/plugins/InternalChecker.php'], $config->getPluginInputs()->getNotModelled());
    }

    public function testAFailureToDeclareInputsNamesThePlugin(): void
    {
        $config = self::newConfig('<pluginClass class="' . FailingInputsPlugin::class . '"/>');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Failed to get the inputs of plugin ' . FailingInputsPlugin::class);

        $this->loadPlugins($config);
    }

    public function testACacheInMemoryAsksForNoInputs(): void
    {
        $config = self::newConfig('<pluginClass class="' . FailingInputsPlugin::class . '"/>');

        new FileStorageCacheProvider($config, '', CacheMode::Memory);
        new ClassLikeStorageCacheProvider($config, '', CacheMode::Memory);
        new FileReferenceCacheProvider($config, '', CacheMode::Memory);

        $this->expectException(ConfigException::class);
        $config->getPluginInputs();
    }

    public function testDebugOutputShowsAPluginThatWasLoadedForItsInputs(): void
    {
        $messages = '';
        $progress = $this->createStub(Progress::class);
        $progress->method('debug')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages .= $message;
        });

        $this->loadPlugins(self::newConfig(FactsPlugin::DECLARATION), $progress);

        $this->assertStringContainsString('Loaded plugin ' . FactsPlugin::class . PHP_EOL, $messages);
    }

    public function testAPluginCanDeclareTheClassOfALaterPlugin(): void
    {
        $this->loadPlugins(self::newConfigWithLatePlugin('LatePlugin'));

        $this->assertTrue(class_exists('LatePlugin', false));
    }

    // the class must not be declared yet
    #[RunInSeparateProcess]
    public function testAPluginThatDeclaresInputsCannotBeDeclaredByAnotherPlugin(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Failed to get the inputs of plugin LateInputsPlugin: an autoloader must find');

        $this->loadPlugins(self::newConfigWithLatePlugin('LateInputsPlugin'));
    }

    #[DataProvider('provideBrokenPlugins')]
    public function testAPluginClassThatCannotBeLoadedFailsWithItsReason(string $class, bool $is_of_project): void
    {
        $config = self::newConfig('<pluginClass class="' . $class . '"/>');
        $loader = new ClassLoader();
        $loader->addClassMap([$class => dirname(__DIR__) . '/fixtures/BrokenPlugin/' . $class . '.php']);
        if ($is_of_project) {
            $config->setComposerClassLoader([$loader]);
        } else {
            $loader->register();
        }

        try {
            $this->assertSame([$class], $config->getPluginInputs()->getNotModelled());
            $this->loadPlugins($config);
            $this->fail('Expected a ConfigException');
        } catch (ConfigException $e) {
            $this->assertSame('Failed to load plugin ' . $class, $e->getMessage());
            $this->assertSame('An extension is missing', $e->getPrevious()?->getMessage());
        } finally {
            $loader->unregister();
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function provideBrokenPlugins(): iterable
    {
        yield 'found by the autoloader of the project' => ['BrokenPlugin', true];
        // PHP cannot include its file twice
        yield 'found by another autoloader' => ['BrokenPluginWithFunction', false];
    }

    private static function newConfigWithLatePlugin(string $class): Config
    {
        $config = self::newConfig('<pluginClass class="LatePluginLoader"/><pluginClass class="' . $class . '"/>');
        $loader = new ClassLoader();
        $loader->addClassMap(['LatePluginLoader' => dirname(__DIR__) . '/fixtures/LatePlugin/LatePluginLoader.php']);
        $config->setComposerClassLoader([$loader]);

        return $config;
    }

    private static function newConfig(string $plugins): Config
    {
        return Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?><psalm loadLibraryPlugins="false"><plugins>' . $plugins . '</plugins></psalm>',
        );
    }

    /** Loads the plugins, as a run without caches does */
    private function loadPlugins(Config $config, ?Progress $progress = null): void
    {
        new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
            progress: $progress,
        );
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use InvalidArgumentException;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Override;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\PluginManager\ComposerLock;
use Psalm\Internal\PluginManager\ConfigFile;
use Psalm\Internal\PluginManager\PluginList;
use Psalm\Internal\RuntimeCaches;

#[Group('PluginManager')]
final class PluginListTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private ConfigFile&MockInterface $config_file;

    private MockInterface $config;

    private ComposerLock&MockInterface $composer_lock;

    #[Override]
    public function setUp(): void
    {
        RuntimeCaches::clearAll();

        $this->config = Mockery::mock(Config::class);
        $this->config->shouldReceive('getPluginClasses')->withNoArgs()->andReturns([])->byDefault();

        $this->config_file = Mockery::mock(ConfigFile::class);
        $this->config_file->shouldReceive('getConfig')->withNoArgs()->andReturns($this->config)->byDefault();

        $this->composer_lock = Mockery::mock(ComposerLock::class);
        $this->composer_lock->shouldReceive('getPlugins')->withNoArgs()->andReturns([])->byDefault();
    }

    #[Test]
    public function pluginsPresentInConfigAreEnabled(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => 'a\b\c', 'config' => null],
            ['class' => 'c\d\e', 'config' => null],
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame([
            'a\b\c' => null,
            'c\d\e' => null,
        ], $plugin_list->getEnabled());
    }

    #[Test]
    public function pluginsPresentInPackageLockOnlyAreAvailable(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => 'a\b\c', 'config' => null],
        ]);

        $this->composer_lock->shouldReceive('getPlugins')->once()->withNoArgs()->andReturns([
            'vendor/package' => 'a\b\c',
            'another-vendor/another-package' => 'c\d\e',
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame([
            'c\d\e' => 'another-vendor/another-package',
        ], $plugin_list->getAvailable());
    }

    #[Test]
    public function pluginsPresentInPackageLockAndConfigHavePluginPackageName(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => 'a\b\c', 'config' => null],
        ]);

        $this->composer_lock->shouldReceive('getPlugins')->once()->withNoArgs()->andReturns([
            'vendor/package' => 'a\b\c',
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame([
            'a\b\c' => 'vendor/package',
        ], $plugin_list->getEnabled());
    }

    #[Test]
    public function pluginsPresentInPackageLockAndConfigAreTheSameHoweverTheirClassIsWritten(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => '\A\b\c', 'config' => null],
        ]);

        $this->composer_lock->shouldReceive('getPlugins')->once()->withNoArgs()->andReturns([
            'vendor/package' => 'a\b\c',
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame(['\A\b\c' => 'vendor/package'], $plugin_list->getEnabled());
        $this->assertSame([], $plugin_list->getAvailable());
    }

    #[Test]
    public function canFindPluginClassByClassName(): void
    {
        $plugin_list = new PluginList($this->config_file, $this->composer_lock);
        $this->assertSame('a\b\c', $plugin_list->resolvePluginClass('a\b\c'));
    }

    #[Test]
    public function canFindPluginClassByPackageName(): void
    {
        $this->composer_lock->shouldReceive('getPlugins')->once()->withNoArgs()->andReturns([
            'vendor/package' => 'a\b\c',
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);
        $this->assertSame('a\b\c', $plugin_list->resolvePluginClass('vendor/package'));
    }

    #[Test]
    public function canShowAvailablePluginsWithoutAConfigFile(): void
    {
        $this->composer_lock->shouldReceive('getPlugins')->once()->withNoArgs()->andReturns([
            'vendor/package' => 'a\b\c',
            'another-vendor/another-package' => 'c\d\e',
        ]);
        $plugin_list = new PluginList(null, $this->composer_lock);

        $this->assertSame([
            'a\b\c' => 'vendor/package',
            'c\d\e' => 'another-vendor/another-package',
        ], $plugin_list->getAvailable());
    }

    #[Test]
    public function enabledPackageIsEnabled(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => 'a\b\c', 'config' => null],
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertTrue($plugin_list->isEnabled('a\b\c'));
    }

    #[Test]
    public function enabledPackageIsEnabledHoweverItsClassIsWritten(): void
    {
        $this->config->shouldReceive('getPluginClasses')->once()->withNoArgs()->andReturns([
            ['class' => 'A\B\C', 'config' => null],
        ]);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertTrue($plugin_list->isEnabled('\A\B\C'));
        $this->assertTrue($plugin_list->isEnabled('a\b\c'));
        $this->assertFalse($plugin_list->isEnabled('A\B'));
    }

    #[Test]
    public function errorsOutWhenTryingToResolveUnknownPlugin(): void
    {
        $plugin_list = new PluginList($this->config_file, $this->composer_lock);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/unknown plugin/i');
        $plugin_list->resolvePluginClass('vendor/package');
    }

    #[Test]
    public function pluginsAreEnabledInConfigFile(): void
    {
        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->config_file->shouldReceive('addPlugin')->once()->with('a\b\c');

        $plugin_list->enable('a\b\c');
    }

    #[Test]
    public function pluginsAreDisabledInConfigFile(): void
    {
        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->config_file->shouldReceive('removePlugin')->once()->with('a\b\c');

        $plugin_list->disable('a\b\c');
    }

    #[Test]
    public function disableTellsWhetherThePluginIsStillEnabled(): void
    {
        $listed = ['class' => 'a\b\c', 'config' => null];
        $enabled_by_library = ['class' => 'c\d\e', 'config' => null];
        $this->config->shouldReceive('getPluginClasses')->withNoArgs()->andReturns(
            [$listed, $enabled_by_library],
            [$enabled_by_library],
        );
        $this->config_file->shouldReceive('removePlugin');

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertTrue($plugin_list->isEnabled('a\b\c'));
        $this->assertFalse($plugin_list->disable('a\b\c'));
        $this->assertTrue($plugin_list->disable('c\d\e'));
    }

    #[Test]
    public function enabledPluginIsListedAfterwards(): void
    {
        $this->config->shouldReceive('getPluginClasses')->withNoArgs()->andReturns(
            [],
            [['class' => 'a\b\c', 'config' => null]],
        );
        $this->config_file->shouldReceive('addPlugin');

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame([], $plugin_list->getEnabled());
        $plugin_list->enable('a\b\c');
        $this->assertSame(['a\b\c' => null], $plugin_list->getEnabled());
    }

    #[Test]
    public function readsAConfigWithoutPluginsOnce(): void
    {
        $this->config_file->shouldReceive('getConfig')->once()->withNoArgs()->andReturns($this->config);

        $plugin_list = new PluginList($this->config_file, $this->composer_lock);

        $this->assertSame([], $plugin_list->getEnabled());
        $this->assertSame([], $plugin_list->getAvailable());
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Psalm\Config;
use Psalm\Exception\ConfigException;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Psalm\Tests\Config\Plugin\FailingInputsPlugin;
use Psalm\Tests\Config\Plugin\UnconstructiblePlugin;
use Psalm\Tests\TestCase;

use function dirname;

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
        $inputs = self::newConfig(
            '<pluginClass class="' . FactsPlugin::class . '"><input>one.txt</input></pluginClass>',
        )->getPluginInputs();

        $this->assertSame('FactsPlugin', $inputs->getOwner(dirname(__DIR__, 2) . '/one.txt'));
        $this->assertNull($inputs->getOwner(dirname(__DIR__, 2) . '/two.txt'));
    }

    public function testAFailureToDeclareInputsNamesThePlugin(): void
    {
        $config = self::newConfig('<pluginClass class="' . FailingInputsPlugin::class . '"/>');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Failed to get the inputs of plugin ' . FailingInputsPlugin::class);

        $config->getPluginInputs();
    }

    private static function newConfig(string $plugins): Config
    {
        return Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?><psalm loadLibraryPlugins="false"><plugins>' . $plugins . '</plugins></psalm>',
        );
    }
}

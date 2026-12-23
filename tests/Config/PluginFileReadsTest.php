<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Psalm\Config;
use Psalm\Exception\ConfigException;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Psalm\Tests\Config\Plugin\FailingFileReadsPlugin;
use Psalm\Tests\TestCase;

use function dirname;

final class PluginFileReadsTest extends TestCase
{
    public function testTheAnswerDependsOnTheConfigOfThePlugin(): void
    {
        $reads = self::newConfig(
            '<pluginClass class="' . FactsPlugin::class . '"><input>one.txt</input></pluginClass>',
        )->getPluginFileReads();

        $this->assertSame('FactsPlugin', $reads->getOwner(dirname(__DIR__, 2) . '/one.txt'));
        $this->assertNull($reads->getOwner(dirname(__DIR__, 2) . '/two.txt'));
    }

    public function testAFailureToAnswerNamesThePlugin(): void
    {
        $config = self::newConfig('<pluginClass class="' . FailingFileReadsPlugin::class . '"/>');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Failed to get the file reads of plugin ' . FailingFileReadsPlugin::class);

        $config->getPluginFileReads();
    }

    private static function newConfig(string $plugins): Config
    {
        return Config::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?><psalm loadLibraryPlugins="false"><plugins>' . $plugins . '</plugins></psalm>',
        );
    }
}

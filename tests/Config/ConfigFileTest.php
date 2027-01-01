<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Psalm\Config;
use Psalm\Exception\ConfigException;
use Psalm\Internal\PluginManager\ConfigFile;
use Psalm\Tests\DeferredAnalyzerTestCase;

use function array_any;
use function assert;
use function file_get_contents;
use function file_put_contents;
use function getcwd;
use function sprintf;
use function strlen;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;

use const PHP_EOL;

#[Group('PluginManager')]
final class ConfigFileTest extends DeferredAnalyzerTestCase
{
    private string $file_path;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        // hack to isolate Psalm from PHPUnit cli arguments
        global $argv;
        $argv = [];
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $temp_name = tempnam(sys_get_temp_dir(), 'psalm-test-config');
        assert($temp_name !== false);
        $this->file_path = $temp_name;
    }

    #[Override]
    public function tearDown(): void
    {
        @unlink($this->file_path);
        parent::tearDown();
    }

    #[Test]
    public function canCreateConfigObject(): void
    {
        file_put_contents($this->file_path, trim('
            <?xml version="1.0"?>
            <psalm></psalm>
        '));

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $this->assertInstanceOf(Config::class, $config_file->getConfig());
    }

    #[Test]
    public function addCanAddPluginClassToExistingPluginsNode(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0" encoding="UTF-8"?>
            <psalm
                name="bar"
            >
                <plugins></plugins>
            </psalm>' . PHP_EOL,
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertTrue(static::compareContentWithTemplateAndTrailingLineEnding(
            '<?xml version="1.0" encoding="UTF-8"?>
            <psalm
                name="bar"
            >
                <plugins>
                    <pluginClass class="a\b\c"/>
                </plugins>
            </psalm>',
            $file_contents,
        ));
    }

    #[Test]
    public function addPutsANewPluginsNodeOnLinesOfItsOwn(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm
    errorLevel="1"
    xmlns="https://getpsalm.org/schema/config"
>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');
        $config_file->addPlugin('d\e\f');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm
    errorLevel="1"
    xmlns="https://getpsalm.org/schema/config"
>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins>
        <pluginClass class="a\b\c"/>
        <pluginClass class="d\e\f"/>
    </plugins>
</psalm>
',
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function addIndentsAsTheConfigDoes(): void
    {
        file_put_contents(
            $this->file_path,
            "<?xml version=\"1.0\"?>\n<psalm>\n\t<plugins>\n\t\t<pluginClass class=\"a\\b\\c\"/>\n\t</plugins>\n</psalm>\n",
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('d\e\f');

        $this->assertSame(
            "<?xml version=\"1.0\"?>\n<psalm>\n\t<plugins>\n\t\t<pluginClass class=\"a\\b\\c\"/>\n"
                . "\t\t<pluginClass class=\"d\\e\\f\"/>\n\t</plugins>\n</psalm>\n",
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function addKeepsTheFormattingOfTheRest(): void
    {
        $config = "<?xml version=\"1.0\"?>\r\n<!-- <psalm> is the root -->\r\n<psalm\r\n    name='a>b'\r\n>\r\n"
            . "    <projectFiles>\r\n        <directory name=\"src\" /> <!-- &amp; --><file name='a.php'></file>\r\n"
            . "    </projectFiles>\r\n%s</psalm>\r\n";
        file_put_contents($this->file_path, sprintf($config, ''));

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');

        $this->assertSame(
            sprintf($config, "    <plugins>\r\n        <pluginClass class=\"a\\b\\c\" />\r\n    </plugins>\r\n"),
            file_get_contents($this->file_path),
        );

        $config_file->removePlugin('a\b\c');

        $this->assertSame(sprintf($config, ''), file_get_contents($this->file_path));
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideConfigsWithoutAPlugin(): iterable
    {
        yield 'an empty root' => [
            '<psalm/>',
            '<psalm><plugins><pluginClass class="a\b\c"/></plugins></psalm>',
        ];
        yield 'an empty list' => [
            "<psalm>\n  <plugins/>\n</psalm>",
            "<psalm>\n  <plugins>\n    <pluginClass class=\"a\\b\\c\"/>\n  </plugins>\n</psalm>",
        ];
        yield 'a list with only spaces' => [
            "<psalm>\n  <plugins> </plugins>\n</psalm>",
            "<psalm>\n  <plugins>\n    <pluginClass class=\"a\\b\\c\"/>\n  </plugins>\n</psalm>",
        ];
        yield 'a list with only a comment' => [
            "<psalm>\n  <plugins>\n    <!-- <pluginClass class=\"a\\b\\c\"/> -->\n  </plugins>\n</psalm>",
            "<psalm>\n  <plugins>\n    <!-- <pluginClass class=\"a\\b\\c\"/> -->\n    <pluginClass class=\"a\\b\\c\"/>\n"
                . "  </plugins>\n</psalm>",
        ];
        yield 'a list in a comment' => [
            "<psalm>\n  <projectFiles/>\n  <!-- <plugins></plugins> -->\n</psalm>",
            "<psalm>\n  <projectFiles/>\n  <!-- <plugins></plugins> -->\n  <plugins>\n"
                . "    <pluginClass class=\"a\\b\\c\"/>\n  </plugins>\n</psalm>",
        ];
        yield 'another line ending at the end of the file' => [
            "<psalm>\n  <projectFiles/>\n</psalm>\r",
            "<psalm>\n  <projectFiles/>\n  <plugins>\n    <pluginClass class=\"a\\b\\c\"/>\n  </plugins>\n</psalm>\r",
        ];
        yield 'an element of that name in the options of a plugin' => [
            "<psalm>\n  <plugins>\n    <pluginClass class=\"x\">\n      <plugins/>\n    </pluginClass>\n  </plugins>\n</psalm>",
            "<psalm>\n  <plugins>\n    <pluginClass class=\"x\">\n      <plugins/>\n    </pluginClass>\n"
                . "    <pluginClass class=\"a\\b\\c\"/>\n  </plugins>\n</psalm>",
        ];
        yield 'a document type' => [
            "<!DOCTYPE psalm [\n<!ENTITY a \"<psalm>\">\n]>\n<psalm></psalm>",
            "<!DOCTYPE psalm [\n<!ENTITY a \"<psalm>\">\n]>\n<psalm><plugins><pluginClass class=\"a\\b\\c\"/></plugins></psalm>",
        ];
    }

    #[DataProvider('provideConfigsWithoutAPlugin')]
    public function testAddFindsThePlugins(string $config, string $expected): void
    {
        file_put_contents($this->file_path, $config . "\n");

        (new ConfigFile((string)getcwd(), $this->file_path))->addPlugin('a\b\c');

        $this->assertSame($expected . "\n", file_get_contents($this->file_path));
    }

    #[Test]
    public function addKeepsTheConfigLoadable(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm>
    <plugins>
        <pluginClass class="a\b\c"/>
    </plugins>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('d\e\f');

        $this->assertSame(
            [['class' => 'a\b\c', 'config' => null], ['class' => 'd\e\f', 'config' => null]],
            $config_file->getConfig()->getPluginClasses(),
        );
    }

    #[Test]
    public function addCanCreateMissingPluginsNode(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
            <psalm></psalm>' . PHP_EOL,
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertTrue(static::compareContentWithTemplateAndTrailingLineEnding(
            '<?xml version="1.0"?>
            <psalm><plugins><pluginClass class="a\b\c"/></plugins></psalm>',
            $file_contents,
        ));
    }

    #[Test]
    public function removeDoesNothingWhenThereIsNoPluginsNode(): void
    {
        $noPlugins = '<?xml version="1.0"?>
            <psalm></psalm>' . PHP_EOL;

        file_put_contents($this->file_path, $noPlugins);

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertSame(
            $noPlugins,
            $file_contents,
        );
    }

    #[Test]
    public function removeKillsEmptyPluginsNode(): void
    {
        $noPlugins = '<?xml version="1.0" encoding="UTF-8"?>
            <psalm/>' . PHP_EOL;

        $emptyPlugins = trim('
            <?xml version="1.0"?>
            <psalm><plugins></plugins></psalm>
        ');

        file_put_contents($this->file_path, $emptyPlugins);

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertXmlStringEqualsXmlString(
            $noPlugins,
            $file_contents,
        );
    }

    #[Test]
    public function removeKillsSpecifiedPlugin(): void
    {
        $noPlugins = trim('
            <?xml version="1.0"?>
            <psalm/>
        ');

        $abcEnabled = trim('
            <?xml version="1.0"?>
            <psalm><plugins><pluginClass class="a\b\c"/></plugins></psalm>
        ');

        file_put_contents($this->file_path, $abcEnabled);

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertXmlStringEqualsXmlString(
            $noPlugins,
            $file_contents,
        );
    }

    #[Test]
    public function removeLeavesNoEmptyLineBehind(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins>
        <pluginClass class="a\b\c"/>
        <pluginClass class="d\e\f"/>
    </plugins>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins>
        <pluginClass class="d\e\f"/>
    </plugins>
</psalm>
',
            file_get_contents($this->file_path),
        );

        $config_file->removePlugin('d\e\f');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
</psalm>
',
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function removeKeepsThePluginsGivenByFileName(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm>
    <plugins>
        <plugin filename="plugin.php"/>
        <pluginClass class="a\b\c"/>
    </plugins>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm>
    <plugins>
        <plugin filename="plugin.php"/>
    </plugins>
</psalm>
',
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function removeKillsEveryEntryOfThePluginHoweverItIsWritten(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm>
    <plugins>
        <pluginClass class="A\B\C"/>
        <pluginClass class="d\e\f"/>
        <pluginClass class="\a\b\c"/>
        <pluginClass class="a\b\c"/>
    </plugins>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm>
    <plugins>
        <pluginClass class="d\e\f"/>
    </plugins>
</psalm>
',
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function removeKeepsTheOptionsOfOtherPlugins(): void
    {
        $config = '<?xml version="1.0"?>
<psalm>
    <plugins>
        <pluginClass class="d\e\f">
            <pluginClass class="a\b\c"/>
        </pluginClass>%s
    </plugins>
</psalm>
';
        file_put_contents($this->file_path, sprintf($config, '
        <pluginClass class="a\b\c">
            <option value="1"/>
        </pluginClass>'));

        (new ConfigFile((string)getcwd(), $this->file_path))->removePlugin('a\b\c');

        $this->assertSame(sprintf($config, ''), file_get_contents($this->file_path));
    }

    #[Test]
    public function addAndRemoveGiveBackTheConfig(): void
    {
        $config = '<?xml version="1.0"?>
<!-- the config of the project -->
<psalm errorLevel="1">
  <projectFiles>
    <directory name="app"/>
  </projectFiles>
</psalm>
';
        file_put_contents($this->file_path, $config);

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');
        $config_file->addPlugin('d\e\f');
        $config_file->removePlugin('a\b\c');
        $config_file->removePlugin('d\e\f');

        $this->assertSame($config, file_get_contents($this->file_path));
    }

    #[Test]
    public function addIndentsInAnEmptyPluginsNode(): void
    {
        file_put_contents(
            $this->file_path,
            '<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins></plugins>
</psalm>
',
        );

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->addPlugin('a\b\c');

        $this->assertSame(
            '<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="app"/>
    </projectFiles>
    <plugins>
        <pluginClass class="a\b\c"/>
    </plugins>
</psalm>
',
            file_get_contents($this->file_path),
        );
    }

    #[Test]
    public function removeKillsSpecifiedPluginWithOneRemaining(): void
    {
        $noPlugins = trim('
            <?xml version="1.0"?>
            <psalm>
                <plugins>
                    <pluginClass class="d\e\f"/>
                </plugins>
            </psalm>
        ');

        $abcEnabled = trim('
            <?xml version="1.0"?>
            <psalm>
                <plugins>
                    <pluginClass class="a\b\c"/>
                    <pluginClass class="d\e\f"/>
                </plugins>
            </psalm>
        ');

        file_put_contents($this->file_path, $abcEnabled);

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config_file->removePlugin('a\b\c');
        $file_contents = file_get_contents($this->file_path);
        assert($file_contents !== false);

        $this->assertXmlStringEqualsXmlString(
            $noPlugins,
            $file_contents,
        );
    }

    public function testEnableExtensions(): void
    {
        file_put_contents($this->file_path, trim('
            <?xml version="1.0"?>
            <psalm>
                <enableExtensions>
                    <extension name="mysqli"/>
                    <extension name="pdo"/>
                </enableExtensions>
            </psalm>
        '));

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config = $config_file->getConfig();

        $this->assertTrue($config->php_extensions["mysqli"]);
        $this->assertTrue($config->php_extensions["pdo"]);
    }

    public function testDisableExtensions(): void
    {
        file_put_contents($this->file_path, trim('
            <?xml version="1.0"?>
            <psalm xmlns="https://getpsalm.org/schema/config">
                <enableExtensions>
                    <extension name="mysqli"/>
                    <extension name="pdo"/>
                </enableExtensions>
                <disableExtensions>
                    <extension name="mysqli"/>
                    <extension name="pdo"/>
                </disableExtensions>
            </psalm>
        '));

        $config_file = new ConfigFile((string)getcwd(), $this->file_path);
        $config = $config_file->getConfig();

        // the stub of an extension is loaded when the code uses it: disableExtensions is deprecated and ignored
        $this->assertTrue($config->php_extensions["mysqli"]);
        $this->assertTrue($config->php_extensions["pdo"]);
        $this->assertCount(1, $config->config_issues);
        $this->assertStringContainsString(
            'Element "disableExtensions" is deprecated',
            $config->config_issues[0]->message,
        );
    }

    #[DataProvider('providerDeprecatedElement')]
    public function testPositionOfADeprecatedElement(string $before_name, string $name, string $after_name): void
    {
        $before_name = '<?xml version="1.0"?>
            <psalm xmlns="https://getpsalm.org/schema/config" xmlns:p="https://getpsalm.org/schema/config">
            ' . $before_name;
        file_put_contents($this->file_path, $before_name . $name . $after_name . '</psalm>');

        $config = (new ConfigFile((string) getcwd(), $this->file_path))->getConfig();

        $this->assertCount(1, $config->config_issues);
        $location = $config->config_issues[0]->code_location;
        $this->assertSame(strlen($before_name), $location->raw_file_start);
        $this->assertSame(strlen($before_name . $name) - 1, $location->raw_file_end);
    }

    /**
     * @return array<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerDeprecatedElement(): array
    {
        $name = 'disableExtensions';
        $extension = '<extension name="pdo"/>';

        return [
            'startTagOnOneLine' => ['<', $name, ">\n$extension\n</$name>"],
            'startTagOnTwoLines' => ['<', $name, "\n>\n$extension\n</$name>"],
            'startTagOnTwoLinesWithTheEndTag' => ['<', $name, "\n>$extension</$name>"],
            'startTagInACommentBefore' => ["<!-- <$name> --><", $name, ">$extension</$name>"],
            'startTagInACommentAfter' => ['<', $name, ">$extension</$name><!-- <$name> -->"],
            'prefixedName' => ['<', "p:$name", "><p:extension name=\"pdo\"/></p:$name>"],
        ];
    }

    public function testInvalidExtension(): void
    {
        $this->expectException(ConfigException::class);

        file_put_contents($this->file_path, trim('
            <?xml version="1.0"?>
            <psalm>
                <enableExtensions>
                    <extension name="NotARealExtension"/>
                </enableExtensions>
            </psalm>
        '));

        (new ConfigFile((string)getcwd(), $this->file_path))->getConfig();
    }

    /**
     * @psalm-pure
     */
    protected static function compareContentWithTemplateAndTrailingLineEnding(string $expected_template, string $contents): bool
    {
        return array_any(
            [PHP_EOL, "\n", "\r", "\r\n"],
            static fn(string $eol): bool => $contents === ($expected_template . $eol),
        );
    }
}

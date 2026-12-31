<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Exception\ConfigException;
use Psalm\Internal\ConfigEditor;
use Psalm\Internal\Init\ConfigChange;

use function file_get_contents;
use function file_put_contents;
use function implode;
use function str_split;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ConfigEditorTest extends TestCase
{
    private string $path = '';

    #[Override]
    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'psalm-test-config');
    }

    #[Override]
    protected function tearDown(): void
    {
        unlink($this->path);
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function provideAttributesTheFileCannotHold(): iterable
    {
        yield 'a character of another encoding' => [
            '<?xml version="1.0" encoding="ISO-8859-1"?><psalm></psalm>',
            'é.xml',
        ];
        yield 'bytes that are not UTF-8' => ['<psalm></psalm>', "\xe9.xml"];
        yield 'a line ending, which XML reads as a space' => ['<psalm></psalm>', "a\nb.xml"];
    }

    #[DataProvider('provideAttributesTheFileCannotHold')]
    public function testAnAttributeTheFileCannotHoldIsNotWritten(string $contents, string $value): void
    {
        file_put_contents($this->path, $contents);
        $editor = ConfigEditor::open($this->path);

        try {
            $editor->setAttribute('errorBaseline', $value);
            self::fail('Expected an exception');
        } catch (ConfigException $e) {
            self::assertSame('Cannot write errorBaseline to ' . $this->path, $e->getMessage());
        }

        $editor->save();
        self::assertSame($contents, file_get_contents($this->path));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideContentsThatAreNotXml(): iterable
    {
        yield 'nothing' => [''];
        yield 'an element without its end' => ['<psalm><plugins></psalm>'];
    }

    #[DataProvider('provideContentsThatAreNotXml')]
    public function testAFileThatIsNotXmlIsNotEdited(string $contents): void
    {
        file_put_contents($this->path, $contents);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot edit ' . $this->path . ', which is not valid XML');

        ConfigEditor::open($this->path);
    }

    public function testAFileWhoseEncodingHidesTheTagsIsNotEdited(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-16"?><psalm errorLevel="1"><projectFiles/></psalm>';
        file_put_contents($this->path, "\xff\xfe" . implode("\0", str_split($xml)) . "\0");
        $editor = ConfigEditor::open($this->path);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('Cannot edit ' . $this->path . ' in its encoding');

        $editor->addPlugin('a\b\c');
    }

    /**
     * @return iterable<string, array{string, list<ConfigChange>, string}>
     * @psalm-pure
     */
    public static function provideChanges(): iterable
    {
        $directory = static fn(string $name): array => ['directory', ['name' => $name], ''];
        $files = ['projectFiles', [], ''];
        $ignored = ['ignoreFiles', [], ''];

        yield 'an element after the last one of its name' => [
            "<psalm>\n\t<projectFiles>\n\t\t<directory name=\"a\"/>\n\t\t<file name=\"b\"/>\n\t</projectFiles>\n</psalm>\n",
            [new ConfigChange([$files, $directory('c')])],
            "<psalm>\n\t<projectFiles>\n\t\t<directory name=\"a\"/>\n\t\t<directory name=\"c\" />\n"
                . "\t\t<file name=\"b\"/>\n\t</projectFiles>\n</psalm>\n",
        ];
        yield 'an element before what is ignored' => [
            "<psalm>\r\n  <projectFiles>\r\n    <ignoreFiles/>\r\n  </projectFiles>\r\n</psalm>\r\n",
            [new ConfigChange([$files, $directory('a')])],
            "<psalm>\r\n  <projectFiles>\r\n    <directory name=\"a\" />\r\n    <ignoreFiles/>\r\n"
                . "  </projectFiles>\r\n</psalm>\r\n",
        ];
        yield 'an element in one that is empty' => [
            "<psalm>\r\n  <projectFiles>\r\n    <ignoreFiles/>\r\n  </projectFiles>\r\n</psalm>\r\n",
            [new ConfigChange([$files, $ignored, $directory('a')], [], 'see the docs')],
            "<psalm>\r\n  <projectFiles>\r\n    <ignoreFiles>\r\n      <!-- see the docs -->\r\n"
                . "      <directory name=\"a\" />\r\n    </ignoreFiles>\r\n  </projectFiles>\r\n</psalm>\r\n",
        ];
        yield 'an element and its parents' => [
            "<psalm>\n    <projectFiles/>\n</psalm>\n",
            [new ConfigChange([
                ['issueHandlers', [], ''],
                ['MissingFile', [], ''],
                ['errorLevel', ['type' => 'info'], ''],
                ['file', ['name' => 'R&D "x".php'], ''],
            ])],
            "<psalm>\n    <projectFiles/>\n    <issueHandlers>\n        <MissingFile>\n"
                . "            <errorLevel type=\"info\">\n"
                . "                <file name=\"R&amp;D &quot;x&quot;.php\" />\n"
                . "            </errorLevel>\n        </MissingFile>\n    </issueHandlers>\n</psalm>\n",
        ];
        yield 'an element in a config on one line' => [
            '<psalm><projectFiles><directory name="a"/><ignoreFiles/></projectFiles></psalm>',
            [new ConfigChange([$files, $directory('b')]), new ConfigChange([$files, $ignored, $directory('c')])],
            '<psalm><projectFiles><directory name="a"/><directory name="b" />'
                . '<ignoreFiles><directory name="c" /></ignoreFiles></projectFiles></psalm>',
        ];
        yield 'attributes of an element that is there' => [
            "<psalm>\n  <globals>\n    <var name='a' type='A'/>\n    <var name='b' type='B'/>\n  </globals>\n</psalm>",
            [new ConfigChange([['globals', [], ''], ['var', ['name' => 'b'], '']], ['type' => 'C', 'x' => 'y'])],
            "<psalm>\n  <globals>\n    <var name='a' type='A'/>\n    <var name='b' type='C' x=\"y\"/>\n"
                . "  </globals>\n</psalm>",
        ];
        yield 'attributes of the root' => [
            "<psalm\n    a=\"1\"\n    b = \"2\"\n    c=\"3\"\n>\n</psalm>",
            [new ConfigChange([], ['b' => null]), new ConfigChange([], ['d' => '4']), new ConfigChange([], ['e' => null])],
            "<psalm\n    a=\"1\"\n    c=\"3\"\n    d=\"4\"\n>\n</psalm>",
        ];
        yield 'an element is removed' => [
            "<psalm>\n  <projectFiles>\n    <directory name=\"a\"/>\n    <directory name=\"b\"/>\n"
                . "  </projectFiles>\n</psalm>",
            [
                new ConfigChange([$files, $directory('a')], removed: true),
                new ConfigChange([$files, $directory('c')], removed: true),
                new ConfigChange([['stubs', [], '']], removed: true),
            ],
            "<psalm>\n  <projectFiles>\n    <directory name=\"b\"/>\n  </projectFiles>\n</psalm>",
        ];
        yield 'elements with a text' => [
            "<psalm>\n  <a>\n    <b>1 &amp; 2</b>\n  </a>\n</psalm>",
            [
                new ConfigChange([['a', [], ''], ['b', [], '1 & 2']]),
                new ConfigChange([['a', [], ''], ['b', [], '<3>']]),
            ],
            "<psalm>\n  <a>\n    <b>1 &amp; 2</b>\n    <b>&lt;3&gt;</b>\n  </a>\n</psalm>",
        ];
        $options = [['plugins', [], ''], ['pluginClass', ['class' => 'A'], '']];
        yield 'an option that is there is added again' => [
            "<psalm>\n  <plugins>\n    <pluginClass class=\"A\">\n      <a><b/></a>\n      <c/>\n    </pluginClass>\n"
                . "  </plugins>\n</psalm>",
            [
                new ConfigChange([...$options, ['a', [], '']], ['d' => '1'], is_added: true, children: [
                    new ConfigChange([...$options, ['a', [], ''], ['b', [], '']]),
                    new ConfigChange([...$options, ['a', [], ''], ['b', [], '']], is_added: true),
                ]),
            ],
            "<psalm>\n  <plugins>\n    <pluginClass class=\"A\">\n      <a><b/></a>\n      <a d=\"1\">\n        <b />\n"
                . "        <b />\n      </a>\n      <c/>\n    </pluginClass>\n  </plugins>\n</psalm>",
        ];
        yield 'what is there' => [
            "<psalm a=\"1\">\n  <plugins><pluginClass class=\"A\\B\"/></plugins>\n</psalm>",
            [
                new ConfigChange([], ['a' => '1']),
                new ConfigChange([['plugins', [], ''], ['pluginClass', ['class' => 'A\B'], '']]),
            ],
            "<psalm a=\"1\">\n  <plugins><pluginClass class=\"A\\B\"/></plugins>\n</psalm>",
        ];
    }

    /**
     * @param list<ConfigChange> $changes
     */
    #[DataProvider('provideChanges')]
    public function testAppliesChanges(string $contents, array $changes, string $expected): void
    {
        $editor = ConfigEditor::edit('psalm.xml', $contents);
        foreach ($changes as $change) {
            $editor->apply($change);
        }

        self::assertSame($expected, $editor->getContents());
    }
}

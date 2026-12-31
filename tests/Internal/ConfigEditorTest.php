<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Exception\ConfigException;
use Psalm\Internal\ConfigEditor;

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
}

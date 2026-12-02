<?php

declare(strict_types=1);

namespace Psalm\Tests\Mcp;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Mcp\FileStates;

use function clearstatcache;
use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function time;
use function touch;
use function unlink;

use const PHP_OS_FAMILY;

final class FileStatesTest extends TestCase
{
    private string $file_path;

    #[Override]
    protected function setUp(): void
    {
        $this->file_path = (string) tempnam(sys_get_temp_dir(), 'psalm_file_states');
    }

    #[Override]
    protected function tearDown(): void
    {
        unlink($this->file_path);
    }

    public function testAFileWrittenAgainWithItsSizeAndModificationTimeChanged(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('filectime() gives the creation time on Windows');
        }

        $states = new FileStates();
        $mtime = time() - 60;

        $this->write('foo', $mtime);
        $this->assertTrue($states->record($this->file_path));

        $this->write('bar', $mtime);
        $this->assertTrue($states->record($this->file_path));
    }

    public function testAFileWrittenAgainWithItsContentsDidNotChange(): void
    {
        $states = new FileStates();

        $this->write('foo', time() - 60);
        $this->assertTrue($states->record($this->file_path));
        $this->assertFalse($states->record($this->file_path));

        $this->write('foo', time());
        $this->assertFalse($states->record($this->file_path));
    }

    private function write(string $contents, int $mtime): void
    {
        file_put_contents($this->file_path, $contents);
        touch($this->file_path, $mtime);
        clearstatcache();
    }
}

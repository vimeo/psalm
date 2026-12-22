<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Composer;
use Psalm\Internal\Overlay\ProjectState;
use Psalm\Internal\Overlay\ReferenceIndex;
use Symfony\Component\Filesystem\Filesystem;

use function file_put_contents;
use function filemtime;
use function realpath;
use function sys_get_temp_dir;
use function time;
use function touch;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class ProjectStateTest extends TestCase
{
    private string $dir;

    #[Override]
    public function setUp(): void
    {
        $dir = sys_get_temp_dir() . '/PsalmProjectState_' . uniqid();
        (new Filesystem())->dumpFile($dir . '/A.php', '<?php // a');
        $this->dir = (string) realpath($dir);
    }

    #[Override]
    public function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testAnEditRightAfterTheStateWasTakenIsAChange(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'A.php';
        $config = $this->loadConfig();
        $state = $this->takeState($config);
        $this->assertNull($state->getChange([$file => $file], $config));

        // the same size and times: only the contents tell
        $mtime = (int) filemtime($file);
        file_put_contents($file, '<?php // b');
        touch($file, $mtime);

        $this->assertSame($file . ' changed', $state->getChange([$file => $file], $config));
    }

    public function testCreatedAndDeletedFilesAreChanges(): void
    {
        $a = $this->dir . DIRECTORY_SEPARATOR . 'A.php';
        $b = $this->dir . DIRECTORY_SEPARATOR . 'B.php';
        $lock = Composer::getLockFilePath($this->dir);
        $config = $this->loadConfig();
        $state = $this->takeState($config);

        $this->assertSame($b . ' is new', $state->getChange([$a => $a, $b => $b], $config));
        $this->assertSame($a . ' is not a project file any more', $state->getChange([], $config));

        file_put_contents($lock, '{}');
        $this->assertSame($lock . ' changed', $state->getChange([$a => $a], $config));
        unlink($lock);
        $this->assertNull($state->getChange([$a => $a], $config));

        unlink($a);
        $this->assertSame($a . ' changed', $state->getChange([], $config));
    }

    private function loadConfig(): Config
    {
        return Config::loadFromXML(
            $this->dir,
            '<?xml version="1.0"?><psalm><projectFiles><file name="A.php" /></projectFiles></psalm>',
        );
    }

    private function takeState(Config $config): ProjectState
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'A.php';
        $verified_at = time();
        $index = new ReferenceIndex([], [], ReferenceIndex::stampFiles([$file]), [$file], []);

        return ProjectState::take(
            $config,
            $index,
            [$file => $file],
            $verified_at,
            [Composer::getLockFilePath($this->dir) => null],
        );
    }
}

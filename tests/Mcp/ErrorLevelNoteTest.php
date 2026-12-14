<?php

declare(strict_types=1);

namespace Psalm\Tests\Mcp;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Mcp\ErrorLevelNote;

use function file_put_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class ErrorLevelNoteTest extends TestCase
{
    public function testLevelOneNeedsNoNote(): void
    {
        $this->assertSame('', ErrorLevelNote::create(1, 0));
    }

    public function testTheInfoIssuesAreBugsToFixUpToLevelOne(): void
    {
        $note = ErrorLevelNote::create(4, 3);

        $this->assertStringContainsString('errorLevel is 4', $note);
        $this->assertStringContainsString('the 3 INFO issues are bugs', $note);
        $this->assertStringContainsString('until errorLevel is 1', $note);
    }

    public function testWithoutInfoIssuesTheStricterLevelsAreStillToDo(): void
    {
        $note = ErrorLevelNote::create(3, 0);

        $this->assertStringContainsString('the stricter levels report more issues', $note);
        $this->assertStringContainsString('lower errorLevel by one', $note);
    }

    public function testTheLevelIsReadFromTheConfig(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'psalm-config-');
        try {
            file_put_contents($path, '<?xml version="1.0"?>' . "\n" . '<psalm' . "\n" . '    errorLevel="5"'
                . "\n" . '><issueHandlers><MixedAssignment errorLevel="info"/></issueHandlers></psalm>');
            $this->assertSame(5, ErrorLevelNote::readLevel($path));

            // the attribute of an issue handler is no level
            file_put_contents($path, '<psalm><issueHandlers><X errorLevel="3"/></issueHandlers></psalm>');
            $this->assertSame(2, ErrorLevelNote::readLevel($path));
        } finally {
            unlink($path);
        }

        $this->assertSame(2, ErrorLevelNote::readLevel(null));
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Mcp;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Mcp\ErrorLevelNote;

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
}

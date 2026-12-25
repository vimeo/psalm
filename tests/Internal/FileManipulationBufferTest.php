<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Psalm\FileManipulation;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Tests\TestCase;

use function array_values;

final class FileManipulationBufferTest extends TestCase
{
    public function testRestoringTheEditsKeepsTheVetoesOfTheDroppedAnalysis(): void
    {
        $vetoed = new FileManipulation(1, 2, 'vetoed');
        $kept = new FileManipulation(3, 4, 'kept');

        FileManipulationBuffer::add('a.php', [$vetoed, $kept]);
        $edits = FileManipulationBuffer::getEdits();

        FileManipulationBuffer::add('a.php', [new FileManipulation(5, 6, 'dropped')]);
        FileManipulationBuffer::add('b.php', [new FileManipulation(5, 6, 'dropped')]);
        FileManipulationBuffer::veto('a.php', $vetoed);
        FileManipulationBuffer::restoreEdits($edits);

        $this->assertSame([$kept], array_values(FileManipulationBuffer::getManipulationsForFile('a.php')));
        $this->assertSame([], FileManipulationBuffer::getManipulationsForFile('b.php'));
    }
}

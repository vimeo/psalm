<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Cli\ProjectBootstrap;
use Psalm\Internal\Cli\ProjectBootstrapException;

use function file_put_contents;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class ProjectBootstrapTest extends TestCase
{
    public function testAMissingBaselineThrowsWhatToDo(): void
    {
        $missing = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-missing-baseline-', true) . '.xml';

        $this->expectException(ProjectBootstrapException::class);
        $this->expectExceptionMessage(
            'Could not read the baseline: ' . $missing . ' does not exist or is not readable. '
                . 'Create it with --set-baseline=' . $missing,
        );

        ProjectBootstrap::readBaselineFile($missing);
    }

    public function testABaselineThatIsADirectoryThrowsWhatToDo(): void
    {
        $this->expectException(ProjectBootstrapException::class);
        $this->expectExceptionMessage(
            'Could not read the baseline: ' . __DIR__ . ' does not exist or is not readable. '
                . 'Fix it, or create it again with --set-baseline=' . __DIR__,
        );

        ProjectBootstrap::readBaselineFile(__DIR__);
    }

    public function testABaselineThatIsNotValidXmlThrowsWhatToDo(): void
    {
        $invalid = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-invalid-baseline-', true) . '.xml';
        file_put_contents($invalid, "<files>\n<<<<<<< HEAD\n</files>\n");

        try {
            ProjectBootstrap::readBaselineFile($invalid);
            $this->fail('A baseline that is not valid XML should not be read');
        } catch (ProjectBootstrapException $exception) {
            $this->assertStringStartsWith(
                'Could not read the baseline: ' . $invalid . ' is not valid XML: ',
                $exception->getMessage(),
            );
            $this->assertStringEndsWith(
                ' on line 2. Fix it, or create it again with --set-baseline=' . $invalid,
                $exception->getMessage(),
            );
        } finally {
            unlink($invalid);
        }
    }
}

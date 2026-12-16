<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\TestCase;

final class PluginReadingIssuesTest extends TestCase
{
    use PsalmRunnerTrait;

    public function testAPluginReadsTheIssuesAndTheirTaintTraceWithoutInternalIssues(): void
    {
        $output = $this->runPsalm(['--no-cache'], __DIR__ . '/../fixtures/PluginReadingIssues')['STDOUT'];

        $this->assertStringContainsString('No errors found!', $output);
    }
}

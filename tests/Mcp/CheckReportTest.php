<?php

declare(strict_types=1);

namespace Psalm\Tests\Mcp;

use JsonException;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Mcp\CheckReport;
use Psalm\Internal\Mcp\TaintReport;
use Psalm\Internal\Mcp\ToolError;

use function json_encode;
use function preg_match;
use function str_repeat;
use function strlen;
use function strpos;
use function substr_count;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;

final class CheckReportTest extends TestCase
{
    private const PATH = '/tmp/report.json';

    public function testOnlyThePathsOfReportsAreReportPaths(): void
    {
        $dir = sys_get_temp_dir();

        $this->assertTrue(CheckReport::isReportPath($dir . '/psalm-mcp-0123456789abcdef/check-1.json'));
        foreach ([
            '/psalm-mcp-0123456789abcdef/check-1.php',
            '/psalm-mcp-0123456789abcdef/../check-1.json',
            '/psalm-mcp-0123456789abcdef/sub/check-1.json',
            '/other/check-1.json',
            "/psalm-mcp-0123456789abcdef/check-1.json\n",
        ] as $path) {
            $this->assertFalse(CheckReport::isReportPath($dir . $path), $path);
        }
        $this->assertFalse(CheckReport::isReportPath('/etc/psalm-mcp-0123456789abcdef/check-1.json'));
    }

    public function testAShortOutputIsReturnedAsItIs(): void
    {
        $output = str_repeat('x', CheckReport::MAX_LENGTH);

        $this->assertSame($output, CheckReport::create($output, 'not read', [], self::PATH));
    }

    public function testALongOutputBecomesCountsAndTheFirstIssues(): void
    {
        $issues = [];
        for ($i = 1; $i <= 500; $i++) {
            $issues[] = self::issue('MixedAssignment', 'src/A.php', $i, str_repeat('m', 200));
        }
        $issues[] = self::issue('InvalidReturnType', 'src/B.php', 3, 'invalid');
        $issues[] = ['severity' => 'info'] + self::issue('UnusedVariable', 'src/A.php', 1, 'unused');
        // last in the report, and by file
        $issues[] = ['is_security' => true] + self::issue('TaintedSql', 'src/Z.php', 9, 'tainted');

        $report = self::create($issues);

        $this->assertLessThanOrEqual(CheckReport::MAX_LENGTH + 500, strlen($report));
        $this->assertStringStartsWith("503 issues\nBy type: MixedAssignment 500, ", $report);
        $this->assertStringContainsString('By file: src/A.php 501, ', $report);
        $this->assertLessThan(
            strpos($report, 'ERROR: MixedAssignment - src/A.php:1:5 - '),
            strpos($report, 'SECURITY: TaintedSql - src/Z.php:9:5 - tainted'),
        );
        $this->assertMatchesRegularExpression(
            '/Showing (\d+) of 503: (\d+) issues NOT shown\./',
            $report,
        );
        $this->assertStringNotContainsString('INFO: ', $report);
        $this->assertStringContainsString(self::PATH, $report);
    }

    public function testEveryIssueIsShownOrCounted(): void
    {
        $issues = [];
        for ($i = 1; $i <= 700; $i++) {
            $issues[] = self::issue('MixedAssignment', 'src/A.php', $i, str_repeat('m', 200));
        }

        $report = self::create($issues);

        $this->assertSame(1, preg_match('/Showing (\d+) of 700: (\d+) issues/', $report, $matches));
        $this->assertSame(700, (int) $matches[1] + (int) $matches[2]);
        $this->assertSame((int) $matches[1], substr_count($report, 'ERROR: MixedAssignment'));
    }

    public function testOnlyTheIssuesOfTheTypesAreReported(): void
    {
        $report = CheckReport::create('short', json_encode([
            self::issue('MixedAssignment', 'src/A.php', 1, 'one'),
            self::issue('InvalidReturnType', 'src/A.php', 2, 'two'),
        ], JSON_THROW_ON_ERROR), ['InvalidReturnType'], self::PATH);

        $this->assertStringStartsWith("1 issue of type InvalidReturnType\n", $report);
        $this->assertStringContainsString('ERROR: InvalidReturnType - src/A.php:2:5 - two', $report);
        $this->assertStringNotContainsString('MixedAssignment', $report);
        $this->assertStringNotContainsString('NOT shown', $report);
    }

    public function testNoIssueOfTheTypes(): void
    {
        $this->assertSame(
            "0 issues of type InvalidReturnType\nAll the issues, with their taint traces: " . self::PATH,
            CheckReport::create('short', '[]', ['InvalidReturnType'], self::PATH),
        );
    }

    public function testAnInvalidReportIsAToolError(): void
    {
        $this->expectException(ToolError::class);

        CheckReport::create('short', '{', ['InvalidReturnType'], self::PATH);
    }

    public function testAnInvalidReportKeepsTheJsonError(): void
    {
        try {
            CheckReport::create('short', '{', ['InvalidReturnType'], self::PATH);
            $this->fail('Expected a ToolError');
        } catch (ToolError $e) {
            $this->assertInstanceOf(JsonException::class, $e->getPrevious());
        }
    }

    public function testAnInvalidTaintReportKeepsTheJsonError(): void
    {
        try {
            TaintReport::create('{', null, null, []);
            $this->fail('Expected a ToolError');
        } catch (ToolError $e) {
            $this->assertInstanceOf(JsonException::class, $e->getPrevious());
        }
    }

    /**
     * @param list<array<string, mixed>> $issues
     * @psalm-pure
     */
    private static function create(array $issues): string
    {
        return CheckReport::create(
            str_repeat('x', CheckReport::MAX_LENGTH + 1),
            json_encode($issues, JSON_THROW_ON_ERROR),
            [],
            self::PATH,
        );
    }

    /**
     * @return array<string, mixed>
     * @psalm-pure
     */
    private static function issue(string $type, string $file, int $line, string $message): array
    {
        return [
            'severity' => 'error',
            'type' => $type,
            'file_name' => $file,
            'line_from' => $line,
            'column_from' => 5,
            'message' => $message,
            'snippet' => '    $a = 1;',
            'is_security' => false,
        ];
    }
}

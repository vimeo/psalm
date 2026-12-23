<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Cli\ProjectBootstrap;
use Psalm\Internal\Cli\ProjectBootstrapException;
use Psalm\Internal\CliUtils;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\VoidProgress;
use Psalm\Report\ReportOptions;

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

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideUnusedCodeSettings')]
    public function testTheConfigAndTheOptionsSayWhichUnusedCodeIsReported(
        string $attributes,
        array $args,
        ?string $find_unused_code,
        bool $find_unused_variables,
    ): void {
        $config = Config::loadFromXML(
            __DIR__,
            '<?xml version="1.0"?><psalm ' . $attributes . '><projectFiles><directory name="." /></projectFiles></psalm>',
        );
        $config->setIncludeCollector(new IncludeCollector());

        $codebase = ProjectBootstrap::createProjectAnalyzer(
            CliUtils::getOptions($args, [], ['find-dead-code::', 'find-unused-code::', 'find-unused-variables']),
            $config,
            new Providers(new FileProvider()),
            new ReportOptions(),
            [],
            1,
            1,
            new VoidProgress(),
            null,
            false,
        )->getCodebase();

        $this->assertSame($find_unused_code, $codebase->find_unused_code);
        $this->assertSame($find_unused_variables, $codebase->find_unused_variables);
        $this->assertSame($find_unused_code !== null || $find_unused_variables, $codebase->collect_references);
    }

    /**
     * @return iterable<string, array{string, list<string>, ?string, bool}>
     * @psalm-pure
     */
    public static function provideUnusedCodeSettings(): iterable
    {
        $without_variables = 'findUnusedVariablesAndParams="false"';

        yield 'nothing set' => ['', [], 'auto', true];
        yield 'nothing set, errorLevel="3"' => ['errorLevel="3"', [], 'auto', true];
        yield 'code' => ['findUnusedCode="true"', [], 'auto', true];
        yield 'no code' => ['findUnusedCode="false"', [], null, false];
        yield 'no code, errorLevel="1"' => ['findUnusedCode="false" errorLevel="1"', [], null, false];
        yield 'variables only' => ['findUnusedCode="false" findUnusedVariablesAndParams="true"', [], null, true];
        yield 'no variables' => [$without_variables, [], 'auto', false];
        yield 'no variables, errorLevel="1"' => [$without_variables . ' errorLevel="1"', [], 'auto', false];
        yield 'code without variables' => ['findUnusedCode="true" ' . $without_variables, [], 'auto', false];
        yield 'no variables, --find-unused-variables' => [
            $without_variables,
            ['--find-unused-variables'],
            'auto',
            true,
        ];
        yield 'no variables, --find-unused-code' => [$without_variables, ['--find-unused-code'], 'auto', true];
        yield 'no variables, --find-unused-code=always' => [
            $without_variables,
            ['--find-unused-code=always'],
            'always',
            true,
        ];
        yield 'no variables, --find-dead-code' => [$without_variables, ['--find-dead-code'], 'auto', true];
        yield 'no code, --find-unused-code' => ['findUnusedCode="false"', ['--find-unused-code'], 'auto', true];
        yield 'no code, --find-unused-variables' => [
            'findUnusedCode="false"',
            ['--find-unused-variables'],
            null,
            true,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use InvalidArgumentException;
use Psalm\Config;
use Psalm\ErrorBaseline;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Overlay\IssueDiff;
use Psalm\Internal\Overlay\SkippedPasses;
use Psalm\Internal\Overlay\Strategy;
use Psalm\Internal\Provider\FileProvider;
use Psalm\Internal\VersionUtils;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

use function array_values;
use function define;
use function defined;
use function end;
use function file_get_contents;
use function file_put_contents;
use function in_array;
use function is_a;
use function json_decode;
use function preg_match_all;
use function realpath;
use function str_replace;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * Compares the answers of `psalm --overlay` with the truth: what a real run of the project with the mutant written
 * to disk reports that a real run without it does not.
 *
 * Every run works in one scratch copy of the project, so that all see the same absolute paths.
 *
 * IssueDiff makes the difference of the real runs too, so a mistake of its own does not show here: compare the issues
 * with a list written by hand, or look at `rests_on_message`.
 *
 * An issue is new when the run with the mutant has it more often, comparing file, type and message, and the baseline
 * only sets its severity. A mutant that rewrites the code of a baselined issue introduces nothing by that definition,
 * although a real run reports the issue, as the entry quotes the code. So the real runs ignore the baseline, and the
 * comparison applies it.
 *
 * @psalm-import-type IssueArray from IssueDiff
 * @psalm-type OracleResult = array{
 *     agrees: bool,
 *     error: array{kind: string, message: string}|null,
 *     exit_code: int|null,
 *     strategy: string|null,
 *     analyzed_files: list<string>,
 *     new_issues: list<IssueArray>,
 *     missing: list<IssueArray>,
 *     unexpected: list<IssueArray>,
 *     skipped: list<IssueArray>,
 *     rests_on_message: list<IssueArray>,
 * }
 */
final class OverlayOracle
{
    private const PSALM = __DIR__ . '/../../psalm';

    /** Seconds */
    private const PROCESS_TIMEOUT = 1_800;

    /** The scratch copy */
    public readonly string $project;

    private readonly string $scratch;

    private readonly string $config_path;

    private readonly Filesystem $filesystem;

    /** @var list<IssueArray>|null */
    private ?array $base_issues = null;

    /**
     * @param string $source the directory Psalm runs in
     * @param string|null $config a file in it, relative to it or absolute; null for the one Psalm finds
     */
    public function __construct(string $source, ?string $config = null)
    {
        $directory = realpath($source);
        if ($directory === false) {
            throw new InvalidArgumentException('There is no project in ' . $source);
        }

        $config_path = $config === null
            ? Config::locateConfigFile($directory)
            : Path::makeAbsolute($config, $directory);
        if ($config_path === null || !Path::isBasePath($directory, $config_path)) {
            throw new InvalidArgumentException('The config must be in the project, as every run uses a copy of it');
        }

        $this->filesystem = new Filesystem();
        $this->scratch = Path::join((string) realpath(sys_get_temp_dir()), uniqid('psalm-overlay-oracle-'));
        $this->filesystem->mirror($directory, $this->scratch . '/project');
        $this->project = (string) realpath($this->scratch . '/project');
        $this->config_path = Path::join($this->project, Path::makeRelative($config_path, $directory));
    }

    public function remove(): void
    {
        $this->filesystem->remove($this->scratch);
    }

    public function record(): void
    {
        $this->runToTheEnd(['--record-references']);
    }

    /**
     * `missing` and `unexpected` are what only the truth and only the answer have, `skipped` what only the truth has
     * because the answer says that it does not run the pass reporting it. `rests_on_message` are the new errors of a
     * type their file does not have more often with the mutant: only the message tells them from an issue that was
     * there before.
     *
     * An `error` is no answer, which is not a wrong one: nothing is compared.
     *
     * @param string $path relative to the project
     * @param string $mutant its other contents
     * @return OracleResult
     */
    public function check(string $path, string $mutant): array
    {
        $replacement = $this->scratch . '/mutant';
        file_put_contents($replacement, $mutant);
        $process = $this->run(['--overlay=' . $path . '=' . $replacement, '--output-format=json']);
        $exit_code = $process->getExitCode();

        // a fresh process prints its own strategy, before the process that started it
        preg_match_all('/^\{"strategy":"([^"]+)"/m', $process->getErrorOutput(), $matches);
        $strategies = $matches[1];
        $strategy = end($strategies);

        /** @var array{
         *     error?: array{kind: string, message: string},
         *     new_issues?: list<IssueArray>,
         *     analyzed_files?: list<string>,
         *     not_checked?: list<string>,
         * }|null $answer
         */
        $answer = json_decode($process->getOutput(), true);
        $result = [
            'agrees' => false,
            'error' => null,
            'exit_code' => $exit_code,
            'strategy' => $strategy === false ? null : $strategy,
            'analyzed_files' => $answer['analyzed_files'] ?? [],
            'new_issues' => $answer['new_issues'] ?? [],
            'missing' => [],
            'unexpected' => [],
            'skipped' => [],
            'rests_on_message' => [],
        ];

        if ($exit_code === 255 || !isset($answer['new_issues'], $answer['not_checked'])) {
            $result['error'] = $answer['error']
                ?? ['kind' => 'no_answer', 'message' => trim($process->getErrorOutput() . $process->getOutput())];

            return $result;
        }

        $this->base_issues ??= $this->analyze();
        $file = (string) realpath($this->project . '/' . $path);
        $original = (string) file_get_contents($file);
        try {
            file_put_contents($file, $mutant);
            $mutant_issues = $this->analyze();
        } finally {
            file_put_contents($file, $original);
        }

        if (!defined('PSALM_VERSION')) {
            define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        }
        $config = Config::loadFromXMLFile($this->config_path, $this->project);
        $truth = IssueDiff::getNewIssues(
            $this->base_issues,
            $mutant_issues,
            [$file => [$original, $mutant]],
            $this->readBaseline($config),
            $config,
        );

        foreach (self::subtract($truth, $answer['new_issues']) as $issue) {
            $result[self::isSkipped($issue['type'], $answer['not_checked']) ? 'skipped' : 'missing'][] = $issue;
        }
        $result['unexpected'] = self::subtract($answer['new_issues'], $truth);

        $expected_exit_code = 0;
        foreach ($answer['new_issues'] as $issue) {
            if ($issue['severity'] === IssueData::SEVERITY_ERROR) {
                $expected_exit_code = 2;
                if (self::countAlike($issue, $mutant_issues) <= self::countAlike($issue, $this->base_issues)) {
                    $result['rests_on_message'][] = $issue;
                }
            }
        }

        $result['agrees'] = !$result['missing'] && !$result['unexpected'] && $exit_code === $expected_exit_code;

        return $result;
    }

    /**
     * @param IssueArray $issue
     * @psalm-pure
     */
    public static function describe(array $issue): string
    {
        return ($issue['severity'] === IssueData::SEVERITY_ERROR ? '' : $issue['severity'] . ' ')
            . $issue['type'] . ' ' . str_replace('\\', '/', $issue['file_name']) . ':' . $issue['line_from'];
    }

    /** @return list<IssueArray> */
    private function analyze(): array
    {
        // the answer lists the issues of the level info too
        $process = $this->runToTheEnd([
            '--no-cache',
            '--ignore-baseline',
            '--show-info=true',
            '--output-format=json',
        ]);

        /** @var list<IssueArray> */
        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, array<string, array{o: int, s: list<string>}>> */
    private function readBaseline(Config $config): array
    {
        if ($config->error_baseline === null) {
            return [];
        }

        $directory = $config->resolve_from_config_file ? $config->base_dir : $this->project;

        return ErrorBaseline::read(new FileProvider(), Path::makeAbsolute($config->error_baseline, $directory));
    }

    /** @param list<string> $arguments */
    private function runToTheEnd(array $arguments): Process
    {
        $process = $this->run($arguments);
        if (!in_array($process->getExitCode(), [0, 2], true)) {
            throw new RuntimeException(
                $process->getCommandLine() . ' failed: ' . $process->getErrorOutput() . $process->getOutput(),
            );
        }

        return $process;
    }

    /** @param list<string> $arguments */
    private function run(array $arguments): Process
    {
        $process = new Process(
            // with assertions, as CI runs Psalm
            [PHP_BINARY, '-d', 'zend.assertions=1', self::PSALM, '-c', $this->config_path, '--no-progress',
                '--threads=1', ...$arguments],
            $this->project,
            ['XDG_CACHE_HOME' => $this->scratch . '/cache', Strategy::DEBUG_ENV => '1'],
            null,
            self::PROCESS_TIMEOUT,
        );
        $process->run();

        return $process;
    }

    /**
     * @param list<IssueArray> $issues
     * @param list<IssueArray> $others
     * @return list<IssueArray> the issues that are not among the others, each of which takes one away
     * @psalm-pure
     */
    private static function subtract(array $issues, array $others): array
    {
        foreach ($issues as $i => $issue) {
            foreach ($others as $j => $other) {
                if ($issue === $other) {
                    unset($issues[$i], $others[$j]);
                    break;
                }
            }
        }

        return array_values($issues);
    }

    /**
     * @param list<string> $not_checked
     * @psalm-pure
     */
    private static function isSkipped(string $type, array $not_checked): bool
    {
        foreach ($not_checked as $pass) {
            foreach (SkippedPasses::ISSUES[$pass] ?? [] as $issue_class) {
                if (is_a('Psalm\\Issue\\' . $type, $issue_class, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param IssueArray $issue
     * @param list<IssueArray> $issues
     * @return int how many of the issues have the file and the type of the issue
     * @psalm-pure
     */
    private static function countAlike(array $issue, array $issues): int
    {
        $count = 0;
        foreach ($issues as $other) {
            if ($other['file_name'] === $issue['file_name'] && $other['type'] === $issue['type']) {
                $count++;
            }
        }

        return $count;
    }
}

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

use function array_filter;
use function array_is_list;
use function array_search;
use function array_values;
use function count;
use function define;
use function defined;
use function file_get_contents;
use function in_array;
use function is_a;
use function is_array;
use function json_decode;
use function preg_match;
use function realpath;
use function str_replace;
use function str_starts_with;
use function trim;

use const PHP_BINARY;

/**
 * Compares the answers of `psalm --overlay` with the truth: what a real run of the project with the mutant written
 * to disk reports that a real run without it does not.
 *
 * Every run works in the project directory, so that all see the same absolute paths. Mutants are written into it, and
 * the recording into its cache: give it a copy.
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
 *     exit_code: int,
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

    /** The absolute path */
    public readonly string $project;

    private readonly string $config_path;

    private readonly Config $config;

    /** @var list<IssueArray>|null */
    private ?array $base_issues = null;

    /**
     * @param string $project the directory Psalm runs in
     * @param string|null $config relative to the project or absolute, null for the one Psalm finds
     */
    public function __construct(string $project, ?string $config = null)
    {
        $directory = realpath($project);
        if ($directory === false) {
            throw new InvalidArgumentException('There is no project in ' . $project);
        }

        $config ??= Config::locateConfigFile($directory) ?? 'psalm.xml';
        $config_path = realpath(Path::makeAbsolute($config, $directory));
        if ($config_path === false) {
            throw new InvalidArgumentException('There is no config ' . $config);
        }

        if (!defined('PSALM_VERSION')) {
            define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        }

        $this->project = $directory;
        $this->config_path = $config_path;
        $this->config = Config::loadFromXMLFile($config_path, $directory);
    }

    public function record(): void
    {
        $this->run(['--record-references']);
    }

    /**
     * `missing` and `unexpected` are what only the truth and only the answer have, `skipped` what only the truth has
     * because the answer says that it does not run the pass reporting it. `rests_on_message` are the new errors of a
     * type their file does not have more often with the mutant: only the message tells them from an issue that was
     * there before.
     *
     * No answer is not a wrong one: it throws, as a real run that fails does.
     *
     * @param string $path relative to the project
     * @param string $replacement_file the absolute path of a file with its other contents
     * @return OracleResult
     * @throws RuntimeException
     */
    public function check(string $path, string $replacement_file): array
    {
        $file = realpath($this->project . '/' . $path);
        // a symlink can lead out of the copy, to a file nobody meant to change
        if ($file === false || !Path::isBasePath($this->project, $file)) {
            throw new InvalidArgumentException('There is no ' . $path . ' in the project');
        }

        $process = $this->run(['--overlay=' . $path . '=' . $replacement_file, '--output-format=json']);
        /** @var array{new_issues: list<IssueArray>, analyzed_files: list<string>, not_checked: list<string>} $answer */
        $answer = self::decode($process, false);

        $this->base_issues ??= $this->analyze();
        $original = (string) file_get_contents($file);
        $mutant = (string) file_get_contents($replacement_file);
        $filesystem = new Filesystem();
        try {
            $filesystem->dumpFile($file, $mutant);
            $mutant_issues = $this->analyze();
        } finally {
            $filesystem->dumpFile($file, $original);
        }

        $truth = IssueDiff::getNewIssues(
            $this->base_issues,
            $mutant_issues,
            [$file => [$original, $mutant]],
            $this->readBaseline(),
            $this->config,
        );

        $lost = self::subtract($truth, $answer['new_issues']);
        /** @param IssueArray $issue */
        $is_missing = static fn(array $issue): bool => !self::isSkipped($issue, $answer['not_checked']);
        $missing = array_values(array_filter($lost, $is_missing));
        $skipped = self::subtract($lost, $missing);
        $unexpected = self::subtract($answer['new_issues'], $truth);

        $is_error = static fn(array $issue): bool => $issue['severity'] === IssueData::SEVERITY_ERROR;
        $errors = array_filter($answer['new_issues'], $is_error);
        $rests_on_message = [];
        foreach ($errors as $issue) {
            if (self::countAlike($issue, $mutant_issues) <= self::countAlike($issue, $this->base_issues)) {
                $rests_on_message[] = $issue;
            }
        }

        // the last one: a fresh process prints its own strategy, before the process that started it
        preg_match('/.*\{"strategy":"([^"]+)"/s', $process->getErrorOutput(), $matches);

        return [
            'agrees' => !$missing && !$unexpected && $process->getExitCode() === ($errors ? 2 : 0),
            'exit_code' => (int) $process->getExitCode(),
            'strategy' => $matches[1] ?? null,
            'analyzed_files' => $answer['analyzed_files'],
            'new_issues' => $answer['new_issues'],
            'missing' => $missing,
            'unexpected' => $unexpected,
            'skipped' => $skipped,
            'rests_on_message' => $rests_on_message,
        ];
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
        $process = $this->run(['--no-cache', '--ignore-baseline', '--show-info=true', '--output-format=json']);

        /** @var list<IssueArray> */
        return self::decode($process, true);
    }

    /** @return array<string, array<string, array{o: int, s: list<string>}>> */
    private function readBaseline(): array
    {
        $baseline = $this->config->error_baseline ?? '';
        if ($baseline === '') {
            return [];
        }

        $directory = $this->config->resolve_from_config_file ? $this->config->base_dir : $this->project;

        return ErrorBaseline::read(new FileProvider(), Path::makeAbsolute($baseline, $directory));
    }

    /** @param list<string> $arguments */
    private function run(array $arguments): Process
    {
        $process = new Process(
            [PHP_BINARY, self::PSALM, '-c', $this->config_path, '--no-progress', '--threads=1', ...$arguments],
            $this->project,
            [Strategy::DEBUG_ENV => '1'],
            null,
            self::PROCESS_TIMEOUT,
        );
        if (!in_array($process->run(), [0, 2], true)) {
            throw self::getFailure($process);
        }

        return $process;
    }

    private static function decode(Process $process, bool $is_list): array
    {
        /** @var array|scalar|null $output */
        $output = json_decode($process->getOutput(), true);

        if (!is_array($output) || array_is_list($output) !== $is_list) {
            throw self::getFailure($process);
        }

        return $output;
    }

    private static function getFailure(Process $process): RuntimeException
    {
        return new RuntimeException(
            'Psalm exited with ' . (string) $process->getExitCode() . ': '
                . trim($process->getErrorOutput() . $process->getOutput()),
        );
    }

    /**
     * @param list<IssueArray> $issues
     * @param list<IssueArray> $others
     * @return list<IssueArray> the issues that are not among the others, each of which takes one away
     * @psalm-pure
     */
    private static function subtract(array $issues, array $others): array
    {
        foreach ($others as $other) {
            $i = array_search($other, $issues, true);
            if ($i !== false) {
                unset($issues[$i]);
            }
        }

        return array_values($issues);
    }

    /**
     * @param IssueArray $issue
     * @param list<string> $not_checked
     * @psalm-pure
     */
    private static function isSkipped(array $issue, array $not_checked): bool
    {
        // the analysis of a file reports unused parameters too, but by name: the skipped pass numbers them
        if ($issue['type'] === 'UnusedParam' && !str_starts_with($issue['message'], 'Param #')) {
            return false;
        }

        foreach ($not_checked as $pass) {
            foreach (SkippedPasses::ISSUES[$pass] ?? [] as $issue_class) {
                if (is_a('Psalm\\Issue\\' . $issue['type'], $issue_class, true)) {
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
        $is_alike = static fn(array $other): bool => $other['file_name'] === $issue['file_name']
            && $other['type'] === $issue['type'];

        return count(array_filter($issues, $is_alike));
    }
}

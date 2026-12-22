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
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

use function array_count_values;
use function array_filter;
use function array_is_list;
use function array_map;
use function array_search;
use function array_values;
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

use const PHP_BINARY;

/**
 * Compares the answers of `psalm --overlay` with the truth: what a real run of the project with the mutant written
 * to disk reports that a real run without it does not.
 *
 * Every run works in the project directory, so that all see the same absolute paths. Mutants and the cache are written
 * into it: give it a copy.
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
     * @param string|null $config a file in it, relative to it or absolute, null for the one Psalm finds
     */
    public function __construct(string $project, ?string $config = null)
    {
        $directory = realpath($project);
        if ($directory === false) {
            throw new InvalidArgumentException('There is no project in ' . $project);
        }

        $config ??= Config::locateConfigFile($directory) ?? 'psalm.xml';
        $config_path = realpath(Path::makeAbsolute($config, $directory));
        // Psalm analyses what is next to the config: another project than the one the mutants are written into
        if ($config_path === false || !Path::isBasePath($directory, $config_path)) {
            throw new InvalidArgumentException('There is no config ' . $config . ' in ' . $directory);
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
        $this->runToTheEnd(['--record-references']);
    }

    /**
     * `missing` and `unexpected` are what only the truth and only the answer have, `skipped` what only the truth has
     * because the answer says that it does not run the pass reporting it. `rests_on_message` are the new errors of a
     * type their file does not have more often with the mutant: only the message tells them from an issue that was
     * there before.
     *
     * The exit status is the answer: Infection reads nothing else. Without the envelope that explains it, it does not
     * agree with anything. The status 255 is no answer, which is not a wrong one: it throws, as a real run that fails
     * does.
     *
     * @param string $path relative to the project or absolute
     * @param string $replacement_file the absolute path of a file with its other contents
     * @return OracleResult
     * @throws RuntimeException
     */
    public function check(string $path, string $replacement_file): array
    {
        $file = realpath(Path::makeAbsolute($path, $this->project));
        // a symlink can lead out of the copy, to a file nobody meant to change
        if ($file === false || !Path::isBasePath($this->project, $file)) {
            throw new InvalidArgumentException('There is no ' . $path . ' in the project');
        }

        // the option is split at the first "=", which the path of the project may hold
        $relative_path = Path::makeRelative($file, $this->project);
        $process = $this->run(['--overlay=' . $relative_path . '=' . $replacement_file, '--output-format=json']);
        $exit_code = (int) $process->getExitCode();
        if ($exit_code === 255) {
            throw self::getFailure($process);
        }
        $envelope = self::getEnvelope($process);
        $answer = $envelope ?? ['new_issues' => [], 'analyzed_files' => [], 'not_checked' => []];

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
        /** @param IssueArray $issue */
        $get_kind = static fn(array $issue): string => $issue['file_name'] . ' ' . $issue['type'];
        $before = array_count_values(array_map($get_kind, $this->base_issues));
        $after = array_count_values(array_map($get_kind, $mutant_issues));
        /** @param IssueArray $issue */
        $is_alike = static fn(array $issue): bool
            => ($after[$get_kind($issue)] ?? 0) <= ($before[$get_kind($issue)] ?? 0);

        // the last one: a fresh process prints its own strategy, before the process that started it
        preg_match('/.*\{"strategy":"([^"]+)"/s', $process->getErrorOutput(), $matches);

        $agrees = $envelope !== null && !$missing && !$unexpected && $exit_code === ($errors ? 2 : 0);
        if ($agrees && !$answer['analyzed_files']) {
            throw new RuntimeException('Nothing was compared: ' . $path . ' is no file of the project Psalm analyses');
        }

        return [
            'agrees' => $agrees,
            'exit_code' => $exit_code,
            'strategy' => $matches[1] ?? null,
            'analyzed_files' => $answer['analyzed_files'],
            'new_issues' => $answer['new_issues'],
            'missing' => $missing,
            'unexpected' => $unexpected,
            'skipped' => $skipped,
            'rests_on_message' => array_values(array_filter($errors, $is_alike)),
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
        $process = $this->runToTheEnd(['--no-cache', '--ignore-baseline', '--show-info=true', '--output-format=json']);
        /** @var array|scalar|null $issues */
        $issues = json_decode($process->getOutput(), true);
        if (!is_array($issues) || !array_is_list($issues)) {
            throw self::getFailure($process);
        }

        /** @var list<IssueArray> */
        return $issues;
    }

    /** @return array<string, array<string, array{o: int, s: list<string>}>> */
    private function readBaseline(): array
    {
        $baseline = $this->config->error_baseline ?? '';
        if ($baseline === '') {
            return [];
        }

        return ErrorBaseline::read(new FileProvider(), Path::makeAbsolute($baseline, $this->config->base_dir));
    }

    /** @param list<string> $arguments */
    private function runToTheEnd(array $arguments): Process
    {
        $process = $this->run($arguments);

        return in_array($process->getExitCode(), [0, 2], true) ? $process : throw self::getFailure($process);
    }

    /** @param list<string> $arguments */
    private function run(array $arguments): Process
    {
        $process = new Process(
            [PHP_BINARY, __DIR__ . '/../../psalm', '-c', $this->config_path, '--no-progress', '--threads=1', ...$arguments],
            $this->project,
            [Strategy::DEBUG_ENV => '1', 'XDG_CACHE_HOME' => $this->project . '/.overlay-oracle'],
            null,
            self::PROCESS_TIMEOUT,
        );
        try {
            $process->run();
        } catch (ProcessSignaledException) {
            // the exit status tells: 128 and the signal
        }

        return $process;
    }

    /**
     * @return array{new_issues: list<IssueArray>, analyzed_files: list<string>, not_checked: list<string>, ...}|null
     *      null when the output is anything else
     */
    private static function getEnvelope(Process $process): ?array
    {
        /** @var array|scalar|null $output */
        $output = json_decode($process->getOutput(), true);
        foreach (['new_issues', 'analyzed_files', 'not_checked'] as $list) {
            if (!is_array($output) || !is_array($output[$list] ?? null)) {
                return null;
            }
        }

        /** @var array{new_issues: list<IssueArray>, analyzed_files: list<string>, not_checked: list<string>, ...} */
        return $output;
    }

    private static function getFailure(Process $process): RuntimeException
    {
        $output = $process->getErrorOutput() . $process->getOutput();

        return new RuntimeException('Psalm exited with ' . (string) $process->getExitCode() . ': ' . $output);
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
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\CliUtils;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\UnusedPsalmSuppress;
use SimpleXMLElement;

use function array_intersect_key;
use function array_keys;
use function array_sum;
use function arsort;
use function class_exists;
use function implode;
use function ksort;

use const PHP_EOL;

/**
 * What the run of Psalm after `psalm --init` reports
 *
 * @internal
 */
final class InitSummary
{
    /**
     * The options that change what is analyzed and that the config doesn't hold, as they are written => their name
     * in the parsed options
     */
    private const OPTIONS_OF_THE_NEXT_RUN = [
        'root' => 'r',
        'php-version' => 'php-version',
        'plugin' => 'plugin',
        'taint-analysis' => 'taint-analysis',
        'track-tainted-input' => 'track-tainted-input',
        'security-analysis' => 'security-analysis',
        'no-taint-analysis' => 'no-taint-analysis',
    ];

    /** Those of them that --alter has */
    private const OPTIONS_OF_ALTER = ['r' => true, 'php-version' => true, 'plugin' => true];

    /**
     * @param array<string, int> $errors the number of errors of each type, the most frequent first
     */
    private function __construct(
        public readonly array $errors,
        public readonly int $info_issues,
    ) {
    }

    /**
     * Sets the level of $config to the one that is written, to classify the issues as the next run does
     *
     * @param list<IssueData> $issues those of a run at level 1
     * @param int<1, 8> $level
     */
    public static function fromIssues(Config $config, array $issues, int $level): self
    {
        $config->level = $level;

        $errors = [];
        $info_issues = 0;

        foreach ($issues as $issue) {
            // only --find-unused-psalm-suppress reports it, which the next command doesn't repeat
            if ($issue->type === UnusedPsalmSuppress::getIssueType()
                || !$config->reportIssueInFile($issue->type, $issue->file_path)
            ) {
                continue;
            }

            if ($issue->severity === IssueData::SEVERITY_INFO
                || $config->getReportingLevelForFile($issue->type, $issue->file_path) === Config::REPORT_INFO
                // Config reads the level of a plugin's issue from the issue, not from its type
                || (!class_exists('Psalm\\Issue\\' . $issue->type)
                    && $issue->error_level > 0 && $issue->error_level < $level)
            ) {
                ++$info_issues;
            } else {
                $errors[$issue->type] = ($errors[$issue->type] ?? 0) + 1;
            }
        }

        ksort($errors);
        arsort($errors);

        return new self($errors, $info_issues);
    }

    /**
     * @param array<array-key, mixed> $options those of the --init run
     * @return string the options of the run whose issues are the ones counted, each after a space
     * @psalm-pure
     */
    public static function getNextOptions(array $options): string
    {
        $next_options = '';

        foreach (self::OPTIONS_OF_THE_NEXT_RUN as $name => $key) {
            if (!isset($options[$key])) {
                continue;
            }

            /** @var false|list<false|string>|string $values */
            $values = $options[$key];

            foreach ((array) $values as $value) {
                $next_options .= ' --' . $name . ($value === false ? '' : '=' . CliUtils::escapeArgument($value));
            }
        }

        return $next_options;
    }

    /**
     * @param string $contents of the config that was written
     * @param list<string> $plugins the names of the enabled ones
     * @param string $psalm the command that starts Psalm
     * @param array<array-key, mixed> $options those of the --init run
     */
    public function render(
        string $contents,
        array $plugins,
        string $psalm,
        array $options,
        bool $has_ci_workflow,
    ): string {
        $next_options = self::getNextOptions($options);
        $command = $psalm . $next_options;
        $xml = new SimpleXMLElement($contents);
        $checked = self::getNames($xml->projectFiles);
        $ignored = self::getNames($xml->projectFiles?->ignoreFiles);

        $text = 'Checked: ' . implode(', ', $checked) . PHP_EOL
            . ($ignored ? 'Ignored: ' . implode(', ', $ignored) . PHP_EOL : '')
            . 'Plugins: ' . ($plugins ? implode(', ', $plugins) : 'none') . PHP_EOL;

        $error_count = array_sum($this->errors);
        $text .= PHP_EOL . 'The next run' . ($next_options === '' ? '' : ', `' . $command . '`,') . ' reports '
            . ($error_count ? self::count($error_count, 'error') . ':' : 'no errors.') . PHP_EOL;

        foreach (array_keys($this->errors) as $type) {
            $text .= '    ' . $this->errors[$type] . ' ' . $type . PHP_EOL;
        }

        if ($this->info_issues) {
            $text .= 'It also has ' . self::count($this->info_issues, 'info issue') . ', which --show-info=true shows.'
                . PHP_EOL;
        }

        $override_type = MissingOverrideAttribute::getIssueType();

        return $text . PHP_EOL . 'Next:' . PHP_EOL . '    ' . $command . PHP_EOL
            // the other fixes aren't suggested: some remove code, which a framework may call
            . (isset($this->errors[$override_type])
                ? '    ' . $psalm . self::getNextOptions(array_intersect_key($options, self::OPTIONS_OF_ALTER))
                    . ' --alter --issues=' . $override_type
                    . '    (adds the missing #[Override] attributes)' . PHP_EOL
                : '')
            . ($error_count
                ? '    ' . $command . ' --set-baseline    (accepts the current errors, to fix them later)' . PHP_EOL
                : '')
            . ($has_ci_workflow
                ? ''
                : '    ' . $psalm . self::getNextOptions(array_intersect_key($options, ['r' => true]))
                    . ' --init-ci    (checks pull requests)' . PHP_EOL);
    }

    /**
     * @return list<string> the names of the directories and files of the element
     */
    private static function getNames(?SimpleXMLElement $element): array
    {
        $names = [];

        foreach ([$element?->directory, $element?->file] as $nodes) {
            foreach ($nodes ?? [] as $node) {
                $names[] = (string) $node['name'];
            }
        }

        return $names;
    }

    /**
     * @psalm-pure
     */
    private static function count(int $count, string $noun): string
    {
        return $count . ' ' . $noun . ($count === 1 ? '' : 's');
    }
}

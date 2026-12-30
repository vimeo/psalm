<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Issue\ComplexFunction;
use Psalm\Issue\ComplexMethod;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\PossiblyUnusedMethod;
use Psalm\Issue\PossiblyUnusedParam;
use Psalm\Issue\PossiblyUnusedProperty;
use Psalm\Issue\PossiblyUnusedReturnValue;
use Psalm\Issue\UnnecessaryVarAnnotation;
use Psalm\Issue\UnusedClass;
use Psalm\Issue\UnusedClosureParam;
use Psalm\Issue\UnusedConstructor;
use Psalm\Issue\UnusedDocblockParam;
use Psalm\Issue\UnusedExpression;
use Psalm\Issue\UnusedForeachValue;
use Psalm\Issue\UnusedMethod;
use Psalm\Issue\UnusedParam;
use Psalm\Issue\UnusedProperty;
use Psalm\Issue\UnusedPsalmSuppress;
use Psalm\Issue\UnusedReturnValue;
use Psalm\Issue\UnusedVariable;
use SimpleXMLElement;

use function array_keys;
use function array_sum;
use function arsort;
use function class_exists;
use function escapeshellarg;
use function implode;
use function ksort;
use function str_replace;

use const PHP_EOL;

/**
 * What `psalm --init` turns off for the project, and what the next run of Psalm then reports
 *
 * @internal
 */
final class InitSummary
{
    /**
     * The types that only findUnusedCode reports. A type that is also reported without it isn't listed: its
     * issues say so themselves (see IssueData::$only_unused_code)
     */
    private const UNUSED_CODE_ISSUES = [
        // measured on the variable use graph, which only findUnusedCode builds
        ComplexFunction::class,
        ComplexMethod::class,
        PossiblyUnusedMethod::class,
        PossiblyUnusedParam::class,
        PossiblyUnusedProperty::class,
        PossiblyUnusedReturnValue::class,
        UnnecessaryVarAnnotation::class,
        UnusedClass::class,
        UnusedClosureParam::class,
        UnusedConstructor::class,
        UnusedDocblockParam::class,
        UnusedExpression::class,
        UnusedForeachValue::class,
        UnusedMethod::class,
        UnusedParam::class,
        UnusedProperty::class,
        UnusedReturnValue::class,
        UnusedVariable::class,
    ];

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

    /**
     * @param array<string, int> $errors the number of errors of each type, the most frequent first
     */
    private function __construct(
        public readonly int $unused_code_issues,
        public readonly int $override_issues,
        public readonly array $errors,
        public readonly int $info_issues,
    ) {
    }

    /**
     * Sets the level of $config to the one that is written, to classify the issues as the next run does
     *
     * @param list<IssueData> $issues those of a run with every check on
     * @param int<1, 8> $level
     */
    public static function fromIssues(Config $config, array $issues, int $level): self
    {
        $config->level = $level;

        $unused_code_types = [];
        foreach (self::UNUSED_CODE_ISSUES as $class) {
            $unused_code_types[$class::getIssueType()] = true;
        }

        $unused_code_issues = 0;
        $override_issues = 0;
        $errors = [];
        $info_issues = 0;

        foreach ($issues as $issue) {
            if ($issue->only_unused_code || isset($unused_code_types[$issue->type])) {
                ++$unused_code_issues;
            } elseif ($issue->type === MissingOverrideAttribute::getIssueType()) {
                ++$override_issues;
            } elseif ($issue->type !== UnusedPsalmSuppress::getIssueType()
                // only --find-unused-psalm-suppress reports it, which the next command doesn't repeat: with a check
                // off, the suppressions of its issues lose their use
                && $config->reportIssueInFile($issue->type, $issue->file_path)
            ) {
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
        }

        ksort($errors);
        arsort($errors);

        return new self($unused_code_issues, $override_issues, $errors, $info_issues);
    }

    /**
     * Turns off the checks that have issues
     *
     * @param non-empty-string $contents of the config
     * @return non-empty-string
     * @psalm-mutation-free
     */
    public function turnOffChecks(string $contents): string
    {
        $attributes = $this->unused_code_issues ? 'findUnusedCode="false"' : 'findUnusedCode="true"';

        if ($this->override_issues) {
            $attributes .= "\n    " . 'ensureOverrideAttribute="false"';
        }

        /** @var non-empty-string */
        return str_replace('findUnusedCode="true"', $attributes, $contents);
    }

    /**
     * @param array<array-key, mixed> $options those of the --init run
     * @return string the command whose issues are the ones counted
     * @psalm-pure
     */
    public static function getNextCommand(array $options): string
    {
        $command = 'psalm';

        foreach (self::OPTIONS_OF_THE_NEXT_RUN as $name => $key) {
            if (!isset($options[$key])) {
                continue;
            }

            /** @var false|list<false|string>|string $values */
            $values = $options[$key];

            foreach ((array) $values as $value) {
                $command .= ' --' . $name . ($value === false ? '' : '=' . escapeshellarg($value));
            }
        }

        return $command;
    }

    /**
     * @param string $contents of the config that was written
     * @param list<string> $plugins the names of the enabled ones
     * @param string $command see getNextCommand()
     * @param ?string $ci_command what creates the CI workflow, null if the project has it
     */
    public function render(
        string $config_name,
        string $contents,
        array $plugins,
        string $command,
        ?string $ci_command,
    ): string {
        $xml = new SimpleXMLElement($contents);
        $checked = self::getNames($xml->projectFiles);
        $ignored = self::getNames($xml->projectFiles?->ignoreFiles);

        $text = 'Checked: ' . implode(', ', $checked) . PHP_EOL
            . ($ignored ? 'Ignored: ' . implode(', ', $ignored) . PHP_EOL : '')
            . 'Plugins: ' . ($plugins ? implode(', ', $plugins) : 'none') . PHP_EOL;

        foreach ([
            'findUnusedCode' => $this->unused_code_issues,
            'ensureOverrideAttribute' => $this->override_issues,
        ] as $attribute => $count) {
            if ($count) {
                $text .= 'Turned off ' . $attribute . ', which has ' . self::count($count, 'issue') . '. Set '
                    . $attribute . '="true" in ' . $config_name . ' to see ' . ($count === 1 ? 'it' : 'them') . '.'
                    . PHP_EOL;
            }
        }

        $error_count = array_sum($this->errors);
        $text .= PHP_EOL . 'The next run' . ($command === 'psalm' ? '' : ', `' . $command . '`,') . ' reports '
            . ($error_count ? self::count($error_count, 'error') . ':' : 'no errors.') . PHP_EOL;

        foreach (array_keys($this->errors) as $type) {
            $text .= '    ' . $this->errors[$type] . ' ' . $type . PHP_EOL;
        }

        if ($this->info_issues) {
            $text .= 'It also has ' . self::count($this->info_issues, 'info issue') . ', which --show-info=true shows.'
                . PHP_EOL;
        }

        return $text . PHP_EOL . 'Next:' . PHP_EOL . '    ' . $command . PHP_EOL
            . ($error_count
                ? '    ' . $command . ' --set-baseline    (accepts the current errors, to fix them later)' . PHP_EOL
                : '')
            . ($ci_command === null ? '' : '    ' . $ci_command . '    (checks pull requests)' . PHP_EOL);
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

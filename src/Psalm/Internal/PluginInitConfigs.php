<?php

declare(strict_types=1);

namespace Psalm\Internal;

use Psalm\Config;
use Psalm\Issue\CodeIssue;
use Psalm\Plugin\PluginInitConfig;
use ReflectionClass;
use UnexpectedValueException;

use function array_key_first;
use function count;
use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function str_contains;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;

/**
 * Merges what the plugins want in the config `psalm --init` creates. Lists add up. A setting that two plugins want
 * different values for is left out, with a note that says so.
 *
 * @internal
 */
final class PluginInitConfigs
{
    /**
     * @var array{
     *     projectFiles: list<string>,
     *     ignoreFiles: list<string>,
     *     forbiddenFunctions: list<string>,
     *     notes: list<string>,
     * }
     */
    private array $lists = ['projectFiles' => [], 'ignoreFiles' => [], 'forbiddenFunctions' => [], 'notes' => []];

    /**
     * @var array{
     *     findUnusedCode: array<'true'|'false', list<string>>,
     *     ensureOverrideAttribute: array<'true'|'false', list<string>>,
     * } setting => value => the plugins that want it
     */
    private array $settings = ['findUnusedCode' => [], 'ensureOverrideAttribute' => []];

    /** @var array<class-string<CodeIssue>, array<Config::REPORT_*, list<string>>> */
    private array $issue_levels = [];

    /** @var array<string, class-string<CodeIssue>> handler name => the key of $issue_levels that stands for it */
    private array $issue_classes = [];

    /**
     * @throws UnexpectedValueException if a value isn't what the types of PluginInitConfig promise
     */
    public function add(string $plugin_class, PluginInitConfig $config): void
    {
        foreach ([
            'projectFiles' => $config->projectFiles,
            'ignoreFiles' => $config->ignoreFiles,
            'forbiddenFunctions' => $config->forbiddenFunctions,
            'notes' => $config->notes,
        ] as $name => $values) {
            foreach ($values as $value) {
                if (!self::isLine($value)) {
                    throw new UnexpectedValueException(
                        '$' . $name . ' takes non-empty UTF-8 strings of one line, not '
                        . (string) json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    );
                }
                if (($name === 'projectFiles' || $name === 'ignoreFiles') && str_contains($value, '*')) {
                    throw new UnexpectedValueException(
                        '$' . $name . ' takes paths, and the config would read ' . $value . ' as a pattern',
                    );
                }
                $this->lists[$name][] = $value;
            }
        }

        foreach ([
            'findUnusedCode' => $config->findUnusedCode,
            'ensureOverrideAttribute' => $config->ensureOverrideAttribute,
        ] as $name => $value) {
            if ($value !== null) {
                $this->settings[$name][$value ? 'true' : 'false'][] = $plugin_class;
            }
        }

        foreach ($config->issueLevels as $issue_class => $level) {
            $issue_type = Config::getDeclaredIssueType($issue_class);
            if (!in_array($level, Config::$ERROR_LEVELS, true)) {
                throw new UnexpectedValueException(
                    'The level of ' . $issue_type . ' is not one of ' . implode(', ', Config::$ERROR_LEVELS),
                );
            }
            $handler_name = self::getHandlerName($issue_class);
            $this->issue_levels[$this->issue_classes[$handler_name] ??= $issue_class][$level][] = $plugin_class;
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function merge(): PluginInitConfig
    {
        $find_unused_code = $this->agree('findUnusedCode', $this->settings['findUnusedCode']);
        $ensure_override = $this->agree('ensureOverrideAttribute', $this->settings['ensureOverrideAttribute']);

        $issue_levels = [];
        foreach ($this->issue_levels as $issue_class => $wishes) {
            $level = $this->agree('the level of ' . self::getHandlerName($issue_class), $wishes);
            if ($level !== null) {
                $issue_levels[$issue_class] = $level;
            }
        }

        return new PluginInitConfig(
            projectFiles: $this->lists['projectFiles'],
            ignoreFiles: $this->lists['ignoreFiles'],
            findUnusedCode: $find_unused_code === null ? null : $find_unused_code === 'true',
            ensureOverrideAttribute: $ensure_override === null ? null : $ensure_override === 'true',
            issueLevels: $issue_levels,
            forbiddenFunctions: $this->lists['forbiddenFunctions'],
            notes: $this->lists['notes'],
        );
    }

    /**
     * The name Config looks the handler of an issue up by, however $issue_class is spelled and whatever its
     * getIssueType() is
     *
     * @param class-string<CodeIssue> $issue_class
     * @psalm-pure
     */
    public static function getHandlerName(string $issue_class): string
    {
        return (new ReflectionClass($issue_class))->getShortName();
    }

    /**
     * @template T of string
     * @param array<T, list<string>> $wishes value => the plugins that want it
     * @return ?T
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function agree(string $setting, array $wishes): ?string
    {
        if (count($wishes) < 2) {
            return array_key_first($wishes);
        }

        $sides = [];
        foreach ($wishes as $value => $plugin_classes) {
            $sides[] = $value . ' (' . implode(', ', $plugin_classes) . ')';
        }
        $this->lists['notes'][] = 'The plugins disagree about ' . $setting . ', so it keeps the default of Psalm: '
            . implode(' or ', $sides);

        return null;
    }

    /**
     * @psalm-pure
     */
    private static function isLine(mixed $value): bool
    {
        // XML can't hold any of these characters
        return is_string($value) && preg_match('/^[^\x00-\x1f\x{fffe}\x{ffff}]+\z/u', $value);
    }
}

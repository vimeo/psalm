<?php

declare(strict_types=1);

namespace Psalm\Config;

use Closure;
use Psalm\Config;
use Psalm\Exception\ConfigException;
use SimpleXMLElement;

use function array_any;
use function array_filter;
use function array_map;
use function assert;
use function dirname;
use function in_array;
use function scandir;
use function strtolower;
use function substr;

use const SCANDIR_SORT_NONE;

/** @internal */
final class IssueHandler
{
    private string $error_level = Config::REPORT_ERROR;

    /**
     * @var list<ErrorLevelFileFilter>
     */
    private array $custom_levels = [];

    public static function loadFromXMLElement(SimpleXMLElement $e, string $base_dir): self
    {
        $handler = new self();

        if (isset($e['errorLevel'])) {
            $handler->setErrorLevel((string) $e['errorLevel']);
        }

        if (isset($e->errorLevel)) {
            foreach ($e->errorLevel as $error_level) {
                $handler->custom_levels[] = ErrorLevelFileFilter::loadFromXMLElement($error_level, $base_dir, true);
            }
        }

        return $handler;
    }

    /**
     * Takes over what a later element of the same issue in the config says: its file, class, ... levels are added
     * to the ones read so far, and its own `errorLevel` replaces the level when it has one
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function mergeLater(self $later, bool $later_has_error_level): void
    {
        $this->custom_levels = [...$this->custom_levels, ...$later->custom_levels];

        if ($later_has_error_level) {
            $this->error_level = $later->error_level;
        }
    }

    /** @return list<ErrorLevelFileFilter> */
    public function getFilters(): array
    {
        return $this->custom_levels;
    }

    /**
     * Whether some issues are no errors, whatever the errorLevel of the config is
     *
     * @psalm-capabilities read-props
     */
    public function lowersLevel(): bool
    {
        return $this->error_level !== Config::REPORT_ERROR || array_any(
            $this->custom_levels,
            static fn(ErrorLevelFileFilter $level): bool => $level->getErrorLevel() !== Config::REPORT_ERROR,
        );
    }

    public function setCustomLevels(array $customLevels, string $base_dir): void
    {
        /** @var array $customLevel */
        foreach ($customLevels as $customLevel) {
            $this->custom_levels[] = ErrorLevelFileFilter::loadFromArray($customLevel, $base_dir, true);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function setErrorLevel(string $error_level): void
    {
        if (!in_array($error_level, Config::$ERROR_LEVELS, true)) {
            throw new ConfigException('Unexpected error level ' . $error_level);
        }

        $this->error_level = $error_level;
    }

    public function getReportingLevelForFile(string $file_path): string
    {
        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allows($file_path),
        ) ?? $this->error_level;
    }

    public function getReportingLevelForClass(string $fq_classlike_name): ?string
    {
        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allowsClass($fq_classlike_name),
        );
    }

    public function getReportingLevelForMethod(string $method_id): ?string
    {
        $method_id = strtolower($method_id);

        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allowsMethod($method_id),
        );
    }

    public function getReportingLevelForFunction(string $function_id): ?string
    {
        return $this->getReportingLevelForMethod($function_id);
    }

    public function getReportingLevelForArgument(string $function_id): ?string
    {
        return $this->getReportingLevelForMethod($function_id);
    }

    public function getReportingLevelForProperty(string $property_id): ?string
    {
        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allowsProperty($property_id),
        );
    }

    public function getReportingLevelForClassConstant(string $constant_id): ?string
    {
        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allowsClassConstant($constant_id),
        );
    }

    public function getReportingLevelForVariable(string $var_name): ?string
    {
        return $this->getLevelOfFirst(
            static fn(ErrorLevelFileFilter $filter): bool => $filter->allowsVariable($var_name),
        );
    }

    /**
     * @param Closure(ErrorLevelFileFilter): bool $selects
     */
    private function getLevelOfFirst(Closure $selects): ?string
    {
        foreach ($this->custom_levels as $custom_level) {
            if ($selects($custom_level)) {
                $custom_level->suppressions++;
                return $custom_level->getErrorLevel();
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function getAllIssueTypes(): array
    {
        $scan = scandir(dirname(__DIR__) . '/Issue', SCANDIR_SORT_NONE);
        assert($scan !== false);
        return array_filter(
            array_map(
                static fn(string $file_name): string => substr($file_name, 0, -4),
                $scan,
            ),
            static fn(string $issue_name): bool => !in_array(
                $issue_name,
                [
                    '',
                    'MethodIssue',
                    'PropertyIssue',
                    'ClassConstantIssue',
                    'FunctionIssue',
                    'ArgumentIssue',
                    'VariableIssue',
                    'ClassIssue',
                    'CodeIssue',
                    'PsalmInternalError',
                    'PluginIssue',
                    'MixedIssue',
                    'MixedIssueTrait',
                    'SecurityIssue',
                ],
                true,
            ),
        );
    }
}

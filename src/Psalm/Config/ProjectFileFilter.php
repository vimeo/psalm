<?php

declare(strict_types=1);

namespace Psalm\Config;

use Override;
use Psalm\Exception\ConfigException;
use SimpleXMLElement;

use function stripos;

/** @internal */
final class ProjectFileFilter extends FileFilter
{
    private ?ProjectFileFilter $file_filter = null;

    #[Override]
    public static function loadFromXMLElement(
        SimpleXMLElement $e,
        string $base_dir,
        bool $inclusive,
    ): static {
        $filter = parent::loadFromXMLElement($e, $base_dir, $inclusive);

        if (isset($e->ignoreFiles)) {
            if (!$inclusive) {
                throw new ConfigException('Cannot nest ignoreFiles inside itself');
            }

            $filter->file_filter = static::loadFromXMLElement($e->ignoreFiles, $base_dir, false);
        }

        return $filter;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function allows(string $file_name, bool $case_sensitive = false): bool
    {
        return !$this->forbids($file_name, $case_sensitive) && parent::allows($file_name, $case_sensitive);
    }

    /**
     * @psalm-mutation-free
     */
    public function forbids(string $file_name, bool $case_sensitive = false): bool
    {
        return $this->file_filter && !$this->file_filter->allows($file_name, $case_sensitive);
    }

    /**
     * @psalm-mutation-free
     */
    public function reportTypeStats(string $file_name): bool
    {
        return !self::isInOneOf($this->ignore_type_stats, $file_name);
    }

    /**
     * @psalm-mutation-free
     */
    public function useStrictTypes(string $file_name): bool
    {
        return self::isInOneOf($this->declare_strict_types, $file_name);
    }

    /**
     * @param array<string, bool> $directories
     * @psalm-pure
     */
    private static function isInOneOf(array $directories, string $file_name): bool
    {
        foreach ($directories as $directory => $_) {
            if (stripos($file_name, $directory) === 0) {
                return true;
            }
        }

        return false;
    }
}

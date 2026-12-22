<?php

declare(strict_types=1);

namespace Psalm\Config;

use Override;
use Psalm\Config;
use Psalm\Exception\ConfigException;
use SimpleXMLElement;

use function in_array;

/** @internal */
final class ErrorLevelFileFilter extends FileFilter
{
    private string $error_level = '';

    public int $suppressions = 0;

    #[Override]
    public static function loadFromArray(
        array $config,
        string $base_dir,
        bool $inclusive,
    ): static {
        $filter = parent::loadFromArray($config, $base_dir, $inclusive);

        $filter->setErrorLevel(isset($config['type']) ? (string) $config['type'] : null);

        return $filter;
    }

    #[Override]
    public static function loadFromXMLElement(
        SimpleXMLElement $e,
        string $base_dir,
        bool $inclusive,
    ): static {
        $filter = parent::loadFromXMLElement($e, $base_dir, $inclusive);

        $filter->setErrorLevel(isset($e['type']) ? (string) $e['type'] : null);

        return $filter;
    }

    /**
     * @psalm-capabilities read-props|read-globals|write-this-props
     */
    private function setErrorLevel(?string $error_level): void
    {
        if ($error_level === null) {
            throw new ConfigException('<type> element expects a level');
        }

        if (!in_array($error_level, Config::$ERROR_LEVELS, true)) {
            throw new ConfigException('Unexpected error level ' . $error_level);
        }

        $this->error_level = $error_level;
    }

    public function getErrorLevel(): string
    {
        return $this->error_level;
    }
}

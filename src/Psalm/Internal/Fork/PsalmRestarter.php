<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Composer\XdebugHandler\XdebugHandler;
use Override;

use function addcslashes;
use function array_merge;
use function array_splice;
use function assert;
use function count;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function implode;
use function in_array;
use function ini_get;
use function intdiv;
use function is_int;
use function max;
use function preg_quote;
use function preg_replace;
use function strlen;
use function strtolower;
use function uniqid;

use const PHP_EOL;
use const PHP_OS_FAMILY;

/**
 * @internal
 */
final class PsalmRestarter extends XdebugHandler
{
    private const REQUIRED_OPCACHE_SETTINGS = [
        'enable' => 1,
        'enable_cli' => 1,
        'validate_timestamps' => 0,
        'file_update_protection' => 0,
        'max_accelerated_files' => 1_000_000,
        'interned_strings_buffer' => 64,
        'optimization_level' => '0x7FFEBFFF',
        'preload' => '',
        'log_verbosity_level' => 0,
        'save_comments' => 1,
        'restrict_api' => '',
        'jit' => 'off',
    ];

    /**
     * Settings Psalm needs at least the value of: a higher one is kept
     */
    private const MINIMUM_OPCACHE_SETTINGS = ['max_accelerated_files', 'interned_strings_buffer', 'jit_buffer_size'];

    /**
     * Above PHP's default, opcache logs warnings and more while Psalm runs
     */
    private const MAXIMUM_LOG_VERBOSITY_LEVEL = 1;

    private const JIT_OPCACHE_SETTINGS = [
        'jit' => 1205,
        'jit_buffer_size' => 128 * 1024 * 1024,
        'jit_max_root_traces' => 100_000,
        'jit_max_side_traces' => 100_000,
        'jit_max_exit_counters' => 100_000,
        'jit_hot_loop' => 1,
        'jit_hot_func' => 1,
        'jit_hot_return' => 1,
        'jit_hot_side_exit' => 1,
        'jit_blacklist_root_trace' => 255,
        'jit_blacklist_side_trace' => 255,
    ];

    public bool $enableJit = false;

    private bool $required = false;

    /**
     * @var string[]
     */
    private array $disabled_extensions = [];

    /**
     * @var array<string, ?string>
     */
    private array $ini_settings_to_restore = [];

    /**
     * @psalm-external-mutation-free
     */
    public function disableExtension(string $disabled_extension): void
    {
        $this->disabled_extensions[] = $disabled_extension;
    }

    /**
     * @param list<non-empty-string> $disable_extensions
     * @psalm-external-mutation-free
     */
    public function disableExtensions(array $disable_extensions): void
    {
        $this->disabled_extensions = array_merge($this->disabled_extensions, $disable_extensions);
    }

    /**
     * The restarted process runs the autoloaders again, so it has to start with the ini settings they found
     *
     * @param array<string, ?string> $ini_settings
     * @psalm-external-mutation-free
     */
    public function restoreIniSettings(array $ini_settings): void
    {
        $this->ini_settings_to_restore = $ini_settings;
    }

    /**
     * No type hint to allow xdebug-handler v1 and v2 usage
     *
     * @param bool $default
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     * @psalm-capabilities read-props|write-this-props|read-globals|write-refs
     */
    #[Override]
    protected function requiresRestart($default): bool
    {
        foreach ($this->disabled_extensions as $extension) {
            if (extension_loaded($extension)) {
                $this->required = true;
                break;
            }
        }

        if (!extension_loaded('opcache') && !extension_loaded('Zend OPcache')) {
            return true;
        }

        if ($this->getOpcacheSettingsToChange() !== []) {
            return true;
        }

        $requiredMemoryConsumption = $this->getRequiredMemoryConsumption();

        if ((int)ini_get('opcache.memory_consumption') < $requiredMemoryConsumption) {
            return true;
        }

        return $default || $this->required;
    }

    /**
     * @psalm-pure
     */
    private static function toBytes(string $value): int
    {
        if (strlen($value) === 0) {
            return 0;
        }

        $unit = strtolower($value[strlen($value) - 1]);

        if (!in_array($unit, ['g', 'm', 'k'], true)) {
            $unit = '';
        }

        $value = (int) $value;

        switch ($unit) {
            case 'g':
                $value *= 1024;
                // no break
            case 'm':
                $value *= 1024;
                // no break
            case 'k':
                $value *= 1024;
        }

        return $value;
    }


    /**
     * No type hint to allow xdebug-handler v1 and v2 usage
     *
     * @param non-empty-list<string> $command
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
     */
    #[Override]
    protected function restart($command): void
    {
        if ($this->tmpIni) {
            $content = file_get_contents($this->tmpIni);
            assert($content !== false);

            if ($this->required) {
                $regex = '/^\s*((?:zend_)?extension\s*=.*(' . implode('|', $this->disabled_extensions) . ').*)$/mi';
                $content = (string) preg_replace($regex, ';$1', $content);
            }

            // the temporary ini ends with the settings changed at runtime, so these come after them
            foreach ($this->ini_settings_to_restore as $name => $value) {
                if ($value === null) {
                    // an ini file can't leave a setting without a value, so only the runtime change set it
                    $content = (string) preg_replace('/^' . preg_quote($name, '/') . '=.*$/m', ';$0', $content);
                } else {
                    $content .= $name . '="' . addcslashes($value, '\\"') . '"' . PHP_EOL;
                }
            }

            file_put_contents($this->tmpIni, $content);
        }

        $opcache_loaded = extension_loaded('opcache') || extension_loaded('Zend OPcache');

        // executed in the parent process (before restart)
        // if it wasn't loaded then we apparently don't have opcache installed and there's no point trying
        // to tweak it
        $additional_options = $opcache_loaded ? [] : ['-dzend_extension=opcache'];
        $settings = $opcache_loaded ? $this->getOpcacheSettingsToPass() : $this->getEffectiveOpcacheSettings();
        foreach ($settings as $key => $value) {
            $additional_options []= "-dopcache.{$key}={$value}";
        }

        $requiredMemoryConsumption = $this->getRequiredMemoryConsumption();

        if ((int)ini_get('opcache.memory_consumption') < $requiredMemoryConsumption) {
            $additional_options []= "-dopcache.memory_consumption={$requiredMemoryConsumption}";
        }

        // On Windows, the PHP processes of one user share one opcache unless their opcache.cache_id differs. With
        // validate_timestamps=0, Psalm would then run a plugin as another process cached it before it changed.
        // The file cache directory depends on the cache id, so a file cache would leave a new one behind each run
        if (PHP_OS_FAMILY === 'Windows') {
            $additional_options []= '-dopcache.cache_id=' . uniqid('psalm-', true);
            $additional_options []= '-dopcache.file_cache=';
            $additional_options []= '-dopcache.file_cache_only=0';
        }

        array_splice(
            $command,
            1,
            0,
            $additional_options,
        );
        assert(count($command) > 1);

        parent::restart($command);
    }

    /**
     * The settings whose current value Psalm can't run with, and the value to give them
     *
     * @return array<string, int|string>
     * @psalm-capabilities read-props|read-globals
     */
    private function getOpcacheSettingsToChange(): array
    {
        $settings = [];

        foreach ($this->getEffectiveOpcacheSettings() as $ini_name => $required_value) {
            $value = self::getOpcacheSetting($ini_name);

            if ($ini_name === 'jit_buffer_size') {
                $value = self::toBytes($value);
            } elseif ($ini_name === 'enable_cli') {
                $value = in_array($value, ['1', 'true', true, 1]) ? 1 : 0;
            } elseif ($ini_name === 'jit' && $required_value === 'off') {
                // a bare `off` reads back as '' (as do no/false/none)
                $value = in_array(strtolower($value), ['', '0', 'off', 'no', 'false', 'disable'], true)
                    ? 'off'
                    : $value;
            } elseif (is_int($required_value)) {
                $value = (int) $value;
            }

            if ($ini_name === 'log_verbosity_level') {
                $acceptable = $value <= self::MAXIMUM_LOG_VERBOSITY_LEVEL;
            } elseif (in_array($ini_name, self::MINIMUM_OPCACHE_SETTINGS, true)) {
                $acceptable = $value >= $required_value;
            } else {
                $acceptable = $value === $required_value;
            }

            if (!$acceptable) {
                $settings[$ini_name] = $required_value;
            }
        }

        return $settings;
    }

    /**
     * Every setting of Psalm, as the restarted process needs it passed: XdebugHandler adds opcache.enable_cli=0 to the
     * ini it restarts with, so a setting that is fine here is passed too, with the value it has here when that is a
     * higher minimum or a lower log level
     *
     * @return array<string, int|string>
     * @psalm-capabilities read-props|read-globals
     */
    private function getOpcacheSettingsToPass(): array
    {
        $to_change = $this->getOpcacheSettingsToChange();
        $settings = [];

        foreach ($this->getEffectiveOpcacheSettings() as $ini_name => $required_value) {
            $keeps_current_value = !isset($to_change[$ini_name])
                && ($ini_name === 'log_verbosity_level' || in_array($ini_name, self::MINIMUM_OPCACHE_SETTINGS, true));

            $settings[$ini_name] = $keeps_current_value
                ? self::getOpcacheSetting($ini_name)
                : $to_change[$ini_name] ?? $required_value;
        }

        return $settings;
    }

    /**
     * @psalm-capabilities read-globals
     */
    private static function getOpcacheSetting(string $ini_name): string
    {
        return (string) ini_get("opcache.$ini_name");
    }

    /**
     * @psalm-mutation-free
     * @return array<string, int|string>
     */
    private function getEffectiveOpcacheSettings(): array
    {
        if ($this->enableJit) {
            return array_merge(self::REQUIRED_OPCACHE_SETTINGS, self::JIT_OPCACHE_SETTINGS);
        }

        return self::REQUIRED_OPCACHE_SETTINGS;
    }

    /**
     * @psalm-capabilities read-props|read-globals
     */
    private function getRequiredMemoryConsumption(): int
    {
        // Reserve for byte-codes
        $result = 256;

        // a higher setting than Psalm's is kept
        if ($this->enableJit) {
            $result += intdiv(
                max(
                    self::JIT_OPCACHE_SETTINGS['jit_buffer_size'],
                    self::toBytes(self::getOpcacheSetting('jit_buffer_size')),
                ),
                1024 * 1024,
            );
        }

        $result += max(
            self::REQUIRED_OPCACHE_SETTINGS['interned_strings_buffer'],
            (int) self::getOpcacheSetting('interned_strings_buffer'),
        );

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Composer\XdebugHandler\XdebugHandler;
use Override;
use Psalm\Internal\Cli\TestExitGuard;

use function array_merge;
use function array_splice;
use function assert;
use function count;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function implode;
use function in_array;
use function ini_get;
use function is_int;
use function pcntl_signal;
use function preg_replace;
use function proc_close;
use function proc_open;
use function sapi_windows_set_ctrl_handler;
use function strlen;
use function strtolower;
use function unlink;

use const SIGINT;
use const SIG_IGN;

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

    public function disableExtension(string $disabled_extension): void
    {
        $this->disabled_extensions[] = $disabled_extension;
    }

    /** @param list<non-empty-string> $disable_extensions */
    public function disableExtensions(array $disable_extensions): void
    {
        $this->disabled_extensions = array_merge($this->disabled_extensions, $disable_extensions);
    }

    /**
     * No type hint to allow xdebug-handler v1 and v2 usage
     *
     * @param bool $default
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ParameterTypeHint.MissingNativeTypeHint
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

        foreach ($this->getEffectiveOpcacheSettings() as $ini_name => $required_value) {
            $value = (string) ini_get("opcache.$ini_name");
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
            if ($value !== $required_value) {
                return true;
            }
        }

        $requiredMemoryConsumption = $this->getRequiredMemoryConsumption();

        if ((int)ini_get('opcache.memory_consumption') < $requiredMemoryConsumption) {
            return true;
        }

        return $default || $this->required;
    }

    private static function toBytes(string $value): int
    {
        if (strlen($value) === 0) {
            return 0;
        }

        $unit = strtolower($value[strlen($value) - 1]);

        if (in_array($unit, ['g', 'm', 'k'], true)) {
            $value = (int) $value;
        } else {
            $unit = '';
            $value = (int) $value;
        }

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
        if ($this->required && $this->tmpIni) {
            $regex = '/^\s*((?:zend_)?extension\s*=.*(' . implode('|', $this->disabled_extensions) . ').*)$/mi';
            $content = file_get_contents($this->tmpIni);
            assert($content !== false);

            $content = (string) preg_replace($regex, ';$1', $content);

            file_put_contents($this->tmpIni, $content);
        }

        $opcache_loaded = extension_loaded('opcache') || extension_loaded('Zend OPcache');

        // executed in the parent process (before restart)
        // if it wasn't loaded then we apparently don't have opcache installed and there's no point trying
        // to tweak it
        $additional_options = $opcache_loaded ? [] : ['-dzend_extension=opcache'];
        foreach ($this->getEffectiveOpcacheSettings() as $key => $value) {
            $additional_options []= "-dopcache.{$key}={$value}";
        }

        $requiredMemoryConsumption = $this->getRequiredMemoryConsumption();

        if ((int)ini_get('opcache.memory_consumption') < $requiredMemoryConsumption) {
            $additional_options []= "-dopcache.memory_consumption={$requiredMemoryConsumption}";
        }

        array_splice(
            $command,
            1,
            0,
            $additional_options,
        );
        assert(count($command) > 1);

        if (TestExitGuard::isArmed()) {
            $this->restartForTest($command);
        }

        parent::restart($command);
    }

    /**
     * As XdebugHandler, which doesn't tell the status it exits with: a shutdown function of the project may change it
     *
     * @param non-empty-list<string> $command
     */
    private function restartForTest(array $command): never
    {
        // the restarted process answers Ctrl-C: XdebugHandler::check() lets it handle the signal again
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGINT, SIG_IGN);
        } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(static function (int $_): void {
            });
        }

        $process = proc_open($command, [], $pipes);
        $exit_status = $process === false ? 255 : proc_close($process);
        @unlink((string) $this->tmpIni);

        TestExitGuard::setExitStatus($exit_status);
        exit($exit_status);
    }

    /**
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
     * @return positive-int
     */
    private function getRequiredMemoryConsumption(): int
    {
        // Reserve for byte-codes
        $result = 256;

        if ($this->enableJit) {
            $result += self::JIT_OPCACHE_SETTINGS['jit_buffer_size'] / 1024 / 1024;
        }

        if (isset(self::REQUIRED_OPCACHE_SETTINGS['interned_strings_buffer'])) {
            $result += self::REQUIRED_OPCACHE_SETTINGS['interned_strings_buffer'];
        }

        return $result;
    }
}

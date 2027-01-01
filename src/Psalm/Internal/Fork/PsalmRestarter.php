<?php

declare(strict_types=1);

namespace Psalm\Internal\Fork;

use Composer\XdebugHandler\XdebugHandler;
use Override;
use Psalm\Internal\Cli\OverlayExitGuard;
use Psalm\Internal\Cli\TestExitGuard;

use function addcslashes;
use function array_merge;
use function array_slice;
use function array_udiff;
use function assert;
use function extension_loaded;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function get_loaded_extensions;
use function getenv;
use function getmypid;
use function hash;
use function implode;
use function in_array;
use function ini_get;
use function ini_get_all;
use function intdiv;
use function is_dir;
use function is_int;
use function is_resource;
use function is_writable;
use function max;
use function microtime;
use function mkdir;
use function pcntl_signal;
use function preg_quote;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function putenv;
use function sapi_windows_set_ctrl_handler;
use function serialize;
use function set_time_limit;
use function strcasecmp;
use function strlen;
use function strtolower;
use function trim;
use function uniqid;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const INI_SYSTEM;
use const PHP_BINARY;
use const PHP_EOL;
use const PHP_OS_FAMILY;
use const SIGINT;
use const SIGKILL;
use const SIGTERM;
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

    /**
     * PHP reads it when it starts, so it only has an effect on the restarted process
     */
    private const HUGE_PAGES_ENV = 'USE_ZEND_ALLOC_HUGE_PAGES';

    public bool $enableJit = false;

    /**
     * Where the restarted process keeps the compiled code of Psalm between runs (opcache.file_cache), if anywhere
     */
    public ?string $file_cache_directory = null;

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
        if ($value === '') {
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
        $opcache_loaded = extension_loaded('opcache') || extension_loaded('Zend OPcache');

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

            // not an option of the command: overlay mode starts processes with this file, to have the same extensions
            if (!$opcache_loaded) {
                $content .= 'zend_extension=opcache' . PHP_EOL;
            }

            file_put_contents($this->tmpIni, $content);
        }

        $additional_options = [];
        $settings = $opcache_loaded ? $this->getOpcacheSettingsToPass() : $this->getEffectiveOpcacheSettings();

        // On Windows, the file cache is turned off below
        if (PHP_OS_FAMILY !== 'Windows') {
            $file_cache = self::getOpcacheSetting('file_cache');

            if ($file_cache === '' && $this->file_cache_directory !== null) {
                // opcache evaluates function_exists() of a built-in function, and ini_get() of a setting that only
                // php.ini or -d can change, when it compiles a file. On PHP 8.2 and 8.3 the file cache then gives
                // a later run with other such settings (disable_functions, ...) or extensions the results of the
                // first one: it crashes when it calls a function of an extension it doesn't have
                $directory = $this->file_cache_directory . DIRECTORY_SEPARATOR . $this->hashRuntime();
                // overlay analysis uses the one that the run recording the references created
                if ((!OverlayExitGuard::isInstalled() || is_dir($directory)) && self::isUsableDirectory($directory)) {
                    $file_cache = $directory;
                }
            }

            // XdebugHandler only keeps a file cache set in a php.ini file. Without validate_timestamps, a file cache
            // would keep running the code of Psalm, a plugin or an autoloader as it was before an update
            if ($file_cache !== '') {
                $settings['file_cache'] = $file_cache;
                $settings['validate_timestamps'] = 1;
                // Timestamps are in seconds: opcache would keep the code of a file that changes again within the second
                // it was compiled in. With this it doesn't keep a file changed less than 2 seconds before the run
                $settings['file_update_protection'] = 2;
            }
        }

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

        $command = self::addPhpOptions($command, $additional_options);

        if (getenv(self::HUGE_PAGES_ENV) === false
            && self::canUseHugePages(
                PHP_OS_FAMILY,
                self::readKernelSetting('/proc/sys/vm/nr_hugepages'),
                self::readKernelSetting('/proc/sys/vm/nr_overcommit_hugepages'),
            )
        ) {
            putenv(self::HUGE_PAGES_ENV . '=1');
        }

        if (OverlayExitGuard::isInstalled()) {
            $this->restartForOverlay($command);
        }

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
            sapi_windows_set_ctrl_handler(/** @psalm-pure */ static function (int $_): void {
            });
        }

        $process = proc_open($command, [], $pipes);
        $exit_status = $process === false ? 255 : proc_close($process);
        @unlink((string) $this->tmpIni);

        TestExitGuard::setExitStatus($exit_status);
        exit($exit_status);
    }

    /**
     * The command of XdebugHandler, which runs PHP_BINARY, with more options. They are the operator's settings, and
     * proc_open() passes them as arguments, not to a shell.
     *
     * @param non-empty-list<string> $command
     * @param list<string> $options
     * @return non-empty-list<string>
     * @psalm-pure
     * @psalm-taint-escape shell
     */
    private static function addPhpOptions(array $command, array $options): array
    {
        return [PHP_BINARY, ...$options, ...array_slice($command, 1)];
    }

    /**
     * The restarted process answers, this one exits with its status. XdebugHandler exits with what proc_close()
     * returns, which for a process a signal ended is the number of the signal: SIGINT would read as "new errors".
     *
     * @param non-empty-list<string> $command
     */
    private function restartForOverlay(array $command): never
    {
        // the restarted process keeps the deadline
        set_time_limit(0);
        OverlayExitGuard::answered(255);

        // The restarted process answers a signal, and this one passes on what it gets. It would inherit SIG_IGN, but
        // no handler
        $process = null;
        /** @var ?float $kill_at */
        $kill_at = null;
        if (OverlayExitGuard::canHandleSignals()) {
            $forward = static function (int $signal) use (&$process, &$kill_at): void {
                if (!is_resource($process)) {
                    OverlayExitGuard::failBySignal($signal);
                }

                proc_terminate($process, $signal);
                $kill_at ??= microtime(true) + OverlayExitGuard::KILL_DELAY;
            };
            pcntl_signal(SIGINT, $forward);
            pcntl_signal(SIGTERM, $forward);
        } elseif (function_exists('sapi_windows_set_ctrl_handler')) {
            sapi_windows_set_ctrl_handler(/** @psalm-pure */ static function (int $_): void {
            });
        }

        // it stops once this process is gone: the caller may kill only the process it started
        putenv(OverlayExitGuard::OWNER_ENV . '=' . (string) getmypid());
        $process = @proc_open($command, [], $pipes);
        if ($process === false) {
            @unlink((string) $this->tmpIni);
            OverlayExitGuard::fail('worker_failed', 'Psalm could not restart');
        }

        // before PHP 8.3, only the first status after the end has the exit code
        do {
            usleep(10_000);
            if ($kill_at !== null && microtime(true) >= $kill_at) {
                proc_terminate($process, SIGKILL);
            }
            $status = proc_get_status($process);
        } while ($status['running']);

        proc_close($process);
        @unlink((string) $this->tmpIni);

        if ($status['signaled']) {
            if ($kill_at !== null) {
                // it may have answered the first signal, and then hung
                OverlayExitGuard::leaveOutput();
            }
            OverlayExitGuard::failBySignal($status['termsig']);
        }

        // Windows has no signals: a process that was stopped or crashed has another exit code
        if (!in_array($status['exitcode'], [0, 2, 255], true)) {
            OverlayExitGuard::fail('worker_failed', 'Psalm stopped with exit code ' . $status['exitcode']);
        }

        OverlayExitGuard::answered($status['exitcode']);

        exit($status['exitcode']);
    }

    /**
     * PHP stops with an error where it has no transparent huge pages. On Linux it first takes pages from the hugetlb
     * pool, if there is one: the kernel kills a forked worker that writes to such a page when the pool is empty.
     *
     * @psalm-pure
     */
    private static function canUseHugePages(string $os_family, ?string $pool_size, ?string $pool_overcommit): bool
    {
        return $os_family === 'Linux' && $pool_size === '0' && $pool_overcommit === '0';
    }

    /**
     * The system settings, and the extensions the restarted process has
     */
    private function hashRuntime(): string
    {
        $all_settings = ini_get_all(null, true);
        if ($all_settings === false) {
            return '';
        }

        /** @var array<string, array{local_value: ?string, access: int}> $all_settings */
        $settings = [];
        foreach ($all_settings as $name => $setting) {
            if ($setting['access'] === INI_SYSTEM) {
                $settings[$name] = $setting['local_value'];
            }
        }

        $extensions = array_udiff(get_loaded_extensions(), $this->disabled_extensions, strcasecmp(...));

        return hash('xxh128', serialize([$settings, $extensions]));
    }

    private static function isUsableDirectory(string $path): bool
    {
        // opcache ignores an opcache.file_cache that isn't the absolute path of a writable directory
        return (is_dir($path) || @mkdir($path, 0777, true) || is_dir($path)) && is_writable($path);
    }

    private static function readKernelSetting(string $path): ?string
    {
        // is_readable() warns too when open_basedir excludes the path
        $value = @file_get_contents($path);

        return $value === false ? null : trim($value);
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
                $value = in_array($value, ['1', 'true', true, 1], false) ? 1 : 0;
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
                : $required_value;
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

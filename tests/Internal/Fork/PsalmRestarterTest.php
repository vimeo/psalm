<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Fork;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function dirname;
use function extension_loaded;
use function trim;
use function var_export;

use const PHP_BINARY;

final class PsalmRestarterTest extends TestCase
{
    private const REQUIRES_RESTART = '(fn(): bool => $this->requiresRestart(false))'
        . '->call(new \Psalm\Internal\Fork\PsalmRestarter(\'PSALM\')) ? \'restart\' : \'no restart\'';

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('Zend OPcache')) {
            $this->markTestSkipped('opcache is required to exercise the opcache settings check');
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string,array{string,bool}>
     */
    public static function provideJitValues(): iterable
    {
        yield 'bare off' => ['off', false];
        yield 'quoted off' => ['"off"', false];
        yield 'quoted uppercase OFF' => ['"OFF"', false];
        yield 'disable' => ['disable', false];
        yield '0' => ['0', false];
        yield 'quoted no' => ['"no"', false];
        yield 'quoted false' => ['"false"', false];
        yield 'tracing' => ['tracing', true];
        yield 'function' => ['function', true];
    }

    #[DataProvider('provideJitValues')]
    public function testRequiresRestartOnlyWhenJitIsOn(string $jit, bool $expectedRestart): void
    {
        $this->assertSame(
            $expectedRestart ? 'restart' : 'no restart',
            self::runWithOpcacheSettings(['jit' => $jit], self::REQUIRES_RESTART),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function provideOpcacheSettings(): iterable
    {
        yield 'the settings of Psalm' => [[], false];
        yield 'a bigger interned strings buffer' => [['interned_strings_buffer' => '128'], false];
        yield 'a smaller interned strings buffer' => [['interned_strings_buffer' => '32'], true];
        yield 'fewer accelerated files' => [['max_accelerated_files' => '10000'], true];
        yield 'the default log verbosity level' => [['log_verbosity_level' => '1'], false];
        yield 'a log verbosity level above the default' => [['log_verbosity_level' => '2'], true];
        yield 'too little memory for a bigger interned strings buffer' => [
            ['interned_strings_buffer' => '300', 'memory_consumption' => '512'],
            true,
        ];
    }

    /**
     * @param array<string, string> $settings
     */
    #[DataProvider('provideOpcacheSettings')]
    public function testRequiresRestartOnlyForASettingPsalmCantRunWith(array $settings, bool $expectedRestart): void
    {
        $this->assertSame(
            $expectedRestart ? 'restart' : 'no restart',
            self::runWithOpcacheSettings($settings, self::REQUIRES_RESTART),
        );
    }

    public function testTheRestartOnlyChangesTheSettingsPsalmCantRunWith(): void
    {
        $settings_to_change = '(function (): array { $this->enableJit = true; return $this->getOpcacheSettingsToChange(); })'
            . '->call(new \Psalm\Internal\Fork\PsalmRestarter(\'PSALM\'))';

        $this->assertSame(
            '{"enable_cli":1,"jit":1205,"jit_max_root_traces":100000}',
            self::runWithOpcacheSettings(
                [
                    'enable_cli' => '0',
                    'interned_strings_buffer' => '128',
                    'log_verbosity_level' => '1',
                    'jit' => 'off',
                    'jit_buffer_size' => '256M',
                    'jit_max_root_traces' => '1024',
                    'jit_max_side_traces' => '100000',
                    'jit_max_exit_counters' => '100000',
                    'jit_hot_loop' => '1',
                    'jit_hot_func' => '1',
                    'jit_hot_return' => '1',
                    'jit_hot_side_exit' => '1',
                    'jit_blacklist_root_trace' => '255',
                    'jit_blacklist_side_trace' => '255',
                ],
                'json_encode(' . $settings_to_change . ')',
            ),
        );
    }

    public function testTheRestartPassesEverySettingOfPsalmWithTheValuesThatAreFine(): void
    {
        $settings_to_pass = '(fn(): array => $this->getOpcacheSettingsToPass())'
            . '->call(new \Psalm\Internal\Fork\PsalmRestarter(\'PSALM\'))';

        $this->assertSame(
            '{"enable":1,"enable_cli":1,"validate_timestamps":0,"file_update_protection":0,"max_accelerated_files":"1000000","interned_strings_buffer":"128","optimization_level":"0x7FFEBFFF","preload":"","log_verbosity_level":"1","save_comments":1,"restrict_api":"","jit":"off"}',
            self::runWithOpcacheSettings(
                [
                    'validate_timestamps' => '1',
                    'interned_strings_buffer' => '128',
                    'log_verbosity_level' => '1',
                ],
                'json_encode(' . $settings_to_pass . ')',
            ),
        );
    }

    /**
     * Prints an expression in a PHP process with Psalm's opcache settings, changed by the given ones
     *
     * @param array<string, string> $settings
     */
    private static function runWithOpcacheSettings(array $settings, string $expression): string
    {
        $settings += [
            'enable' => '1',
            'enable_cli' => '1',
            'validate_timestamps' => '0',
            'file_update_protection' => '0',
            'max_accelerated_files' => '1000000',
            'interned_strings_buffer' => '64',
            'optimization_level' => '0x7FFEBFFF',
            'preload' => '',
            'log_verbosity_level' => '0',
            'save_comments' => '1',
            'restrict_api' => '',
            'memory_consumption' => '512',
            'jit' => 'off',
        ];

        $options = [];
        foreach ($settings as $name => $value) {
            $options[] = '-dopcache.' . $name . '=' . $value;
        }

        $autoload = var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true);
        $process = new Process([PHP_BINARY, ...$options, '-r', "require $autoload; echo $expression;"]);
        $process->mustRun();

        return trim($process->getOutput());
    }
}

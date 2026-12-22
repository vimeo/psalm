<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal;

use Fidry\CpuCoreCounter\CpuCoreCounter;
use Fidry\CpuCoreCounter\Finder\DummyCpuCoreFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Cli\Psalm;
use Psalm\Tests\TestConfig;

use function extension_loaded;
use function function_exists;
use function max;

final class CliThreadsTest extends TestCase
{
    /**
     * @return iterable<string,array{int,array<string,mixed>,?int}>
     * @psalm-pure
     */
    public static function provideScanThreads(): iterable
    {
        yield '--threads applies to scan' => [3, ['threads' => '3'], null];
        yield '--scan-threads beats --threads' => [2, ['threads' => '3', 'scan-threads' => '2'], null];
        yield '--threads beats --debug' => [3, ['threads' => '3', 'debug' => false], null];
        yield '--threads beats config scanThreads' => [3, ['threads' => '3'], 5];
        yield 'config scanThreads' => [5, [], 5];
        yield '--debug beats config scanThreads' => [1, ['debug' => false], 5];
        yield '--threads=auto is the default' => [5, ['threads' => 'auto'], 5];
        yield '--scan-threads=auto ignores --threads' => [5, ['threads' => '3', 'scan-threads' => 'auto'], 5];
        yield '--debug beats --scan-threads=auto' => [1, ['scan-threads' => 'auto', 'debug' => false], 5];
    }

    /**
     * @param array<string,mixed> $options
     */
    #[DataProvider('provideScanThreads')]
    public function testGetThreadsForScan(int $expected, array $options, ?int $config_scan_threads): void
    {
        $config = new TestConfig();
        $config->scan_threads = $config_scan_threads !== null ? max(1, $config_scan_threads) : null;

        $can_fork = extension_loaded('pcntl') && extension_loaded('posix') && function_exists('pcntl_fork');

        // without forking support Psalm runs single-threaded whatever the options say
        $this->assertSame($can_fork ? $expected : 1, Psalm::getThreads($options, $config, true));
    }

    /**
     * @return iterable<string,array{int,array<string,mixed>,?int}>
     * @psalm-pure
     */
    public static function provideAnalysisThreads(): iterable
    {
        yield '--threads' => [3, ['threads' => '3'], 5];
        yield '--threads=auto is the default' => [5, ['threads' => 'auto'], 5];
        yield '--debug beats --threads=auto' => [1, ['threads' => 'auto', 'debug' => false], 5];
    }

    /**
     * @param array<string,mixed> $options
     */
    #[DataProvider('provideAnalysisThreads')]
    public function testGetThreadsForAnalysis(int $expected, array $options, ?int $config_threads): void
    {
        $config = new TestConfig();
        $config->threads = $config_threads !== null ? max(1, $config_threads) : null;

        $can_fork = extension_loaded('pcntl') && extension_loaded('posix') && function_exists('pcntl_fork');

        $this->assertSame($can_fork ? $expected : 1, Psalm::getThreads($options, $config, false));
    }

    /**
     * @param array<string,mixed> $options
     * @param ?non-empty-string $config_relative_threads
     * @param list<string> $notices
     */
    #[DataProvider('provideThreadsOnAHostWithACpuQuota')]
    public function testThreadsOnAHostOf14CpusWithAQuotaOf4(
        int $expected,
        array $options,
        ?string $config_relative_threads,
        array $notices,
    ): void {
        if (!extension_loaded('pcntl') || !extension_loaded('posix') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Psalm runs single-threaded without forking support');
        }

        $config = new TestConfig();
        $config->relative_threads = $config_relative_threads;
        $config->relative_scan_threads = $config_relative_threads;
        $config->config_warnings = [];
        $counter = new CpuCoreCounter([new DummyCpuCoreFinder(14)], new DummyCpuCoreFinder(4));

        $this->assertSame($expected, Psalm::getThreads($options, $config, false, $counter));
        $this->assertSame($expected, Psalm::getThreads($options, $config, true, $counter));
        $this->assertSame($notices, $config->config_warnings);
    }

    /**
     * @return iterable<string,array{int,array<string,mixed>,?non-empty-string,list<string>}>
     * @psalm-pure
     */
    public static function provideThreadsOnAHostWithACpuQuota(): iterable
    {
        $limited = ': limited by a CPU limit (14 CPUs detected)';

        yield 'auto' => [4, [], null, ['Using 4 threads' . $limited]];
        yield 'a percentage of auto, rounded down' => [2, ['threads' => '60%'], null, ['Using 2 threads for 60%' . $limited]];
        yield 'a number is taken as is' => [8, ['threads' => '8'], '-1', []];
        yield 'config' => [2, [], '50%', ['Using 2 threads for 50%' . $limited]];
        yield '--threads beats config' => [3, ['threads' => '-1'], '50%', ['Using 3 threads for -1' . $limited]];
        yield 'at least one when fewer than auto' => [1, ['threads' => '-4'], null, ['Using 1 thread for -4: only 4 CPUs are available']];
        yield 'at least one of a percentage' => [1, ['threads' => '10%'], null, ['Using 1 thread for 10%: 10% of 4 CPUs is less than one']];
    }

    public function testTheScanAndTheAnalysisReadTheirOwnRelativeConfigSetting(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Psalm runs single-threaded without forking support');
        }

        $config = new TestConfig();
        $config->relative_threads = '50%';
        $config->relative_scan_threads = '-1';
        $config->config_warnings = [];
        $counter = new CpuCoreCounter([new DummyCpuCoreFinder(14)], new DummyCpuCoreFinder(4));

        $this->assertSame(2, Psalm::getThreads([], $config, false, $counter));
        $this->assertSame(3, Psalm::getThreads([], $config, true, $counter));
    }

    public function testAutoDetectsTheThreadsWithoutAConfigSetting(): void
    {
        $config = new TestConfig();

        foreach ([false, true] as $for_scan) {
            $this->assertSame(
                Psalm::getThreads([], $config, $for_scan),
                Psalm::getThreads(['threads' => 'auto', 'scan-threads' => 'auto'], $config, $for_scan),
            );
        }
    }
}

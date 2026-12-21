<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use LanguageServerProtocol\MessageType;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Cli\LanguageServer;
use Psalm\Internal\Cli\Psalm;
use Psalm\Internal\CliUtils;
use Symfony\Component\Filesystem\Filesystem;

use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

final class LanguageServerOptionsTest extends TestCase
{
    private string $cache_directory;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-server-cache-', true);
    }

    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->cache_directory);

        parent::tearDown();
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('provideBoolOptions')]
    public function testABoolOption(array $args, bool $default, bool $expected): void
    {
        $options = CliUtils::getOptions($args, [], LanguageServer::LONG_OPTIONS);

        $this->assertSame($expected, LanguageServer::getBoolOption($options, 'in-memory', $default));
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     * @psalm-pure
     */
    public static function provideBoolOptions(): iterable
    {
        yield 'not given, off by default' => [[], false, false];
        yield 'not given, on by default' => [[], true, true];
        yield 'without a value' => [['--in-memory'], false, true];
        yield 'true' => [['--in-memory=true'], false, true];
        yield '1' => [['--in-memory=1'], false, true];
        yield 'False' => [['--in-memory=False'], true, false];
        yield '0' => [['--in-memory=0'], true, false];
        yield 'not a boolean, off by default' => [['--in-memory=abc'], false, false];
        yield 'not a boolean, on by default' => [['--in-memory=abc'], true, true];
        yield 'given twice' => [['--in-memory=true', '--in-memory=true'], false, false];
    }

    public function testVerboseSendsTheLogMessages(): void
    {
        $config = $this->loadConfig();
        $options = CliUtils::getOptions(['--verbose'], [], LanguageServer::LONG_OPTIONS);

        $this->assertSame(
            MessageType::LOG,
            LanguageServer::createClientConfiguration($options, $config)->logLevel,
        );
        $this->assertSame(
            MessageType::INFO,
            LanguageServer::createClientConfiguration([], $config)->logLevel,
        );
    }

    public function testEveryFeatureHasItsOption(): void
    {
        $features = [
            'enable-autocomplete' => 'provideCompletion',
            'enable-code-actions' => 'provideCodeActions',
            'enable-provide-definition' => 'provideDefinition',
            'enable-provide-diagnostics' => 'provideDiagnostics',
            'enable-provide-document-symbols' => 'provideDocumentSymbols',
            'enable-provide-hover' => 'provideHover',
            'enable-provide-signature-help' => 'provideSignatureHelp',
        ];
        $config = $this->loadConfig();

        foreach ($features as $option => $property) {
            $configuration = LanguageServer::createClientConfiguration([$option => 'false'], $config);

            foreach ($features as $other_property) {
                $this->assertSame($other_property !== $property, $configuration->{$other_property}, $option);
            }

            $this->assertFalse($configuration->hideWarnings);
        }

        $this->assertTrue(
            LanguageServer::createClientConfiguration(['show-diagnostic-warnings' => 'false'], $config)->hideWarnings,
        );
    }

    public function testTheCompiledCodeOfPsalmOutlivesTheCachesTheServerClears(): void
    {
        $config = $this->loadConfig();
        $config->cache_directory = $this->cache_directory;
        $compiled = $this->cache_directory . DIRECTORY_SEPARATOR . Psalm::FILE_CACHE_SUBDIRECTORY;
        $storage = $this->cache_directory . DIRECTORY_SEPARATOR . 'file_cache';

        foreach ([$compiled, $storage] as $directory) {
            mkdir($directory . DIRECTORY_SEPARATOR . 'hash', 0777, true);
            file_put_contents($directory . DIRECTORY_SEPARATOR . 'hash' . DIRECTORY_SEPARATOR . 'entry', '');
        }

        LanguageServer::clearCache($config);

        $this->assertFileExists($compiled . DIRECTORY_SEPARATOR . 'hash' . DIRECTORY_SEPARATOR . 'entry');
        $this->assertDirectoryDoesNotExist($storage);
    }

    private function loadConfig(): Config
    {
        return Config::loadFromXML(
            __DIR__,
            '<?xml version="1.0"?><psalm><projectFiles><directory name="." /></projectFiles></psalm>',
        );
    }
}

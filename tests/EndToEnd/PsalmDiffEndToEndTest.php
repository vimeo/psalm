<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use function array_column;
use function assert;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function flock;
use function fopen;
use function glob;
use function hash;
use function in_array;
use function json_decode;
use function touch;
use function trim;
use function unlink;

use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const PHP_BINARY;

final class PsalmDiffEndToEndTest extends PsalmEndToEndTestCase
{
    public function testDiffReusesUnchangedFilesAndRecoversFromAnInvalidCache(): void
    {
        $this->configureProject();
        file_put_contents(self::$tmpDir . '/src/Untouched.php', '<?php function untouched(): int { return 1; }');
        $full = $this->runDiffProfile(false, 2);
        $this->assertSame($full, $this->runDiffProfile(true, 2));
        $this->assertSame($full, $this->runDiffProfile(true, 0));

        $locks = glob(self::$tmpDir . '/cache/*/diff/analysis.lock');
        $this->assertIsArray($locks);
        $this->assertCount(1, $locks);
        $lock = fopen($locks[0], 'rb');
        $this->assertIsResource($lock);
        try {
            $this->assertTrue(flock($lock, LOCK_EX));
            $this->assertSame($full, $this->runDiffProfile(true, 2));
        } finally {
            fclose($lock);
        }

        $records = glob(self::$tmpDir . '/cache/*/diff/file_reference/*/' . hash('xxh128', 'issues'));
        $this->assertIsArray($records);
        $this->assertCount(1, $records);
        file_put_contents($records[0], 'incomplete');
        $this->assertSame($full, $this->runDiffProfile(true, 2));
        $this->assertSame($full, $this->runDiffProfile(true, 0));

        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $original_mtime = filemtime($file);
        $this->assertIsInt($original_mtime);
        file_put_contents($file, '<?php function changed(): int { return "bad"; }');
        $this->assertTrue(touch($file, $original_mtime));
        $changed = $this->runDiffProfile(true, 1);
        $this->assertSame($changed, $this->runDiffProfile(false, 2));
        file_put_contents($file, '<?php function changed(): int { return 1; }');
        $this->assertSame('[]', $this->runDiffProfile(true, 1));

        // The previous report must drop a diagnostic when its file disappears.
        file_put_contents($file, '<?php function changed(): int { return "bad"; }');
        $this->assertSame($changed, $this->runDiffProfile(true, 1));
        unlink($file);
        $this->assertSame('[]', $this->runDiffProfile(true, 1));
        $this->assertSame('[]', $this->runDiffProfile(false, 1));
        $this->assertSame('[]', $this->runDiffProfile(true, 0));
    }

    public function testDiffTracksLegacyPluginsWithoutConfiguration(): void
    {
        $this->configureProject(
            '<plugins><pluginClass class="Acme\SampleProject\LegacyPlugin"/>'
                . '<plugin filename="legacy.php"/></plugins>',
        );
        file_put_contents(self::$tmpDir . '/src/LegacyPlugin.php', <<<'PHP_SOURCE'
            <?php
            namespace Acme\SampleProject;

            use Psalm\Plugin\PluginEntryPointInterface;
            use Psalm\Plugin\RegistrationInterface;
            use SimpleXMLElement;

            final class LegacyPlugin implements PluginEntryPointInterface
            {
                #[\Override]
                public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
                {
                }
            }
            PHP_SOURCE);
        $plugin = self::$tmpDir . '/legacy.php';
        file_put_contents($plugin, '<?php final class LegacyFilePlugin {}');

        $full = $this->runDiffProfile(false, 2);
        $this->assertSame($full, $this->runDiffProfile(true, 2));
        $this->assertSame($full, $this->runDiffProfile(true, 0));
        file_put_contents($plugin, "\n// Updated plugin\n", FILE_APPEND);
        $this->assertSame($full, $this->runDiffProfile(true, 2));
        $this->assertSame($full, $this->runDiffProfile(true, 0));
    }

    public function testDiffInvalidatesFilesWhenPluginFingerprintsChange(): void
    {
        $this->configureProject('<plugins><pluginClass class="Acme\SampleProject\DiffTestPlugin"/></plugins>');
        file_put_contents(self::$tmpDir . '/src/FileWithErrors.php', '<?php class FingerprintTarget {}');
        file_put_contents(
            self::$tmpDir . '/src/Dependent.php',
            '<?php function dependent(FingerprintTarget $value): FingerprintTarget { return $value; }',
        );
        file_put_contents(self::$tmpDir . '/src/DiffTestPlugin.php', <<<'PLUGIN'
            <?php

            namespace Acme\SampleProject;

            use Psalm\CodeLocation;
            use Psalm\Issue\ForbiddenCode;
            use Psalm\IssueBuffer;
            use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
            use Psalm\Plugin\PluginEntryPointInterface;
            use Psalm\Plugin\RegistrationInterface;
            use RuntimeException;
            use SimpleXMLElement;

            final class DiffTestPlugin implements PluginEntryPointInterface,
                AfterCodebasePopulatedInterface, AfterFileAnalysisInterface
            {
                public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
                {
                    $registration->registerHooksFromClass(self::class);
                }

                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                {
                    // another path than the scan's, as `__DIR__ . '/FileWithErrors.php'` is on Windows
                    $file = __DIR__ . '/../src/FileWithErrors.php';
                    $value = getenv('PSALM_PARITY_TEST_STATE');
                    $event->registerFileAnalysisFingerprints(self::class, $value === false ? [] : [$file => $value]);
                    $event->registerFileAnalysisFingerprints(self::class . ':constant', [$file => 'fixed']);
                }

                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
                {
                    $source = $event->getStatementsSource();
                    $value = getenv('PSALM_PARITY_TEST_STATE');
                    if ($value === false || basename($source->getFilePath()) !== 'FileWithErrors.php') {
                        return;
                    }
                    if ($value === 'fail') {
                        throw new RuntimeException('Test worker failure');
                    }

                    IssueBuffer::maybeAdd(new ForbiddenCode(
                        'External rule: ' . $value,
                        new CodeLocation($source, $event->getStmts()[0]),
                    ));
                }
            }
            PLUGIN);

        $initial = $this->runDiffProfile(true, 3);
        $this->assertSame($initial, $this->runDiffProfile(true, 0));

        $first = ['PSALM_PARITY_TEST_STATE' => 'first'];
        $added = $this->runDiffProfile(true, 2, $first);
        $this->assertStringContainsString('External rule: first', $added);
        $this->assertSame($added, $this->runDiffProfile(true, 0, $first));

        $second = ['PSALM_PARITY_TEST_STATE' => 'second'];
        $changed = $this->runDiffProfile(true, 2, $second);
        $this->assertStringContainsString('External rule: second', $changed);
        $this->assertStringNotContainsString('External rule: first', $changed);
        $this->assertSame($changed, $this->runDiffProfile(true, 0, $second));

        $this->assertSame($initial, $this->runDiffProfile(true, 2));
        $this->assertSame($initial, $this->runDiffProfile(true, 0));
        $this->assertSame($changed, $this->runDiffProfile(false, 3, $second));

        if (extension_loaded('pcntl')) {
            file_put_contents(
                self::$tmpDir . '/src/OtherDependent.php',
                '<?php function otherDependent(FingerprintTarget $v): FingerprintTarget { return $v; }',
            );
            $this->runDiffProfile(true, 4);
            $failed = self::newProcess([
                PHP_BINARY,
                $this->psalm,
                '--diff',
                '--no-progress',
                '--threads=2',
                '--scan-threads=1',
                '--output-format=json',
            ], self::$tmpDir, self::agentEnvVarsToUnset() + ['PSALM_PARITY_TEST_STATE' => 'fail']);
            $this->assertNotContains($failed->run(), [0, 2]);
            $this->assertStringContainsString('Test worker failure', $failed->getErrorOutput());

            $this->assertSame($initial, $this->runDiffProfile(true, 4));
            $this->assertSame($initial, $this->runDiffProfile(true, 0));
        }
    }

    public function testDiffPreservesUnusedIssueHandlerDiagnostics(): void
    {
        $this->configureProject(
            '<forbiddenFunctions><function name="strlen"/></forbiddenFunctions>'
            . '<issueHandlers><ForbiddenCode><errorLevel type="suppress">'
            . '<file name="src/FileWithErrors.php"/></errorLevel></ForbiddenCode></issueHandlers>',
        );
        $suppressed = self::$tmpDir . '/src/FileWithErrors.php';
        $unrelated = self::$tmpDir . '/src/Other.php';
        file_put_contents($suppressed, '<?php function suppressed(): int { return strlen("test"); }');
        file_put_contents($unrelated, '<?php function other(): int { return 1; }');

        $full = $this->runDiffProfile(false, 2);
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $full);
        $this->assertSame($full, $this->runDiffProfile(true, 2));
        $this->assertSame($full, $this->runDiffProfile(true, 0));

        file_put_contents($unrelated, '<?php function other(): int { return 2; }');
        $this->assertSame($full, $this->runDiffProfile(true, 1));

        file_put_contents($suppressed, '<?php function suppressed(): int { return 4; }');
        $changed = $this->runDiffProfile(true, 1);
        $this->assertStringContainsString('UnusedIssueHandlerSuppression', $changed);
        $this->assertSame($this->runDiffProfile(false, 2), $changed);
        $this->assertSame($changed, $this->runDiffProfile(true, 0));

        file_put_contents($suppressed, '<?php function suppressed(): int { return strlen("test"); }');
        $this->assertSame($full, $this->runDiffProfile(true, 1));
    }

    private function configureProject(string $plugins = ''): void
    {
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            '<psalm phpVersion="8.5" runTaintAnalysis="false" findUnusedCode="false" cacheDirectory="cache">'
                . '<projectFiles><directory name="src"/></projectFiles>' . $plugins . '</psalm>',
        );
    }

    /** @param array<string, string> $env */
    private function runDiffProfile(bool $diff, int $expected_files, array $env = []): string
    {
        $profile = self::$tmpDir . '/diff-profile.json';
        $process = self::newProcess([
            PHP_BINARY,
            $this->psalm,
            '--no-progress',
            '--threads=1',
            '--scan-threads=1',
            '--output-format=json',
            '--profile=' . $profile,
            $diff ? '--diff' : '--no-diff',
        ], self::$tmpDir, self::agentEnvVarsToUnset() + $env);
        $status = $process->run();
        $this->assertContains($status, [0, 2], $process->getErrorOutput());
        $this->assertFileExists($profile);

        $contents = file_get_contents($profile);
        unlink($profile);
        assert($contents !== false);
        /** @var array{totals: array{files_analyzed: int}} $data */
        $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($expected_files, $data['totals']['files_analyzed']);

        $output = trim($process->getOutput());
        /** @var list<array{severity: string}> $issues */
        $issues = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(in_array('error', array_column($issues, 'severity'), true) ? 2 : 0, $status);
        return $output;
    }
}

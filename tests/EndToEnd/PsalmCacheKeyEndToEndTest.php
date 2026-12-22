<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Tests\Config\Plugin\FactsPlugin;

use function file_put_contents;
use function filemtime;
use function json_decode;
use function mkdir;
use function sort;
use function sys_get_temp_dir;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * A run on a warm cache gives the answer of a run without a cache, whatever PHP the runs before it were given
 */
final class PsalmCacheKeyEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-cache-key-' . uniqid('', true);
        mkdir($this->project . '/src', 0o777, true);
    }

    #[Override]
    public function tearDown(): void
    {
        Config::removeCacheDirectory($this->project);

        parent::tearDown();
    }

    public function testACacheOfARuntimeWithOtherDisabledFunctionsIsNotRead(): void
    {
        $this->writeConfig();
        file_put_contents(
            $this->project . '/src/A.php',
            "<?php\n\nif (!function_exists('phpinfo')) {\n    final class A { public const VALUE = 'polyfill'; }\n"
                . "} else {\n    final class A { public const VALUE = 123; }\n}\n",
        );
        file_put_contents($this->project . '/src/b.php', "<?php\n\nfunction value(): int\n{\n    return A::VALUE;\n}\n");

        $this->psalm([]);

        $this->assertWarmIsCold([], ['-d', 'disable_functions=phpinfo']);
    }

    public function testAChangedFileOfAPluginDirectoryIsSeen(): void
    {
        $this->writeConfig('<plugins><plugin filename="tools/Deprecator.php"/></plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace App;\n\nfinal class A {}\n");
        file_put_contents($this->project . '/src/b.php', "<?php\n\nnew \\App\\A();\n");
        mkdir($this->project . '/tools');
        file_put_contents(
            $this->project . '/tools/Deprecator.php',
            <<<'PHP'
                <?php

                use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
                use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;

                require_once __DIR__ . '/Deprecation.php';

                final class Deprecator implements AfterClassLikeVisitInterface
                {
                    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
                    {
                        $event->getStorage()->deprecated = Deprecation::DEPRECATED;
                    }
                }
                PHP,
        );
        $this->writeDeprecation('true');

        $this->psalm([]);
        // within the second of the previous write
        $this->writeDeprecation('false');

        $this->assertWarmIsCold([]);
    }

    public function testAChangedInputOfAPluginIsSeen(): void
    {
        $facts = $this->project . '/facts/deprecated.txt';
        $this->writeFactsProject();
        $before = $this->psalm([]);

        // the size and the modification time stay
        $modified = (int) filemtime($facts);
        file_put_contents($facts, 'App\A');
        touch($facts, $modified);

        $this->assertNotSame($before, $this->psalm(['--no-cache']));
        $this->assertWarmIsCold([]);
    }

    public function testANewInputOfAPluginIsSeen(): void
    {
        $this->writeFactsProject();
        $before = $this->psalm([]);

        file_put_contents($this->project . '/facts/new.txt', 'App\A');

        $this->assertNotSame($before, $this->psalm(['--no-cache']));
        $this->assertWarmIsCold([]);
    }

    /** A plugin that reads which classes are deprecated in facts/*.txt, where App\A is not */
    private function writeFactsProject(): void
    {
        $this->writeConfig('<plugins>' . FactsPlugin::DECLARATION . '</plugins>');
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace App;\n\nfinal class A {}\n");
        file_put_contents($this->project . '/src/b.php', "<?php\n\nnew \\App\\A();\n");
        mkdir($this->project . '/facts');
        file_put_contents($this->project . '/facts/deprecated.txt', 'App\B');
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     */
    private function assertWarmIsCold(array $args, array $php_options = []): void
    {
        $this->assertSame($this->psalm([...$args, '--no-cache'], $php_options), $this->psalm($args, $php_options));
    }

    /** The file of a plugin directory, beside its entry file, that decides what the plugin does */
    private function writeDeprecation(string $deprecated): void
    {
        file_put_contents(
            $this->project . '/tools/Deprecation.php',
            "<?php\n\nfinal class Deprecation\n{\n    public const DEPRECATED = $deprecated;\n}\n",
        );
    }

    private function writeConfig(string $elements = ''): void
    {
        file_put_contents(
            $this->project . '/psalm.xml',
            <<<XML
                <?xml version="1.0"?>
                <psalm
                    errorLevel="1"
                    resolveFromConfigFile="true"
                    cacheDirectory="cache"
                    findUnusedCode="false"
                    runTaintAnalysis="false"
                    xmlns="https://getpsalm.org/schema/config"
                >
                    <projectFiles><directory name="src"/></projectFiles>
                    $elements
                </psalm>
                XML,
        );
    }

    /**
     * @param list<string> $args
     * @param list<string> $php_options
     * @return list<string> the issues, sorted
     */
    private function psalm(array $args, array $php_options = []): array
    {
        $process = self::newProcess(
            [
                PHP_BINARY,
                ...$php_options,
                $this->psalm,
                '-c=' . $this->project . '/psalm.xml',
                '--no-progress',
                '--output-format=json',
                '--threads=1',
                ...$args,
            ],
            null,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $output = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($output, $process->getErrorOutput());

        $issues = [];
        /** @var array{type: string, file_name: string, line_from: int, message: string} $issue */
        foreach ($output as $issue) {
            $issues[] = $issue['type'] . ' ' . $issue['file_name'] . ':' . $issue['line_from'] . ' ' . $issue['message'];
        }
        sort($issues);

        return $issues;
    }
}

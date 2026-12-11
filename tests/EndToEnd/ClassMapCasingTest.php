<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function array_map;
use function assert;
use function dirname;
use function file_put_contents;
use function glob;
use function is_dir;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

use const GLOB_BRACE;

/**
 * Runs Psalm on a project whose library declares a class in one casing and refers to it in another. Composer's class
 * map only knows the declared casing.
 */
final class ClassMapCasingTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project_dir;

    #[Override]
    protected function setUp(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'PsalmClassMapCasing_');
        assert($tmp !== false);
        unlink($tmp);
        mkdir($tmp);
        $this->project_dir = (string) realpath($tmp);

        $this->write('composer.json', <<<'JSON'
            {
                "autoload": {
                    "classmap": ["lib/"],
                    "psr-4": {"Acme\\": "src/"}
                }
            }
            JSON);
        $this->write('psalm.xml', <<<'XML'
            <?xml version="1.0"?>
            <psalm errorLevel="1" runTaintAnalysis="false" findUnusedCode="false" resolveFromConfigFile="true"
                xmlns="https://getpsalm.org/schema/config">
                <projectFiles><directory name="src"/></projectFiles>
            </psalm>
            XML);
        $this->write('lib/ANetBase.php', <<<'PHP'
            <?php
            namespace Lib;

            class ANetBase {}
            PHP);
        // scanned before the controller, which refers to its parent in another casing
        $this->write('lib/Request.php', <<<'PHP'
            <?php
            namespace Lib;

            class Request extends ANetBase {}
            PHP);
        $this->write('lib/Z/Controller.php', <<<'PHP'
            <?php
            namespace Lib\Z;

            use Lib\AnetBase;

            class Controller
            {
                public function __construct(AnetBase $request) {}
            }
            PHP);
    }

    #[Override]
    protected function tearDown(): void
    {
        self::removeDirectory($this->project_dir);
    }

    public function testAClassFoundUnderItsDeclaredCasingAfterAnotherCasingWasNotFound(): void
    {
        $result = $this->analyse(<<<'PHP'
            <?php
            namespace Acme;

            use Lib\Request;
            use Lib\Z\Controller;

            final class Example
            {
                public function send(Request $request): Controller
                {
                    return new Controller($request);
                }
            }
            PHP);

        self::assertStringContainsString('No errors found!', $result['STDOUT']);
    }

    public function testAClassReferredToOnlyInAnotherCasingIsUndefined(): void
    {
        $result = $this->analyse(<<<'PHP'
            <?php
            namespace Acme;

            final class Example
            {
                public function make(): object
                {
                    return new \Lib\AnetBase();
                }
            }
            PHP, true);

        self::assertStringContainsString('UndefinedClass', $result['STDOUT']);
        self::assertStringContainsString('Lib\AnetBase does not exist', $result['STDOUT']);
    }

    public function testAnotherCasingOfAClassFoundUnderItsDeclaredCasingIsInvalid(): void
    {
        $result = $this->analyse(<<<'PHP'
            <?php
            namespace Acme;

            final class Example
            {
                public function make(\Lib\Request $request): object
                {
                    return new \Lib\AnetBase();
                }
            }
            PHP, true);

        self::assertStringContainsString('InvalidClass', $result['STDOUT']);
        self::assertStringNotContainsString('MissingDependency', $result['STDOUT']);
    }

    private function write(string $path, string $contents): void
    {
        $path = $this->project_dir . '/' . $path;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * @return array{STDOUT: string, STDERR: string, CODE: int|null}
     */
    private function analyse(string $example, bool $should_fail = false): array
    {
        $this->write('src/Example.php', $example);

        (new Process(['composer', 'dump-autoload', '--no-plugins'], $this->project_dir, null, null, 120))->mustRun();

        return $this->runPsalm(['--no-cache', '--threads=1'], $this->project_dir, $should_fail, false);
    }

    private static function removeDirectory(string $dir): void
    {
        foreach (array_map('strval', (array) glob($dir . '/{,.}[!.]*', GLOB_BRACE)) as $entry) {
            if (is_dir($entry)) {
                self::removeDirectory($entry);
            } else {
                unlink($entry);
            }
        }

        rmdir($dir);
    }
}

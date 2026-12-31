<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function file_put_contents;
use function is_dir;
use function mkdir;

use const PHP_BINARY;

/**
 * What functions a file can call does not depend on the order Psalm populates the files in: neither when the
 * files require each other, nor when the function is reached through a class the file references (see #18381).
 */
final class FileDeclarationsOrderEndToEndTest extends TestCase
{
    use PsalmRunnerTrait;

    private string $project;

    #[Override]
    public function setUp(): void
    {
        $this->project = TemporaryDirectory::create('PsalmFileDeclarationsOrderTest_');
        file_put_contents($this->project . '/psalm.xml', '<?xml version="1.0"?>
            <psalm errorLevel="1" findUnusedCode="false" cacheDirectory="' . $this->project . '/cache">
                <projectFiles><directory name="src" /></projectFiles>
            </psalm>');
    }

    #[Override]
    public function tearDown(): void
    {
        (new Filesystem())->remove($this->project);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideFirstFileOfIncludeCycle(): iterable
    {
        yield 'the file whose name comes first' => ['a.php'];
        yield 'the file whose name comes last' => ['z.php'];
    }

    #[DataProvider('provideFirstFileOfIncludeCycle')]
    public function testFunctionOfAFileInAnIncludeCycleIsKnown(string $first_file): void
    {
        $this->writeFiles([
            $first_file => "<?php\nrequire_once __DIR__ . '/b.php';\nrequire_once __DIR__ . '/c.php';\n",
            'b.php' => "<?php\nrequire_once __DIR__ . '/" . $first_file . "';\n\nfunction b(): void\n{\n    d();\n    echo D_VALUE;\n}\n",
            'c.php' => "<?php\nrequire_once __DIR__ . '/d.php';\n",
            'd.php' => "<?php\nconst D_VALUE = 1;\nfunction d(): void\n{\n}\n",
        ]);

        $this->assertNoIssues();
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function provideDirectoryOfTheReferencingFile(): iterable
    {
        yield 'a directory that comes after the files' => ['zblocks'];
        yield 'a directory that comes before the files' => ['ablocks'];
    }

    #[DataProvider('provideDirectoryOfTheReferencingFile')]
    public function testFunctionOfAClassReferencedThroughAnotherClassIsKnown(string $directory): void
    {
        $this->writeFiles([
            'block-supports.php' => "<?php\nfinal class BlockSupports\n{\n    public static ?string \$current = null;\n}\n"
                . "const PREFIX = 'block';\nfunction wrapper_attributes(): string\n{\n    return '';\n}\n",
            'block.php' => "<?php\nfinal class Block\n{\n    public function render(): string\n    {\n"
                . "        BlockSupports::\$current = null;\n\n        return wrapper_attributes();\n    }\n}\n",
            $directory . '/avatar.php' => "<?php\n/** @param Block \$block */\nfunction render_avatar(\$block): string\n{\n"
                . "    return PREFIX . wrapper_attributes();\n}\n",
        ]);

        $this->assertNoIssues();
    }

    /**
     * @param array<string, string> $files by their path under src
     */
    private function writeFiles(array $files): void
    {
        $cache = $this->project . '/cache';
        if (is_dir($cache)) {
            (new Filesystem())->remove($cache);
        }

        foreach ($files as $path => $contents) {
            $full_path = $this->project . '/src/' . $path;
            $directory = dirname($full_path);
            if (!is_dir($directory)) {
                mkdir($directory, 0777, true);
            }
            file_put_contents($full_path, $contents);
        }
    }

    private function assertNoIssues(): void
    {
        $process = self::newProcess(
            [PHP_BINARY, $this->psalm, '--no-cache', '--no-progress', '--threads=1'],
            $this->project,
            self::agentEnvVarsToUnset(),
        );
        $process->run();

        $this->assertStringNotContainsString(
            'UndefinedFunction',
            $process->getOutput() . $process->getErrorOutput(),
        );
        $this->assertSame(
            0,
            $process->getExitCode(),
            $process->getOutput() . $process->getErrorOutput(),
        );
    }
}

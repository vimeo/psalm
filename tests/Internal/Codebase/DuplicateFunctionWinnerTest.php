<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Storage\FunctionStorage;
use Psalm\Tests\TestCase;

use function getcwd;

use const DIRECTORY_SEPARATOR;

/**
 * A global function declared in several files belongs to the first file a single process scans, however the
 * scanner's processes finish.
 */
final class DuplicateFunctionWinnerTest extends TestCase
{
    private const SOURCES = [
        'a' => '<?php function esc(string $text): string { return $text; }',
        'b' => '<?php function esc(): void {}',
    ];

    private string $dir;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->dir = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'duplicate_function'
            . DIRECTORY_SEPARATOR;
        $this->project_analyzer->getCodebase()->all_functions_global = true;
    }

    /**
     * @param list<string> $scan_order
     */
    #[DataProvider('providerOrder')]
    public function testASingleProcessKeepsTheFirstDeclarationScanned(array $scan_order): void
    {
        $codebase = $this->project_analyzer->getCodebase();

        foreach ($scan_order as $key) {
            $this->file_provider->registerFile($this->dir . $key . '.php', self::SOURCES[$key]);
            $codebase->scanner->addFileToShallowScan($this->dir . $key . '.php');
            $codebase->scanner->scanFiles($codebase->classlikes);
        }

        self::assertSame(
            $this->dir . $scan_order[0] . '.php',
            $codebase->functions->getAllStubbedFunctions()['esc']->location?->file_path,
        );
    }

    /**
     * @param list<string> $arrival the processes, in the order they finished in (w1 scanned a, w2 scanned b)
     */
    #[DataProvider('providerOrder')]
    public function testPoolMergeKeepsTheDeclarationInTheSmallestPath(array $arrival): void
    {
        $processes = [
            'a' => $this->scanAlone('a'),
            'b' => $this->scanAlone('b'),
        ];
        $codebase = $this->project_analyzer->getCodebase();

        foreach ($arrival as $process) {
            $codebase->functions->addGlobalFunctions(['esc' => $processes[$process]]);
        }

        self::assertSame($processes['a'], $codebase->functions->getAllStubbedFunctions()['esc']);
    }

    /**
     * A stub declares the function on purpose, so it replaces the declaration of a scanned file.
     */
    public function testAStubReplacesTheDeclarationOfAScannedFile(): void
    {
        $this->addStubFile($this->dir . 'stub.phpstub', '<?php function esc(int $number): int {}');
        $this->addFile($this->dir . 'a.php', self::SOURCES['a']);
        $this->addFile($this->dir . 'c.php', '<?php echo esc(1);');

        $this->analyzeFile($this->dir . 'c.php', new Context());

        self::assertSame(
            $this->dir . 'stub.phpstub',
            $this->project_analyzer->getCodebase()->functions->getAllStubbedFunctions()['esc']->location?->file_path,
        );
    }

    /**
     * @return iterable<string, array{list<string>}>
     * @psalm-pure
     */
    public static function providerOrder(): iterable
    {
        yield 'smallest path first' => [['a', 'b']];
        yield 'smallest path last' => [['b', 'a']];
    }

    private function scanAlone(string $key): FunctionStorage
    {
        $codebase = $this->project_analyzer->getCodebase();
        $file_path = $this->dir . $key . '.php';

        $this->file_provider->registerFile($file_path, self::SOURCES[$key]);
        $codebase->scanner->addFileToShallowScan($file_path);
        $codebase->scanner->scanFiles($codebase->classlikes);

        $storage = $codebase->functions->getAllStubbedFunctions()['esc'];

        Functions::clearCache();
        FileStorageProvider::deleteAll();

        return $storage;
    }
}

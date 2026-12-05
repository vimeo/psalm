<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Config\FileFilter;
use Psalm\Config\ProjectFileFilter;

use function dirname;
use function realpath;
use function strtoupper;

use const DIRECTORY_SEPARATOR;

final class FileFilterAllowsTest extends BaseTestCase
{
    /**
     * @psalm-pure
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function providerPaths(): iterable
    {
        $ds = DIRECTORY_SEPARATOR;

        yield 'file in the directory' => ["{$ds}project{$ds}src{$ds}A.php", false, true];
        yield 'file in the directory, case-sensitive' => ["{$ds}project{$ds}src{$ds}A.php", true, true];
        yield 'directory in another case' => ["{$ds}PROJECT{$ds}Src{$ds}A.php", false, true];
        yield 'directory in another case, case-sensitive' => ["{$ds}PROJECT{$ds}Src{$ds}A.php", true, false];
        yield 'directory not at the start of the path' => ["{$ds}other{$ds}project{$ds}src{$ds}A.php", false, false];
        yield 'sibling directory sharing a prefix' => ["{$ds}project{$ds}srcfoo{$ds}A.php", false, false];
        yield 'path shorter than the directory' => ["{$ds}project", false, false];
        yield 'listed file' => ["{$ds}project{$ds}bin{$ds}run.php", false, true];
        yield 'listed file in another case' => ["{$ds}Project{$ds}BIN{$ds}Run.php", false, true];
        yield 'listed file in another case, case-sensitive' => ["{$ds}Project{$ds}BIN{$ds}Run.php", true, false];
        yield 'unlisted file' => ["{$ds}project{$ds}bin{$ds}other.php", false, false];
    }

    #[DataProvider('providerPaths')]
    public function testInclusiveFilter(string $path, bool $case_sensitive, bool $listed): void
    {
        $this->assertSame($listed, self::createFilter(true)->allows($path, $case_sensitive));
    }

    #[DataProvider('providerPaths')]
    public function testExclusiveFilter(string $path, bool $case_sensitive, bool $listed): void
    {
        $this->assertSame(!$listed, self::createFilter(false)->allows($path, $case_sensitive));
    }

    public function testFilterWithoutFilesAllowsOnlyItsDirectories(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = new FileFilter(true);
        $filter->addDirectory("{$ds}project{$ds}src");

        $this->assertTrue($filter->allows("{$ds}project{$ds}SRC{$ds}A.php"));
        $this->assertFalse($filter->allows("{$ds}project{$ds}bin{$ds}run.php"));
    }

    public function testDirectoryOptionsMatchThePathInAnyCase(): void
    {
        $base_dir = dirname(__DIR__, 2);
        $src = (string) realpath($base_dir . DIRECTORY_SEPARATOR . 'src');
        $filter = ProjectFileFilter::loadFromArray(
            ['directory' => [['name' => 'src', 'ignoreTypeStats' => true, 'useStrictTypes' => true]]],
            $base_dir,
            true,
        );
        $file = strtoupper($src) . DIRECTORY_SEPARATOR . 'A.php';
        $outside = $base_dir . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'A.php';

        $this->assertFalse($filter->reportTypeStats($file));
        $this->assertTrue($filter->reportTypeStats($file, true));
        $this->assertTrue($filter->reportTypeStats($outside));
        $this->assertTrue($filter->useStrictTypes($file));
        $this->assertFalse($filter->useStrictTypes($file, true));
        $this->assertFalse($filter->useStrictTypes($outside));
    }

    /**
     * @psalm-pure
     */
    private static function createFilter(bool $inclusive): FileFilter
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = new FileFilter($inclusive);
        $filter->addDirectory("{$ds}project{$ds}src");
        $filter->addFile("{$ds}project{$ds}bin{$ds}run.php");

        return $filter;
    }
}

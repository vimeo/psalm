<?php

declare(strict_types=1);

namespace Psalm\Tests\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Config\FileFilter;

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
        $other = $ds === '/' ? '\\' : '/';

        yield 'file in the directory' => ["{$ds}project{$ds}src{$ds}A.php", false, true];
        yield 'file in the directory, case-sensitive' => ["{$ds}project{$ds}src{$ds}A.php", true, true];
        yield 'file in a subdirectory' => ["{$ds}project{$ds}src{$ds}Foo{$ds}Bar{$ds}A.php", false, true];
        yield 'directory in another case' => ["{$ds}PROJECT{$ds}Src{$ds}A.php", false, true];
        yield 'directory in another case, case-sensitive' => ["{$ds}PROJECT{$ds}Src{$ds}A.php", true, false];
        yield 'directory not at the start of the path' => ["{$ds}other{$ds}project{$ds}src{$ds}A.php", false, false];
        yield 'sibling directory whose name starts with the directory name' => [
            "{$ds}project{$ds}srcfoo{$ds}A.php",
            false,
            false,
        ];
        yield 'path shorter than the directory' => ["{$ds}project", false, false];
        yield 'the directory itself without a trailing separator' => ["{$ds}project{$ds}src", false, false];
        yield 'other separator after the directory' => ["{$ds}project{$ds}src{$other}A.php", false, false];
        yield 'directory configured with slashes' => ["/project/lib{$ds}A.php", false, true];
        yield 'file in the shortest directory' => ["{$ds}r{$ds}A.php", false, true];
        yield 'file next to the shortest directory' => ["{$ds}rr{$ds}A.php", false, false];
        yield 'file in the longest directory' => ["{$ds}deep{$ds}a{$ds}b{$ds}c{$ds}A.php", false, true];
        yield 'file deeper than the longest directory' => ["{$ds}deep{$ds}a{$ds}b{$ds}c{$ds}d{$ds}e{$ds}A.php", false, true];
        yield 'file in a parent of the longest directory' => ["{$ds}deep{$ds}a{$ds}b{$ds}A.php", false, false];
        yield 'listed file' => ["{$ds}project{$ds}bin{$ds}run.php", false, true];
        yield 'listed file in another case' => ["{$ds}Project{$ds}BIN{$ds}Run.php", false, true];
        yield 'listed file in another case, case-sensitive' => ["{$ds}Project{$ds}BIN{$ds}Run.php", true, false];
        yield 'unlisted file next to a listed file' => ["{$ds}project{$ds}bin{$ds}other.php", false, false];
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

    public function testEmptyFilter(): void
    {
        $ds = DIRECTORY_SEPARATOR;

        $this->assertFalse((new FileFilter(true))->allows("{$ds}project{$ds}A.php"));
        $this->assertTrue((new FileFilter(false))->allows("{$ds}project{$ds}A.php"));
    }

    public function testDirectoriesAndFilesAddedAfterAFirstCall(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = new FileFilter(true);
        $file = "{$ds}project{$ds}src{$ds}A.php";
        $listed_file = "{$ds}project{$ds}bin{$ds}run.php";

        $this->assertFalse($filter->allows($file));
        $this->assertFalse($filter->allows($listed_file, true));

        $filter->addDirectory("{$ds}project{$ds}SRC");
        $filter->addFile($listed_file);

        $this->assertTrue($filter->allows($file));
        $this->assertFalse($filter->allows($file, true));
        $this->assertTrue($filter->allows($listed_file, true));
    }

    public function testDirectoryAddedAfterACallForTheSameFile(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = self::createFilter(false);
        $file = "{$ds}project{$ds}tests{$ds}A.php";

        $this->assertTrue($filter->allows($file));
        $filter->addDirectory("{$ds}project{$ds}tests");
        $this->assertFalse($filter->allows($file));
    }

    public function testFileAddedAfterACallForTheSameFile(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = self::createFilter(false);
        $file = "{$ds}project{$ds}tests{$ds}A.php";

        $this->assertTrue($filter->allows($file));
        $filter->addFile($file);
        $this->assertFalse($filter->allows($file));
    }

    public function testDirectoryAddedToACloneAfterACall(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = self::createFilter(false);
        $file = "{$ds}project{$ds}tests{$ds}A.php";

        $this->assertTrue($filter->allows($file));
        $clone = clone $filter;
        $clone->addDirectory("{$ds}project{$ds}tests");
        $this->assertFalse($clone->allows($file));
        $this->assertTrue($filter->allows($file));
    }

    public function testSameFileAskedWithAndWithoutItsCase(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = self::createFilter(true);
        $file = "{$ds}PROJECT{$ds}Src{$ds}A.php";

        $this->assertTrue($filter->allows($file));
        $this->assertFalse($filter->allows($file, true));
        $this->assertTrue($filter->allows($file));
    }

    public function testFilesAskedInTurn(): void
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = self::createFilter(true);

        for ($i = 0; $i < 2; $i++) {
            $this->assertTrue($filter->allows("{$ds}project{$ds}src{$ds}A.php"));
            $this->assertTrue($filter->allows("{$ds}project{$ds}src{$ds}A.php"));
            $this->assertFalse($filter->allows("{$ds}project{$ds}tests{$ds}A.php"));
            $this->assertFalse($filter->allows("{$ds}project{$ds}tests{$ds}A.php"));
        }
    }

    public function testReferencesWithALeadingBackslash(): void
    {
        $filter = FileFilter::loadFromArray(
            [
                'referencedClass' => [['name' => '\App\Foo'], ['name' => '\Lib\*']],
                'referencedMethod' => [['name' => '\App\Foo::bar']],
                'referencedFunction' => [['name' => '\App\baz'], ['name' => '\App\Foo::qux']],
                'referencedProperty' => [['name' => '\App\Foo::$bar']],
                'referencedConstant' => [['name' => '\App\Foo::BAR']],
            ],
            __DIR__,
            true,
        );

        $this->assertTrue($filter->allowsClass('App\Foo'));
        $this->assertTrue($filter->allowsClass('Lib\Foo'));
        $this->assertFalse($filter->allowsClass('App\Lib\Foo'));
        $this->assertTrue($filter->allowsMethod('app\foo::bar'));
        $this->assertTrue($filter->allowsMethod('app\baz'));
        $this->assertTrue($filter->allowsMethod('app\foo::qux'));
        $this->assertTrue($filter->allowsProperty('App\Foo::$bar'));
        $this->assertTrue($filter->allowsClassConstant('App\Foo::BAR'));
    }

    /**
     * @psalm-pure
     */
    private static function createFilter(bool $inclusive): FileFilter
    {
        $ds = DIRECTORY_SEPARATOR;
        $filter = new FileFilter($inclusive);
        $filter->addDirectory("{$ds}project{$ds}src{$ds}");
        $filter->addDirectory('/project/lib');
        $filter->addDirectory("{$ds}r");
        $filter->addDirectory("{$ds}deep{$ds}a{$ds}b{$ds}c");
        $filter->addFile("{$ds}project{$ds}bin{$ds}run.php");

        return $filter;
    }
}

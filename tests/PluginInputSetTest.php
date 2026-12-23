<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Internal\PluginInputSet;
use Psalm\Plugin\PluginInputs;
use Symfony\Component\Filesystem\Filesystem;

use function dirname;
use function file_put_contents;
use function filemtime;
use function mkdir;
use function realpath;
use function symlink;
use function sys_get_temp_dir;
use function touch;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

final class PluginInputSetTest extends BaseTestCase
{
    private string $root;

    private string $project;

    #[Override]
    public function setUp(): void
    {
        $this->root = (string) realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . uniqid('psalm-plugin-inputs-', true);
        $this->project = $this->root . '/project';
        mkdir($this->project, 0777, true);
    }

    #[Override]
    public function tearDown(): void
    {
        // does not follow links
        (new Filesystem())->remove($this->root);
    }

    /** None of the files exists */
    #[DataProvider('providePaths')]
    public function testAPathNamesFiles(string $input, string $path, bool $is_input): void
    {
        $inputs = new PluginInputSet('/srv/project', [['acme/plugin', PluginInputs::only([$input])]]);

        $this->assertSame($is_input ? 'acme/plugin' : null, $inputs->getOwner($path));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     * @psalm-pure
     */
    public static function providePaths(): iterable
    {
        yield 'file' => ['.env', '/srv/project/.env', true];
        yield 'file with a longer name' => ['.env', '/srv/project/.env.example', false];
        yield 'file below a directory' => ['config', '/srv/project/config/packages/twig.yaml', true];
        yield 'directory with a longer name' => ['config', '/srv/project/config-old/twig.yaml', false];
        yield 'star' => ['schema/*.sql', '/srv/project/schema/mysql.sql', true];
        yield 'star, a directory below' => ['schema/*.sql', '/srv/project/schema/old/mysql.sql', false];
        yield 'question mark' => ['schema/v?.sql', '/srv/project/schema/v1.sql', true];
        yield 'question mark, two characters' => ['schema/v?.sql', '/srv/project/schema/v10.sql', false];
        yield 'two stars, no directory' => ['views/**/*.twig', '/srv/project/views/a.twig', true];
        yield 'two stars, two directories' => ['views/**/*.twig', '/srv/project/views/a/b/c.twig', true];
        yield 'two stars, another suffix' => ['views/**/*.twig', '/srv/project/views/a/b/c.php', false];
        yield 'parent directory' => ['../shared/lang', '/srv/shared/lang/en.php', true];
        yield 'absolute' => ['/opt/container.xml', '/opt/container.xml', true];
        yield 'another case' => ['resources/Views', '/srv/project/Resources/views/a.blade.php', true];
        yield 'backslashes' => ['resources\\views\\*.php', '\\srv\\project\\resources\\views\\a.php', true];
    }

    public function testTheInputsAreOutdatedOnceTheyChange(): void
    {
        $file = $this->write('facts/a.txt', 'a');
        $modified = (int) filemtime($file);
        $declarations = [['acme/plugin', PluginInputs::only(['facts/*.txt'], 'key')]];
        $inputs = new PluginInputSet($this->project, $declarations);
        $inputs->getCacheDependencies();

        $this->write('facts/other.md', '');
        touch($file, $modified - 60);
        $this->assertFalse($inputs->isOutdated($declarations), 'nothing it reads changed');

        // the size and the modification time stay
        $this->write('facts/a.txt', 'b');
        touch($file, $modified - 60);
        $this->assertTrue($inputs->isOutdated($declarations), 'a file changed');

        $this->write('facts/a.txt', 'a');
        $new_file = $this->write('facts/b.txt', '');
        $this->assertTrue($inputs->isOutdated($declarations), 'a file appeared');

        unlink($new_file);
        $this->assertFalse($inputs->isOutdated($declarations), 'everything is as before');

        unlink($file);
        $this->assertTrue($inputs->isOutdated($declarations), 'a file disappeared');

        $this->write('facts/a.txt', 'a');
        $other_key = [['acme/plugin', PluginInputs::only(['facts/*.txt'], 'other key')]];
        $this->assertTrue($inputs->isOutdated($other_key), 'the key changed');
    }

    public function testNotModelledAreThePluginsThatDoNotDeclareEverything(): void
    {
        $inputs = new PluginInputSet($this->project, [
            ['silent', null],
            ['complete', PluginInputs::only([])],
            ['partial', PluginInputs::atLeast(['config'])],
        ]);

        $this->assertSame(['partial', 'silent'], $inputs->getNotModelled());
    }

    public function testLinksAreFollowed(): void
    {
        $file = $this->write('../shared/a.twig', '');
        if (!@symlink('../shared', $this->project . '/views')) {
            $this->markTestSkipped('Symbolic links cannot be created here');
        }
        // leads back to the directory it is in
        symlink('.', $this->root . '/shared/loop');
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['views'])]]);

        $this->assertSame('acme/plugin', $inputs->getOwner((string) realpath($file)));
        // the declaration and one file
        $this->assertCount(2, $inputs->getCacheDependencies());
    }

    private function write(string $path, string $contents): string
    {
        $path = $this->project . '/' . $path;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);

        return $path;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests;

use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Internal\PluginInputSet;
use Psalm\Plugin\PluginInputs;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Process\Process;

use function array_slice;
use function chmod;
use function dirname;
use function explode;
use function file_put_contents;
use function filemtime;
use function hash_file;
use function mkdir;
use function realpath;
use function restore_error_handler;
use function set_error_handler;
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
        yield 'file of the same name in a directory' => ['.env', '/srv/project/config/.env', false];
        yield 'a dot is a dot' => ['.env', '/srv/project/xenv', false];
        yield 'file below a directory' => ['config', '/srv/project/config/packages/dev/twig.yaml', true];
        yield 'file of a directory with a longer name' => ['config', '/srv/project/config-old/twig.yaml', false];
        yield 'directory with a slash at the end' => ['config/', '/srv/project/config/app.php', true];
        yield 'star' => ['schema/*.sql', '/srv/project/schema/mysql.sql', true];
        yield 'star, another suffix' => ['schema/*.sql', '/srv/project/schema/mysql.sql.bak', false];
        yield 'star, a directory below' => ['schema/*.sql', '/srv/project/schema/old/mysql.sql', false];
        yield 'star, a directory' => ['packages/*/lang', '/srv/project/packages/blog/lang/en.php', true];
        yield 'question mark' => ['schema/v?.sql', '/srv/project/schema/v1.sql', true];
        yield 'question mark, two characters' => ['schema/v?.sql', '/srv/project/schema/v10.sql', false];
        yield 'question mark, a slash' => ['schema?v1.sql', '/srv/project/schema/v1.sql', false];
        yield 'two stars, no directory' => ['views/**/*.twig', '/srv/project/views/a.twig', true];
        yield 'two stars, several directories' => ['views/**/*.twig', '/srv/project/views/a/b/c.twig', true];
        yield 'two stars, another suffix' => ['views/**/*.twig', '/srv/project/views/a/b/c.php', false];
        yield 'two stars, a longer name' => ['views/**/a.twig', '/srv/project/views/bba.twig', false];
        yield 'two stars at the start' => ['**/*.twig', '/srv/project/views/a.twig', true];
        yield 'two stars at the end' => ['views/**', '/srv/project/views/a/b.twig', true];
        yield 'two stars twice' => ['views/**/**/a.twig', '/srv/project/views/a.twig', true];
        yield 'nothing else is special' => ['views/[ab]{c}+.twig', '/srv/project/views/[ab]{c}+.twig', true];
        yield 'a class of characters is not one' => ['views/[ab].twig', '/srv/project/views/a.twig', false];
        yield 'parent directory' => ['../shared/lang', '/srv/shared/lang/en.php', true];
        yield 'above the root' => ['../../../opt/container.xml', '/opt/container.xml', true];
        yield 'the root' => ['/', '/opt/container.xml', true];
        yield 'tilde' => ['~cache/a.php', '/srv/project/~cache/a.php', true];
        yield 'the project' => ['.', '/srv/project/a.php', true];
        yield 'absolute' => ['/opt/container.xml', '/opt/container.xml', true];
        yield 'absolute, not in the project' => ['/opt/container.xml', '/srv/project/opt/container.xml', false];
        yield 'case' => ['resources/Views', '/srv/project/Resources/views/Welcome.blade.php', true];
        yield 'backslashes in the input' => ['resources\\views\\*.php', '/srv/project/resources/views/a.php', true];
        yield 'backslashes in the path' => ['resources/views/*.php', '\\srv\\project\\resources\\views\\a.php', true];
    }

    public function testAnEmptyPathIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PluginInputs::atLeast(['config', '']);
    }

    public function testTheContentsOfTheInputsAreInTheDependencies(): void
    {
        $this->write('schema/a.sql', 'one');
        $this->write('schema/README.md', 'one');
        $before = $this->getDependencies('schema/*.sql');
        $this->assertSame($before, $this->getDependencies('schema/*.sql'));

        $this->write('schema/README.md', 'two');
        $this->assertSame($before, $this->getDependencies('schema/*.sql'));

        // the size and the modification time stay
        $file = $this->project . '/schema/a.sql';
        $modified = (int) filemtime($file);
        $this->write('schema/a.sql', 'two');
        touch($file, $modified);
        $edited = $this->getDependencies('schema/*.sql');
        $this->assertNotSame($before, $edited);

        $this->write('schema/b.sql', '');
        $added = $this->getDependencies('schema/*.sql');
        $this->assertNotSame($edited, $added);

        unlink($file);
        $this->assertNotSame($added, $this->getDependencies('schema/*.sql'));
        $this->assertNotSame($edited, $this->getDependencies('schema/*.sql'));
    }

    public function testEveryCacheOfARunHasTheSameDependencies(): void
    {
        $this->write('.env', 'one');
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['.env'])]]);
        $dependencies = $inputs->getCacheDependencies();

        $this->write('.env', 'two');

        $this->assertSame($dependencies, $inputs->getCacheDependencies());
    }

    public function testADirectoryStandsForEveryFileBelowIt(): void
    {
        $this->write('config/a.php', '');
        $this->write('config/packages/dev/b.php', '');

        $this->assertCount(3, $this->getDependencies('config'));
    }

    /** @param list<string> $expected */
    #[DataProvider('provideListings')]
    public function testTheListingFindsTheFilesAPathNames(string $input, array $expected): void
    {
        foreach ([
            '.env',
            '.env.local',
            'packages/blog/composer.json',
            'packages/blog/lang/en/a.php',
            'packages/shop/lang/en/b.php',
            'packages/shop/lang/readme.md',
            'packages/shop/src/lang/en/c.php',
        ] as $file) {
            $this->write($file, '');
        }

        $files = [];
        foreach (array_slice($this->getDependencies($input), 1) as $dependency) {
            $files[] = Path::makeRelative(explode("\0", $dependency)[0], $this->project);
        }

        $this->assertSame($expected, $files);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function provideListings(): iterable
    {
        yield 'star in the root' => ['.env.*', ['.env.local']];
        yield 'star, a file below' => ['packages/*/composer.json', ['packages/blog/composer.json']];
        yield 'star, everything below a directory' => ['packages/*/lang', [
            'packages/blog/lang/en/a.php',
            'packages/shop/lang/en/b.php',
            'packages/shop/lang/readme.md',
        ]];
        yield 'star, then two stars' => ['packages/*/lang/**/*.php', [
            'packages/blog/lang/en/a.php',
            'packages/shop/lang/en/b.php',
        ]];
        yield 'two stars, then names' => ['packages/**/lang/*/*.php', [
            'packages/blog/lang/en/a.php',
            'packages/shop/lang/en/b.php',
            'packages/shop/src/lang/en/c.php',
        ]];
        yield 'two stars at the start' => ['**/readme.md', ['packages/shop/lang/readme.md']];
    }

    public function testADirectoryWithoutPossibleMatchesIsNotRead(): void
    {
        $this->write('packages/blog/lang/en.php', '');
        $unreadable = $this->project . '/packages/blog/node_modules';
        mkdir($unreadable, 0);
        $errors = [];
        set_error_handler(static function (int $_, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $this->getDependencies('packages/**/en.php');
            if ($errors === []) {
                $this->markTestSkipped('Every directory can be read here');
            }

            $errors = [];
            $this->assertCount(2, $this->getDependencies('packages/*/lang'));
            $this->assertSame([], $errors);
        } finally {
            restore_error_handler();
            chmod($unreadable, 0777);
        }
    }

    public function testADeclarationWithoutFilesIsInTheDependencies(): void
    {
        $dependencies = $this->getDependencies('schema/*.sql');

        $this->assertCount(1, $dependencies);
        $this->assertNotSame($dependencies, $this->getDependencies('schema/*.dump'));
        $this->assertNotSame($dependencies, $this->getDependencies('schema/*.sql', 'key'));
    }

    public function testDeclarationsAreToldApart(): void
    {
        $this->assertNotSame(
            $this->getDependencies('a', "b\0c"),
            (new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['c', 'a'], 'b')]]))
                ->getCacheDependencies(),
        );
    }

    public function testTheInputsAreOutdatedWhileTheirFilesAreNotThoseOfTheStart(): void
    {
        $this->write('facts/a.txt', 'a');
        $declarations = [['acme/plugin', PluginInputs::only(['facts/*.txt'])]];
        $inputs = new PluginInputSet($this->project, $declarations);
        $inputs->getCacheDependencies();
        $file = $this->project . '/facts/a.txt';
        $modified = (int) filemtime($file);

        $this->write('other.txt', 'a');
        touch($file, $modified - 60);
        $this->assertFalse($inputs->isOutdated($declarations), 'nothing it reads changed');

        // the size and the modification time stay
        $this->write('facts/a.txt', 'b');
        touch($file, $modified - 60);
        $this->assertTrue($inputs->isOutdated($declarations), 'a file changed');
        $this->assertTrue($inputs->isOutdated($declarations), 'the answer stays');

        $this->write('facts/a.txt', 'a');
        $this->assertFalse($inputs->isOutdated($declarations), 'the file is back');

        $this->write('facts/b.txt', '');
        $this->assertTrue($inputs->isOutdated($declarations), 'a file appeared');

        unlink($this->project . '/facts/b.txt');
        $this->assertFalse($inputs->isOutdated($declarations), 'the new file is gone');

        unlink($file);
        $this->assertTrue($inputs->isOutdated($declarations), 'a file disappeared');
    }

    public function testTheInputsAreOutdatedOnceALinkLeadsElsewhere(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('Needs ln');
        }

        $this->write('views/a.twig', '');
        $this->write('other/b.twig', '');
        // back to views: nothing more to list
        $this->link('.', 'views/more');
        $declarations = [['acme/plugin', PluginInputs::only(['views'])]];
        $inputs = new PluginInputSet($this->project, $declarations);
        $this->assertCount(2, $inputs->getCacheDependencies());

        // in another process: PHP forgets the real path of a link that it changes itself
        (new Process(['ln', '-sfn', '../other', $this->project . '/views/more']))->mustRun();

        $this->assertTrue($inputs->isOutdated($declarations));
    }

    public function testTheInputsAreOutdatedOnceAPluginDeclaresSomethingElse(): void
    {
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['a'], 'key')]]);
        $inputs->getCacheDependencies();

        $this->assertFalse($inputs->isOutdated([['acme/plugin', PluginInputs::only(['a'], 'key')]]));
        $this->assertTrue($inputs->isOutdated([['acme/plugin', PluginInputs::only(['a'], 'other key')]]));
        $this->assertTrue($inputs->isOutdated([['acme/plugin', PluginInputs::only(['a', 'b'], 'key')]]));
    }

    public function testPluginsWithoutInputsAddNoDependency(): void
    {
        $inputs = new PluginInputSet($this->project, [['acme/silent', null]]);

        $this->assertSame([], $inputs->getCacheDependencies());
        $this->assertNull($inputs->getOwner($this->project . '/.env'));
    }

    public function testTwoDeclarationsWithOneNameCount(): void
    {
        $this->write('a.xml', '');
        $this->write('b.xml', '');
        $inputs = new PluginInputSet($this->project, [
            ['Plugin', PluginInputs::only(['a.xml'])],
            ['Plugin', PluginInputs::atLeast(['b.xml'])],
        ]);

        $this->assertSame('Plugin', $inputs->getOwner($this->project . '/a.xml'));
        $this->assertSame('Plugin', $inputs->getOwner($this->project . '/b.xml'));
        $this->assertCount(4, $inputs->getCacheDependencies());
        $this->assertSame(['Plugin'], $inputs->getNotModelled());
    }

    public function testNotModelledAreThePluginsThatDoNotDeclareEverything(): void
    {
        $inputs = new PluginInputSet($this->project, [
            ['silent', null],
            ['complete', PluginInputs::only([])],
            ['partial', PluginInputs::atLeast(['config'])],
            ['silent', null],
        ]);

        $this->assertSame(['partial', 'silent'], $inputs->getNotModelled());
    }

    public function testAFileReachedThroughALinkIsAnInput(): void
    {
        $this->write('../shared/views/a.twig', '');
        $this->write('../shared/lang/en/messages.php', '');
        $this->write('../shared/container.xml', '');
        $this->write('../shared/other.xml', '');
        $this->write('resources/own.php', '');
        $this->link('../shared/views', 'views');
        $this->link('../../shared/lang', 'resources/lang');
        $this->link('../../shared/container.xml', 'resources/container.xml');
        $this->link('../missing.xml', 'resources/missing.xml');
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['views', 'resources'])]]);

        $this->assertSame('acme/plugin', $inputs->getOwner($this->root . '/shared/views/a.twig'));
        $this->assertSame('acme/plugin', $inputs->getOwner($this->root . '/shared/lang/en/messages.php'));
        $this->assertSame('acme/plugin', $inputs->getOwner($this->root . '/shared/container.xml'));
        $this->assertNull($inputs->getOwner($this->root . '/shared/other.xml'));
        // and own.php
        $this->assertCount(5, $inputs->getCacheDependencies());
    }

    public function testTheProjectCanBeReachedThroughALink(): void
    {
        $this->link('project', '../link');
        $inputs = new PluginInputSet($this->root . '/link', [['acme/plugin', PluginInputs::only(['.env'])]]);

        // no file has this name yet
        $this->assertSame('acme/plugin', $inputs->getOwner($this->project . '/.env'));
    }

    #[DataProvider('provideInputsNextToASibling')]
    public function testTheDirectoryOfTheProjectHasNoWildcards(string $input, bool $has_sibling): void
    {
        $project = $this->root . '/a*b';
        $sibling = $this->root . '/axb';
        if (!@mkdir($project . '/config', 0777, true)) {
            $this->markTestSkipped('A name cannot have a star here');
        }
        mkdir($sibling . '/config', 0777, true);
        file_put_contents($project . '/config/a.php', '');
        file_put_contents($sibling . '/config/a.php', '');
        $inputs = new PluginInputSet($project, [['acme/plugin', PluginInputs::only([$input])]]);

        $this->assertSame('acme/plugin', $inputs->getOwner($project . '/config/a.php'));
        $this->assertSame($has_sibling ? 'acme/plugin' : null, $inputs->getOwner($sibling . '/config/a.php'));
        $this->assertCount($has_sibling ? 3 : 2, $inputs->getCacheDependencies());
    }

    /**
     * @return iterable<string, array{string, bool}>
     * @psalm-pure
     */
    public static function provideInputsNextToASibling(): iterable
    {
        yield 'name' => ['config', false];
        yield 'star' => ['conf*', false];
        yield 'star instead of the project' => ['../a*b/config', true];
    }

    public function testAWildcardCanFollowTheRootOfTheFileSystem(): void
    {
        $hosts = realpath('/etc/hosts');
        if ($hosts === false) {
            $this->markTestSkipped('There is no /etc/hosts here');
        }
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['/et*/hosts'])]]);

        $this->assertContains(
            "/etc/hosts\0" . (string) hash_file('xxh128', '/etc/hosts'),
            $inputs->getCacheDependencies(),
        );
        // /etc can be a link
        $this->assertSame('acme/plugin', $inputs->getOwner($hosts));
    }

    public function testALinkCanLeadToTheRootOfTheFileSystem(): void
    {
        $env = realpath('/usr/bin/env');
        if ($env === false) {
            $this->markTestSkipped('There is no /usr/bin/env here');
        }
        $this->link('/', 'root');
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only(['root/us*/bin/env'])]]);

        $this->assertSame('acme/plugin', $inputs->getOwner($env));
    }

    public function testALinkToADirectoryAboveItEndsTheListing(): void
    {
        $this->write('views/a.twig', '');
        $this->write('views/admin/b.twig', '');
        $this->link('..', 'views/admin/loop');

        $this->assertCount(3, $this->getDependencies('views'));
    }

    public function testADirectoryWithTwoPathsIsListedUnderBoth(): void
    {
        $this->write('blog/lang/en.php', '');
        $this->link('blog', 'alias');

        // alias/lang/en.php and blog/lang/en.php
        $this->assertCount(3, $this->getDependencies('*/lang'));
    }

    /** @return list<string> */
    private function getDependencies(string $input, string $key = ''): array
    {
        $inputs = new PluginInputSet($this->project, [['acme/plugin', PluginInputs::only([$input], $key)]]);

        return $inputs->getCacheDependencies();
    }

    private function write(string $path, string $contents): void
    {
        $path = $this->project . '/' . $path;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $contents);
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $this->project . '/' . $link)) {
            $this->markTestSkipped('Symbolic links cannot be created here');
        }
    }
}

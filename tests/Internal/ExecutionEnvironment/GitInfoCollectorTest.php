<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\ExecutionEnvironment;

use Override;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\ExecutionEnvironment\GitInfoCollector;
use Psalm\Tests\TemporaryDirectory;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use function chdir;
use function getcwd;

final class GitInfoCollectorTest extends TestCase
{
    private string $cwd;
    private string $repository;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cwd = (string) getcwd();
        $this->repository = TemporaryDirectory::create('GitInfoCollectorTest_');
        chdir($this->repository);

        self::git('init', '--quiet');
        self::git(
            '-c',
            'user.name=Psalm',
            '-c',
            'user.email=psalm@example.com',
            '-c',
            'commit.gpgsign=false',
            'commit',
            '--quiet',
            '--allow-empty',
            '-m',
            'Init',
        );
    }

    #[Override]
    public function tearDown(): void
    {
        chdir($this->cwd);
        $filesystem = new Filesystem();
        // git makes its objects read-only, and Windows does not remove a read-only file
        $filesystem->chmod($this->repository, 0777, 0, true);
        $filesystem->remove($this->repository);

        parent::tearDown();
    }

    public function testRemotesHaveNoCredentials(): void
    {
        self::git('remote', 'add', 'helper', 'gcrypt::https://user:s3cret@github.com/psalm/example.git');
        self::git('remote', 'add', 'password', 'https://user:s3cret@github.com/psalm/example.git');
        self::git('remote', 'add', 'token', 'https://s3cret@github.com:443/psalm/example.git');
        self::git('remote', 'add', 'none', 'https://github.com/psalm/example@2.git');
        self::git('remote', 'add', 'scp', 'git@github.com:psalm/example.git');
        self::git('remote', 'add', 'space', 'https://user:my s3cret@github.com/psalm/example.git');
        self::git('remote', 'add', 'ssh', 'ssh://git@github.com/psalm/example.git');
        self::git('remote', 'add', 'ssh-password', 'ssh://git:s3cret@github.com/psalm/example.git');

        self::assertSame([
            ['name' => 'helper', 'url' => 'gcrypt::https://github.com/psalm/example.git'],
            ['name' => 'none', 'url' => 'https://github.com/psalm/example@2.git'],
            ['name' => 'password', 'url' => 'https://github.com/psalm/example.git'],
            ['name' => 'scp', 'url' => 'git@github.com:psalm/example.git'],
            ['name' => 'space', 'url' => 'https://github.com/psalm/example.git'],
            ['name' => 'ssh', 'url' => 'ssh://git@github.com/psalm/example.git'],
            ['name' => 'ssh-password', 'url' => 'ssh://git@github.com/psalm/example.git'],
            ['name' => 'token', 'url' => 'https://github.com:443/psalm/example.git'],
        ], self::collectRemotes());
    }

    public function testARemoteWithAnotherUrlToPushIsListedTwice(): void
    {
        self::git('remote', 'add', 'origin', 'https://github.com/psalm/example.git');
        self::git('remote', 'set-url', '--push', 'origin', 'https://github.com/contributor/example.git');

        self::assertSame([
            ['name' => 'origin', 'url' => 'https://github.com/psalm/example.git'],
            ['name' => 'origin', 'url' => 'https://github.com/contributor/example.git'],
        ], self::collectRemotes());
    }

    public function testARemoteWithOtherCredentialsToPushIsListedOnce(): void
    {
        self::git('remote', 'add', 'origin', 'https://github.com/psalm/example.git');
        self::git('remote', 'set-url', '--push', 'origin', 'https://s3cret@github.com/psalm/example.git');

        self::assertSame(
            [['name' => 'origin', 'url' => 'https://github.com/psalm/example.git']],
            self::collectRemotes(),
        );
    }

    private static function collectRemotes(): mixed
    {
        return (new GitInfoCollector())->collect()->toArray()['remotes'];
    }

    private static function git(string ...$arguments): void
    {
        (new Process(['git', ...$arguments]))->mustRun();
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Provider;

use InvalidArgumentException;
use Override;
use PHPUnit\Framework\TestCase;
use Psalm\CodeLocation\Raw;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Storage\ClassLikeStorage;

final class ClassLikeStorageProviderTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        ClassLikeStorageProvider::deleteAll();
    }

    #[Override]
    protected function tearDown(): void
    {
        ClassLikeStorageProvider::deleteAll();
    }

    public function testTheErrorForAMissingStorageNamesTheClassAsGiven(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not get class storage for Missing\C3');

        (new ClassLikeStorageProvider())->get('Missing\C3');
    }

    public function testAScanningProcessTakesNoDeclarationFromTheCacheForANameItsParentHas(): void
    {
        $provider = new ClassLikeStorageProvider();
        $provider->create('Foo')->stmt_location = new Raw('<?php', 'kept.php', 'kept.php', 0, 1);
        ClassLikeStorageProvider::startScanningProcess();

        self::assertNull($provider->exhume('Foo', 'dropped.php', '<?php'));
        self::assertSame([], ClassLikeStorageProvider::getAll());
    }

    public function testGetAllWithMethodGivesTheClassesDeclaringOrInheritingIt(): void
    {
        $provider = new ClassLikeStorageProvider();
        $parent = self::createWithMethod($provider, 'ParentClass', 'ParentClass', 'run');
        $child = self::createWithMethod($provider, 'Child', 'ParentClass', 'run');
        $other = self::createWithMethod($provider, 'Other', 'Other', 'stop');
        ClassLikeStorageProvider::populated();

        self::assertSame([$parent, $child], ClassLikeStorageProvider::getAllWithMethod('run'));
        self::assertSame([$other], ClassLikeStorageProvider::getAllWithMethod('stop'));
        self::assertSame([], ClassLikeStorageProvider::getAllWithMethod('missing'));
    }

    public function testGetAllWithMethodFollowsTheClassesPopulatedLater(): void
    {
        $provider = new ClassLikeStorageProvider();
        $first = self::createWithMethod($provider, 'First', 'First', 'run');
        ClassLikeStorageProvider::populated();
        self::assertSame([$first], ClassLikeStorageProvider::getAllWithMethod('run'));

        $second = self::createWithMethod($provider, 'Second', 'Second', 'run');
        ClassLikeStorageProvider::populated();

        self::assertSame([$first, $second], ClassLikeStorageProvider::getAllWithMethod('run'));
    }

    public function testGetAllWithMethodForgetsARemovedClass(): void
    {
        $provider = new ClassLikeStorageProvider();
        $kept = self::createWithMethod($provider, 'Kept', 'Kept', 'run');
        $removed = self::createWithMethod($provider, 'Removed', 'Removed', 'run');
        ClassLikeStorageProvider::populated();
        self::assertSame([$kept, $removed], ClassLikeStorageProvider::getAllWithMethod('run'));

        $provider->remove('Removed', 'removed.php');

        self::assertSame([$kept], ClassLikeStorageProvider::getAllWithMethod('run'));
    }

    public function testGetAllWithMethodForgetsTheClassesOfAnEarlierAnalysis(): void
    {
        $storage = self::createWithMethod(new ClassLikeStorageProvider(), 'Foo', 'Foo', 'run');
        ClassLikeStorageProvider::populated();
        self::assertSame([$storage], ClassLikeStorageProvider::getAllWithMethod('run'));

        ClassLikeStorageProvider::deleteAll();

        self::assertSame([], ClassLikeStorageProvider::getAllWithMethod('run'));
    }

    /**
     * @param lowercase-string $method_name_lc
     */
    private static function createWithMethod(
        ClassLikeStorageProvider $provider,
        string $class_name,
        string $declaring_class_name,
        string $method_name_lc,
    ): ClassLikeStorage {
        $storage = $provider->create($class_name);
        $storage->declaring_method_ids[$method_name_lc] = new MethodIdentifier($declaring_class_name, $method_name_lc);

        return $storage;
    }
}

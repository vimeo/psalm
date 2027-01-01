<?php

declare(strict_types=1);

namespace Psalm\Tests\Storage;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PhpParser\Node\Expr\BinaryOp\Plus;
use Psalm\CodeLocation;
use Psalm\CodeLocation\Raw;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\DataFlowNodeData;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBinaryOp;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\TaintedHtml;
use Psalm\Storage\Assertion\HasArrayKey;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Tests\TestCase;
use Psalm\Type;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_keys;
use function array_map;
use function file_get_contents;
use function igbinary_serialize;
use function igbinary_unserialize;
use function is_array;
use function is_object;
use function memory_get_usage;
use function range;
use function serialize;
use function str_repeat;
use function unserialize;

final class SerializationTest extends TestCase
{
    /**
     * @return iterable<string, array{Closure(): object}>
     */
    public static function providerObjects(): iterable
    {
        yield 'trait used by the parent' => [static fn(): object => new SerializationFixture(1)];
        yield 'trait used by the parent and the class' => [
            static fn(): object => new SerializationFixtureUsingTraitAgain(1),
        ];
        yield 'fixture with default values' => [static fn(): object => new SerializationFixtureDefaults()];
        yield 'MethodStorage' => [static function (): object {
            $storage = new MethodStorage();
            $storage->cased_name = 'foo';
            $storage->defining_fqcln = 'Foo';
            $storage->visibility = ClassLikeAnalyzer::VISIBILITY_PROTECTED;
            $storage->setFlag(FunctionLikeStorage::IS_STATIC, true);
            $storage->setParams([new FunctionLikeParameter('a', true)]);
            return $storage;
        }];
        yield 'FunctionLikeParameter without default values' => [static fn(): object => new FunctionLikeParameter(
            'a',
            true,
            new Union([new TString()]),
            new Union([new TString()]),
            is_optional: false,
            is_nullable: true,
            is_variadic: true,
            default_type: new Union([new TInt()]),
            out_type: new Union([new TInt()]),
            closure_this_type: new Union([new TNamedObject('Foo')]),
        )];
        yield 'ClassLikeStorage' => [static function (): object {
            $storage = new ClassLikeStorage('Foo');
            $storage->parent_class = 'bar';
            $storage->declaring_method_ids['foo'] = new MethodIdentifier('Foo', 'foo');
            $storage->properties['p'] = new PropertyStorage();
            return $storage;
        }];
        yield 'ClassLikeStorage with default values' => [static fn(): object => new ClassLikeStorage('Foo')];
        yield 'FileStorage' => [static function (): object {
            $storage = new FileStorage('/a.php');
            $storage->classlikes_in_file = ['foo' => 'Foo'];
            return $storage;
        }];
        yield 'CodeLocation' => [self::location(...)];
        yield 'unresolved constant' => [static fn(): object => new UnresolvedBinaryOp(
            new ScalarValue(1),
            new ClassConstant('Foo', 'BAR'),
            Plus::class,
        )];
        yield 'type alias' => [static fn(): object => new LinkableTypeAlias('Foo', 'Bar', 1, 2, 3)];
        yield 'docblock issue' => [static fn(): object => new InvalidDocblock('message', self::location())];
        yield 'issue with a readonly property' => [
            static fn(): object => new TaintedHtml('message', self::location(), [], 'journey'),
        ];
        yield 'issue data' => [self::issueData(...)];
        yield 'taint trace node' => [self::traceNode(...)];
        yield 'atomic' => [static fn(): object => new TNamedObject('Foo', true)];
        yield 'atomic with default values' => [static fn(): object => new TString()];
        yield 'assertion' => [static fn(): object => new IsType(new TLiteralString('a'))];
        yield 'Union' => [static function (): object {
            $type = new Union([new TInt(), new TLiteralString('a'), new TNamedObject('Foo')], ['by_ref' => true]);
            // fills the caches of the ids
            self::assertSame("'a'|Foo|int", $type->getId());
            self::assertSame("'a'|Foo|int", $type->getId(true));

            return $type;
        }];
        yield 'Union with default values' => [static fn(): object => new Union([new TString()])];
        yield 'array shape' => [static fn(): object => Type::parseString('array{a: int, b?: list<string>}')];
        yield 'assertion with a readonly property' => [static fn(): object => new HasArrayKey('a')];
    }

    /**
     * @psalm-pure
     */
    private static function issueData(): IssueData
    {
        $issue = new IssueData(
            IssueData::SEVERITY_ERROR,
            3,
            4,
            'TaintedHtml',
            'message',
            'a.php',
            '/a.php',
            'snippet',
            'selected',
            10,
            20,
            5,
            30,
            2,
            12,
            205,
            1,
            [self::traceNode()],
            null,
            'dupe',
            null,
            true,
            null,
            [79],
        );
        $issue->headline = 'headline';

        return $issue;
    }

    /**
     * @psalm-pure
     */
    private static function traceNode(): DataFlowNodeData
    {
        return new DataFlowNodeData('$a', 3, 3, 'a.php', '/a.php', 'snippet', 10, 12, 5, 2, 4);
    }

    /**
     * A location with the properties it computes from the file
     */
    private static function location(): CodeLocation
    {
        $location = (new Raw((string) file_get_contents(__FILE__), __FILE__, 'SerializationTest.php', 200, 210))
            ->setCommentLine(2);
        self::assertNotSame('', $location->getSnippet());

        return $location;
    }

    /**
     * @param Closure(): object $factory
     */
    #[DataProvider('providerObjects')]
    public function testSerializeKeepsProperties(Closure $factory): void
    {
        $object = $factory();

        $this->assertSame(self::export($object), self::export(unserialize(serialize($object))));
    }

    /**
     * @param Closure(): object $factory
     */
    #[DataProvider('providerObjects')]
    #[RequiresPhpExtension('igbinary')]
    public function testIgbinarySerializeKeepsProperties(Closure $factory): void
    {
        $object = $factory();
        $serialized = igbinary_serialize($object);
        $this->assertIsString($serialized);

        $this->assertSame(self::export($object), self::export(igbinary_unserialize($serialized)));
    }

    /**
     * @return iterable<string, array{SerializationFixtureParent}>
     * @psalm-pure
     */
    public static function providerFixtures(): iterable
    {
        yield 'trait used by the parent' => [new SerializationFixture(1)];
        yield 'trait used by the parent and the class' => [new SerializationFixtureUsingTraitAgain(1)];
        yield 'default values' => [new SerializationFixtureDefaults()];
    }

    #[DataProvider('providerFixtures')]
    public function testFixtureKeepsDescribedValues(SerializationFixtureParent $fixture): void
    {
        $unserialized = unserialize(serialize($fixture));

        $this->assertInstanceOf($fixture::class, $unserialized);
        $this->assertSame($fixture->describe(), $unserialized->describe());
        $this->assertFalse($unserialized->describe()['uninitialized_is_set']);
    }

    /**
     * Each worker sends the storage it scans to the main process, which writes it to the cache: most properties
     * of a type or a storage hold their default value, which unserialize() restores without being given it.
     */
    public function testSerializeLeavesOutDefaultValues(): void
    {
        $this->assertSame(["\0" . Union::class . "\0types"], array_keys((new Union([new TString()]))->__serialize()));
        $this->assertSame(['name'], array_keys((new ClassLikeStorage('Foo'))->__serialize()));
        $this->assertSame(['name'], array_keys((new FunctionLikeParameter('foo', false))->__serialize()));

        $fixture_keys = array_keys((new SerializationFixtureDefaults())->__serialize());
        $this->assertContains("\0*\0protected", $fixture_keys);
        $this->assertContains('negative_zero', $fixture_keys);
        $this->assertNotContains('unchanged_default', $fixture_keys);
    }

    /**
     * Without __serialize() igbinary builds a table of each object's properties, which the object keeps
     * (https://github.com/php/php-src/issues/10126): 376 bytes or more, 8 KB for a MethodStorage. The main
     * process writes every storage it scans to the cache, and keeps using them.
     *
     * @param Closure(): object $factory
     */
    #[DataProvider('providerObjects')]
    #[RequiresPhpExtension('igbinary')]
    public function testIgbinarySerializeLeavesNoPropertyTable(Closure $factory): void
    {
        $objects = array_map(static fn(int $_i): object => $factory(), range(1, 1_000));

        $before = memory_get_usage();
        $serialized = igbinary_serialize($objects);
        unset($serialized);

        $this->assertLessThan(64, (memory_get_usage() - $before) / 1_000);
    }

    /**
     * Each worker sends the issues it finds to the main process, which keeps them for the whole run, and a warm
     * cache gives back those of the last run: unserialized, they take no more memory than the ones the analysis makes
     *
     * @param Closure(): object $factory
     */
    #[DataProvider('providerReportedObjects')]
    public function testUnserializeLeavesNoPropertyTable(Closure $factory): void
    {
        $serialized = serialize($factory());

        $before = memory_get_usage();
        $made = array_map(static fn(int $_i): object => $factory(), range(1, 1_000));
        $made_size = memory_get_usage() - $before;

        $before = memory_get_usage();
        $unserialized = array_map(static fn(int $_i): mixed => unserialize($serialized), range(1, 1_000));
        $unserialized_size = memory_get_usage() - $before;

        $this->assertCount(1_000, $made);
        $this->assertCount(1_000, $unserialized);
        // the strings unserialize() makes are not shared like the literals of the factory; a property table triples it
        $this->assertLessThan($made_size * 3, $unserialized_size);
    }

    /**
     * The main process unserializes the locations and issues each worker sends: they share the path of their file
     * instead of each holding a copy
     *
     * @param Closure(string): object $factory
     */
    #[DataProvider('providerFileObjects')]
    public function testUnserializedObjectsShareTheirFilePath(Closure $factory): void
    {
        $serialized = serialize($factory(str_repeat('a', 10_000) . '.php'));

        $before = memory_get_usage();
        $unserialized = array_map(static fn(int $_i): mixed => unserialize($serialized), range(1, 100));
        $size = memory_get_usage() - $before;

        $this->assertCount(100, $unserialized);
        $this->assertLessThan(100 * 10_000, $size);
    }

    /**
     * @return iterable<string, array{Closure(string): object}>
     * @psalm-pure
     */
    public static function providerFileObjects(): iterable
    {
        yield 'location' => [static fn(string $file_path): object => new Raw('text', $file_path, 'a.php', 0, 4)];
        yield 'issue data' => [static fn(string $file_path): object => new IssueData(
            IssueData::SEVERITY_ERROR,
            1,
            1,
            'TaintedHtml',
            'message',
            'a.php',
            $file_path,
            'snippet',
            'selected',
            0,
            4,
            0,
            4,
            1,
            5,
        )];
    }

    /**
     * @return iterable<string, array{Closure(): object}>
     * @psalm-pure
     */
    public static function providerReportedObjects(): iterable
    {
        yield 'issue data' => [self::issueData(...)];
        yield 'taint trace node' => [self::traceNode(...)];
    }

    /**
     * The values of the initialized properties of an object and of the objects it holds, by class
     *
     * @psalm-pure
     */
    private static function export(mixed $value): mixed
    {
        if (is_object($value)) {
            return [$value::class => self::export((array) $value)];
        }

        if (is_array($value)) {
            return array_map(self::export(...), $value);
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use ArrayObject;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use Psalm\Config;
use Psalm\Internal\Cache;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ParserCacheNodes;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;

use function gc_collect_cycles;
use function memory_get_usage;
use function serialize;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * The statements the parser cache reads back from the disk take no more memory than the ones that were parsed:
 * unserialized as objects, each node would also keep a table of its properties.
 */
final class ParserCacheNodesTest extends TestCase
{
    private const FILE = 'src/A.php';

    private const CODE = <<<'PHP'
        <?php
        namespace App;

        use Some\Other\Thing;

        /** A class */
        #[Attribute]
        final class A extends Thing implements \Countable
        {
            public const FLOATS = [1.5, 1e1000, -0.0];
            private string $binary = "\xff\xfe";

            /**
             * @param list<int> $items
             */
            public function count(array $items = [], ?self $other = null): int
            {
                // a comment
                $total = 0;
                foreach ($items as $key => &$item) {
                    $total += $item * 2 <=> $key;
                }
                $fn = static fn(int $i): int => $i + $total;
                $text = <<<TXT
                    {$this->binary} and {$other?->binary}
                    TXT;

                return match (true) {
                    $total > 1 => $fn($total),
                    default => \count($items) + strlen($text),
                };
            }
        }
        PHP;

    /** One directory for the class, a cache directory under it for each test */
    private static string $cache_root;

    private string $cache_directory;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$cache_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'psalm-parser-nodes-' . uniqid('', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$cache_root);

        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->cache_directory = self::$cache_root . DIRECTORY_SEPARATOR . uniqid('', true);
    }

    private function newProvider(CacheMode $mode): ParserCacheProvider
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;
        // the statements are only held by the test, not by the array of the cache too
        $config->array_cache = false;

        return new ParserCacheProvider($config, '', $mode);
    }

    /**
     * @return iterable<string, array{CacheMode, bool}>
     * @psalm-pure
     */
    public static function provideModes(): iterable
    {
        yield 'read from the disk' => [CacheMode::Persistent, false];
        yield 'kept packed in memory' => [CacheMode::Memory, false];
        yield 'unpacked in memory' => [CacheMode::Memory, true];
    }

    /** Reads the statements back the way the mode and the unpacking say: from a new provider if there's a disk */
    private function readBack(ParserCacheProvider $writer, CacheMode $mode, bool $unpack): ParserCacheProvider
    {
        $writer->packStatements(self::FILE);
        if ($unpack) {
            $writer->unpackStatements(self::FILE);
        }

        return $mode === CacheMode::Memory ? $writer : $this->newProvider($mode);
    }

    public function testStatementsReadFromTheDiskTakeNoMoreMemoryThanParsedOnes(): void
    {
        $code = self::CODE;
        StatementsProvider::parseStatements($code, 80_400);

        gc_collect_cycles();
        $before = memory_get_usage();
        $parsed = StatementsProvider::parseStatements($code, 80_400);
        $parsed_size = memory_get_usage() - $before;

        $this->newProvider(CacheMode::Persistent)->saveStatementsToCache(self::FILE, $code, $parsed, []);
        unset($parsed);
        $reader = $this->newProvider(CacheMode::Persistent);
        // the first read also sets up how each class is built
        $reader->loadStatementsFromCache(self::FILE, $code);

        gc_collect_cycles();
        $before = memory_get_usage();
        $read = $reader->loadStatementsFromCache(self::FILE, $code);
        $read_size = memory_get_usage() - $before;

        self::assertNotNull($read);
        self::assertLessThan((float) $parsed_size * 1.1, $read_size);
    }

    #[DataProvider('provideModes')]
    public function testStatementsReadBackAreTheParsedOnes(CacheMode $mode, bool $unpack): void
    {
        $parsed = StatementsProvider::parseStatements(self::CODE, 80_400);

        $writer = $this->newProvider($mode);
        $writer->saveStatementsToCache(self::FILE, self::CODE, $parsed, []);

        $read = $this->readBack($writer, $mode, $unpack)->loadStatementsFromCache(self::FILE, self::CODE);

        self::assertNotNull($read);
        self::assertSame(serialize($parsed), serialize($read[0]));
    }

    /** An older Psalm reading statements stored as arrays would take them for nodes */
    public function testItemsStoredAsArraysAreKeptApart(): void
    {
        $config = new TestConfig();
        $config->cache_directory = $this->cache_directory;

        /** @var Cache<list<int>> $objects */
        $objects = new Cache($config, 'test');
        $objects->saveItem('key', [1], 'hash');

        /** @var Cache<list<int>> $arrays */
        $arrays = new Cache($config, 'test', [], CacheMode::Persistent, true);
        self::assertNull($arrays->getItem('key', 'hash'));
    }

    public function testObjectsThatSerializeThemselvesAreKept(): void
    {
        $object = new ArrayObject([1, 2]);

        self::assertSame($object, ParserCacheNodes::toArrays($object));
        self::assertSame([$object], ParserCacheNodes::fromArrays(ParserCacheNodes::toArrays([$object])));
    }

    public function testObjectsWithPrivatePropertiesOfAParentAreKept(): void
    {
        $object = new ParserCacheNodesChild();

        self::assertSame($object, ParserCacheNodes::toArrays($object));
        self::assertSame(1, $object->getHidden());
    }

    /** A visitor that links each node to its parent makes a cycle, which arrays can't hold */
    public function testCyclicStatementsAreReadBackWithTheirLinks(): void
    {
        $parsed = StatementsProvider::parseStatements(self::CODE, 80_400);
        $traverser = new NodeTraverser(new ParentConnectingVisitor());
        $traverser->traverse($parsed);

        $this->newProvider(CacheMode::Persistent)->saveStatementsToCache(self::FILE, self::CODE, $parsed, []);
        $read = $this->newProvider(CacheMode::Persistent)->loadStatementsFromCache(self::FILE, self::CODE);

        self::assertNotNull($read);
        $namespace = $read[0][0];
        self::assertInstanceOf(Namespace_::class, $namespace);
        self::assertSame($namespace, $namespace->stmts[0]->getAttribute('parent'));
    }

    public function testObjectsThatCannotBeClonedAreReadBack(): void
    {
        $parsed = StatementsProvider::parseStatements(self::CODE, 80_400);
        $parsed[0]->setAttribute('metadata', new ParserCacheNodesUncloneable('kept'));

        $this->newProvider(CacheMode::Persistent)->saveStatementsToCache(self::FILE, self::CODE, $parsed, []);
        $read = $this->newProvider(CacheMode::Persistent)->loadStatementsFromCache(self::FILE, self::CODE);

        self::assertNotNull($read);
        $metadata = $read[0][0]->getAttribute('metadata');
        self::assertInstanceOf(ParserCacheNodesUncloneable::class, $metadata);
        self::assertSame('kept', $metadata->value);
    }
}

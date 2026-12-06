<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;

use function getcwd;

use const DIRECTORY_SEPARATOR;

/**
 * The types of docblocks don't depend on whether the class-likes they refer to are scanned before or after them.
 */
final class ScanOrderTest extends TestCase
{
    /**
     * A class-like scanned by an earlier pool exists, but the workers of a later one don't have its storage.
     */
    #[DataProvider('providerReturnTypes')]
    public function testClassLikeScannedLater(
        string $docblock_type,
        string $signature_type,
        string $expected_type,
    ): void {
        $classlikes = $this->project_analyzer->getCodebase()->classlikes;
        $path = (string) getcwd() . DIRECTORY_SEPARATOR . 'ZDependency.php';
        $classlikes->addFullyQualifiedClassName('Lib\Dependency', $path);
        $classlikes->addFullyQualifiedClassName('Lib\Collection', $path);
        $classlikes->addFullyQualifiedClassName('Lib\Generic', $path);
        $classlikes->addFullyQualifiedEnumName('Lib\Suit', $path);

        $this->assertReturnType('ZDependency.php', $docblock_type, $signature_type, $expected_type);
    }

    #[DataProvider('providerReturnTypes')]
    public function testClassLikeScannedBefore(
        string $docblock_type,
        string $signature_type,
        string $expected_type,
    ): void {
        $this->assertReturnType('ADependency.php', $docblock_type, $signature_type, $expected_type);
    }

    #[DataProvider('providerReturnTypes')]
    public function testClassLikeUnknownUntilScanned(
        string $docblock_type,
        string $signature_type,
        string $expected_type,
    ): void {
        $this->assertReturnType('ZDependency.php', $docblock_type, $signature_type, $expected_type);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     * @psalm-pure
     */
    public static function providerReturnTypes(): iterable
    {
        return [
            'alias' => ['Shape', '?array', 'array{a: int}|null'],
            'listOfAlias' => ['list<Shape>', '?array', 'list<array{a: int}>|null'],
            'arrayWithKeysOfAlias' => ['array<Mask, int>', '?array', 'array<0|1|2|3, int>|null'],
            'arrayWithKeysOfAliasOfConstants' => ['array<ConstantKeys, int>', 'array', 'array<0|1, int>'],
            'arrayWithKeysOfAliasOfAlias' => ['array<MaskKeys|string, int>', 'array', 'array<0|1|2|3|string, int>'],
            'notTheSignatureType' => ['list<Shape>', '?int', 'list<array{a: int}>'],
            'classConstant' => ['Dependency::ONE', '?int', '1|null'],
            'enumCase' => ['Suit::Hearts', '?Suit', 'enum(Lib\Suit::Hearts)|null'],
            'valueOfEnum' => ['value-of<Suit>', '?string', "'c'|'h'|null"],
            'callableArray' => ['array{class-string<Dependency>, "run"}', '?callable', "list{class-string<Lib\Dependency>, 'run'}|null"],
            'iterableOfAClass' => ['iterable<int, int>', '?Collection', 'iterable<int, int>|null'],
            'iterableOfABuiltinInterface' => ['iterable<int, int>', '?\IteratorAggregate', 'iterable<int, int>|null'],
            'intersectionWithAliasInAlias' => ['Nested&array{z: int}', 'array', 'array{k: 0|1|2|3, z: int}'],
            'intersectionWithAlias' => ['Shape&array{z: int}', 'array', 'array{a: int, z: int}'],
            'nullableIntersectionWithAlias' => ['Shape&array{z: int}', '?array', 'array{a: int, z: int}|null'],
            'intersectionWithAliasOfUnion' => ['Either&array{z: int}', 'array', 'array{a?: int, b?: int, z: int}'],
            'intersectionWithConstants' => ['Constants&array{z: int}', 'array', 'array{k: 0|1, z: int}'],
            'intersectionWithKeyOfConstant' => ['Keys&array{z: int}', 'array', "array{k: 'x'|'y', z: int}"],
            'intersectionWithProperties' => ['Properties&array{z: int}', 'array', 'array{k: array{id: int, name: string, uid: int, ...<string, mixed>}, z: int}'],
            'intersectionWithObject' => ['Countables&array{z: int}', 'array', 'array{k: Lib\Collection, z: int}'],
            'intersectionWithAliasOfClass' => ['CollectionAlias&\Countable', 'object', 'Lib\Collection&Countable'],
            'intersectionWithAliasOfProperties' => ['Own&array{z: int}', 'array', 'array{id: int, name: string, uid: int, z: int, ...<array-key, mixed>}'],
            'intersectionWithAliasOfGenericClass' => ['GenericAlias&\Countable', 'object', 'Lib\Generic&Countable'],
            'intersectionWithAliasOfBuiltinClass' => ['Storage&\JsonSerializable', 'object', 'SplObjectStorage&JsonSerializable'],
            'classStrings' => ['class-string<Collection>&class-string<\Countable>', 'string', 'class-string<Lib\Collection&Countable>'],
            'classStringOfTemplate' => ['class-string<T>&class-string<\IteratorAggregate>', 'string', 'class-string<Lib\Collection>'],
            'classStringsInArrays' => [
                'array<int, class-string<Collection>>&array<int, class-string<\Countable>>',
                'array',
                'array<int, class-string<Lib\Collection&Countable>>',
            ],
        ];
    }

    private function assertReturnType(
        string $dependency_file,
        string $docblock_type,
        string $signature_type,
        string $expected_type,
    ): void {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        // files are scanned in the order of their paths
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'Main.php';
        $dependency_path = (string) getcwd() . DIRECTORY_SEPARATOR . $dependency_file;

        $this->addFile(
            $file_path,
            '<?php
                namespace Lib;

                /**
                 * @psalm-import-type Mask from Dependency
                 * @psalm-type Nested = array{k: Mask}
                 * @psalm-type Constants = array{k: Dependency::IN_*}
                 * @psalm-type ConstantKeys = Dependency::IN_*
                 * @psalm-type MaskKeys = Mask
                 * @psalm-type Either = array{a: int}|array{b: int}
                 * @psalm-type Keys = array{k: key-of<Dependency::MAP>}
                 * @psalm-type Properties = array{k: properties-of<Dependency>}
                 * @psalm-type Countables = array{k: Collection}
                 * @psalm-type CollectionAlias = Collection
                 * @psalm-type GenericAlias = Generic
                 * @psalm-type Own = properties-of<Dependency>
                 * @psalm-type Storage = \SplObjectStorage
                 */
                final class Holder {}

                /**
                 * @psalm-import-type Shape from Dependency
                 * @psalm-import-type Mask from Dependency
                 * @psalm-import-type Nested from Holder
                 * @psalm-import-type Constants from Holder
                 * @psalm-import-type ConstantKeys from Holder
                 * @psalm-import-type MaskKeys from Holder
                 * @psalm-import-type Either from Holder
                 * @psalm-import-type Keys from Holder
                 * @psalm-import-type Properties from Holder
                 * @psalm-import-type Countables from Holder
                 * @psalm-import-type CollectionAlias from Holder
                 * @psalm-import-type GenericAlias from Holder
                 * @psalm-import-type Own from Holder
                 * @psalm-import-type Storage from Holder
                 */
                abstract class Main
                {
                    /**
                     * @template T of Collection
                     * @param T $object
                     * @return ' . $docblock_type . '
                     * @psalm-suppress MismatchingDocblockReturnType
                     */
                    abstract public function get(Collection $object): ' . $signature_type . ';
                }

                /** @var Main $main */
                $x = $main->get(new Collection());',
        );

        $this->addFile(
            $dependency_path,
            '<?php
                namespace Lib;

                class DependencyGrandparent
                {
                    public const IN_PARENT = 0;

                    public int $uid = 0;
                }

                /** @template T of int */
                class Generic {}

                class DependencyParent extends DependencyGrandparent
                {
                    public int $id = 0;
                }

                /**
                 * @psalm-type Shape = array{a: int}
                 * @psalm-type Mask = int-mask<1, 2>
                 */
                final class Dependency extends DependencyParent
                {
                    public const IN_CHILD = 1;
                    public const ONE = 1;
                    public const MAP = ["x" => 1, "y" => 2];

                    public string $name = "";

                    public static function run(): void {}
                }

                /** @implements \IteratorAggregate<int, int> */
                final class Collection implements \IteratorAggregate, \Countable
                {
                    public function getIterator(): \Iterator
                    {
                        return new \ArrayIterator([]);
                    }

                    public function count(): int
                    {
                        return 0;
                    }
                }

                enum Suit: string
                {
                    case Hearts = "h";
                    case Clubs = "c";
                }',
        );

        $this->project_analyzer->getCodebase()->addFilesToAnalyze([$dependency_path => $dependency_path]);

        $context = new Context();

        $this->analyzeFile($file_path, $context);

        $this->assertSame($expected_type, $context->vars_in_scope['$x']->getId());
    }
}

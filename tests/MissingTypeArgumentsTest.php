<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\IssueBuffer;

final class MissingTypeArgumentsTest extends TestCase
{
    private const CLASSES = '<?php
        /**
         * @template TKey of array-key
         * @template TValue
         */
        class Coll {
            /** @return TValue */
            public function first() { throw new Exception(); }
        }

        /** @template T = int */
        class WithDefault {}

        /**
         * @template T
         * @template U = int
         */
        class PartDefault {}

        class Plain {}
';

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    public static function providerReported(): array
    {
        return [
            'nativeParamAndReturn' => [
                'function f(Coll $c): ?Coll { return $c; }',
                [
                    'MissingTypeArguments: The type of $c of f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingTypeArguments: The type of what f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'docblockParamAndReturn' => [
                '/**
                  * @param Coll $c
                  * @return Coll
                  */
                 function f($c) { return $c; }',
                [
                    'MissingTypeArguments: The type of $c of f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingTypeArguments: The type of what f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'nativeIterables' => [
                'function f(array $a, iterable $i, ?array $n, array|string $u, array $d = []): iterable { return $a; }',
                [
                    'MissingIterableValueType: The type of $a of f does not say what the array holds',
                    'MissingIterableValueType: The type of $i of f does not say what the iterable holds',
                    'MissingIterableValueType: The type of $n of f does not say what the array holds',
                    'MissingIterableValueType: The type of $u of f does not say what the array holds',
                    'MissingIterableValueType: The type of $d of f does not say what the array holds',
                    'MissingIterableValueType: The type of what f returns does not say what the iterable holds',
                ],
            ],
            'docblockIterables' => [
                '/**
                  * @param array $a
                  * @param iterable|null $i
                  * @param list $l
                  * @param non-empty-array $na
                  * @param non-empty-list|null $nl
                  */
                 function f($a, $i, $l, $na, $nl): void {}',
                [
                    'MissingIterableValueType: The type of $a of f does not say what the array holds',
                    'MissingIterableValueType: The type of $i of f does not say what the iterable holds',
                    'MissingIterableValueType: The type of $l of f does not say what the list holds',
                    'MissingIterableValueType: The type of $na of f does not say what the non-empty-array holds',
                    'MissingIterableValueType: The type of $nl of f does not say what the list holds',
                ],
            ],
            'nestedTypes' => [
                '/**
                  * @param list<Coll> $a
                  * @param Coll<int, array> $b
                  * @param array{x: iterable} $c
                  * @param callable(array): Coll $d
                  */
                 function f(array $a, Coll $b, array $c, callable $d): void {}',
                [
                    'MissingTypeArguments: The type of $a of f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingIterableValueType: The type of $b of f does not say what the array holds',
                    'MissingIterableValueType: The type of $c of f does not say what the iterable holds',
                    'MissingTypeArguments: The type of $d of f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingIterableValueType: The type of $d of f does not say what the array holds',
                ],
            ],
            'properties' => [
                'class A {
                    public ?Coll $native = null;
                    /** @var array */
                    public $docblock = [];
                    public static array $static = [];
                 }
                 class B extends A {}',
                [
                    'MissingTypeArguments: The type of A::$native names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingIterableValueType: The type of A::$docblock does not say what the array holds',
                    'MissingIterableValueType: The type of A::$static does not say what the array holds',
                ],
            ],
            'promotedPropertyOnce' => [
                'final class A { public function __construct(public array $items) {} }',
                ['MissingIterableValueType: The type of $items of A::__construct does not say what the array holds'],
            ],
            'propertyOfATrait' => [
                'trait T { public array $items = []; }
                 class A { use T; }
                 class B { use T; }',
                ['MissingIterableValueType: The type of T::$items does not say what the array holds'],
            ],
            'selfInATrait' => [
                'trait T { public function f(self $a): self { return $a; } }
                 /** @template V */
                 class A { use T; }',
                [],
            ],
            'parent' => [
                '/** @extends Coll<int, string> */
                 class Strings extends Coll {
                    /**
                     * @param parent $a
                     * @param parent<int, string> $b
                     */
                    public function f($a, $b): void {}
                 }',
                [
                    'MissingTypeArguments: The type of $a of Strings::f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'redeclaredProperty' => [
                'class A {
                    protected ?Coll $c = null;
                    /** @var Coll<int, string>|null */
                    protected ?Coll $d = null;
                 }
                 class B extends A {
                    protected ?Coll $c = null;
                    /** @var Coll|null */
                    protected ?Coll $d = null;
                 }',
                [
                    'MissingTypeArguments: The type of A::$c names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                    'MissingTypeArguments: The type of B::$d names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'methodOfATrait' => [
                'trait T { public function f(array $a): Coll { throw new Exception(); } }
                 class A { use T; }
                 class B { use T; }',
                [
                    'MissingIterableValueType: The type of $a of T::f does not say what the array holds',
                    'MissingTypeArguments: The type of what T::f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'inheritedConstructor' => [
                'class A {
                    public int $count;
                    public function __construct(array $a) { $this->count = count($a); }
                 }
                 class B extends A {}
                 class C extends A {}',
                ['MissingIterableValueType: The type of $a of A::__construct does not say what the array holds'],
            ],
            'importedAliasIsReportedInItsClass' => [
                '/** @psalm-type Rows = array */
                 class A {
                    /** @param Rows $r */
                    public function f($r): void {}
                 }
                 /** @psalm-import-type Rows from A */
                 class B {
                    /** @param Rows $r */
                    public function f($r): void {}
                 }',
                ['MissingIterableValueType: The type of $r of A::f does not say what the array holds'],
            ],
            'onlyPurityArguments' => [
                '/**
                  * @template T
                  * @psalm-purity-template P
                  */
                 class Both {}
                 /**
                  * @param iterable[pure] $a
                  * @param Iterator[pure] $b
                  * @param Both[pure] $c
                  * @param iterable[pure]<string> $d
                  * @param Iterator[pure]<string> $e
                  * @param Both[pure]<string> $f
                  */
                 function f(iterable $a, Iterator $b, Both $c, iterable $d, Iterator $e, Both $f): void {}',
                [
                    'MissingIterableValueType: The type of $a of f does not say what the iterable holds',
                    'MissingTypeArguments: The type of $b of f names Iterator without its type arguments TKey, TValue: write them in the docblock, or use Iterator<*, *> to leave the type arguments unspecified',
                    'MissingTypeArguments: The type of $c of f names Both without its type arguments T: write them in the docblock, or use Both<*> to leave the type arguments unspecified',
                ],
            ],
            'builtinClassWithTemplatesAndPurity' => [
                'function f(Traversable $t): void {}',
                ['MissingTypeArguments: The type of $t of f names Traversable without its type arguments TKey, TValue: write them in the docblock, or use Traversable<*, *> to leave the type arguments unspecified'],
            ],
            'onlyTheTemplatesWithoutADefault' => [
                'function f(PartDefault $p, WithDefault $w): void {}',
                ['MissingTypeArguments: The type of $p of f names PartDefault without its type arguments T: write them in the docblock, or use PartDefault<*> to leave the type arguments unspecified'],
            ],
            'conditionalReturnType' => [
                '/** @return ($a is array ? Coll : int) */
                 function f(mixed $a) { throw new Exception(); }',
                ['MissingTypeArguments: The type of what f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified'],
            ],
            'paramOfAConditionalReturnTypeOnce' => [
                '/** @return ($a is array ? $a : int) */
                 function f(array|string $a) { throw new Exception(); }
                 /**
                  * @param Coll|string $a
                  * @return ($a is string ? int : string)
                  */
                 function g($a) { throw new Exception(); }',
                [
                    'MissingIterableValueType: The type of $a of f does not say what the array holds',
                    'MissingTypeArguments: The type of $a of g names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'classAlias' => [
                'class_alias(Coll::class, "Alias");
                 function f(Alias $c): void {}',
                ['MissingTypeArguments: The type of $c of f names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified'],
            ],
            'abstractAndInterfaceMethods' => [
                'interface I { public function f(array $a): Coll; }',
                [
                    'MissingIterableValueType: The type of $a of I::f does not say what the array holds',
                    'MissingTypeArguments: The type of what I::f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'inheritedDocblockIsReportedWhereItIsWritten' => [
                'interface I {
                    /**
                     * @param array $a
                     * @return Coll
                     */
                    public function f(array $a): Coll;
                 }
                 final class A implements I {
                    public function f(array $a): Coll { return new Coll(); }
                 }',
                [
                    'MissingIterableValueType: The type of $a of I::f does not say what the array holds',
                    'MissingTypeArguments: The type of what I::f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified',
                ],
            ],
            'explicitTypes' => [
                '/**
                  * @template T of Coll
                  * @param array<mixed> $a
                  * @param iterable<mixed> $i
                  * @param list<mixed> $l
                  * @param Coll<array-key, mixed> $c
                  * @param Coll<*, *> $s
                  * @param array{a: int, ...} $shape
                  * @param class-string<Coll> $class
                  * @param T $t
                  * @param Plain|WithDefault $p
                  */
                 function f(
                    array $a,
                    iterable $i,
                    array $l,
                    Coll $c,
                    Coll $s,
                    array $shape,
                    string $class,
                    Coll $t,
                    object $p,
                 ): void {}',
                [],
            ],
            'explicitTypesOfBuiltinClasses' => [
                '/** @template T */
                 class Box {
                    /**
                     * @param self<T> $self
                     * @param ReflectionClass<*> $class
                     * @param Generator<*, *, *, *> $generator
                     * @param WeakMap<*, *> $map
                     */
                    public function f(self $self, ReflectionClass $class, Generator $generator, WeakMap $map): void {}
                 }',
                [],
            ],
            'inheritedTypesWithArguments' => [
                'interface I {
                    /**
                     * @param array<int> $a
                     * @return Coll<int, string>
                     */
                    public function f(array $a): Coll;
                 }
                 final class A implements I {
                    public function f(array $a): Coll { throw new Exception(); }
                 }',
                [],
            ],
            'staticAndClosures' => [
                '/** @template T */
                 class A { public function f(): static { return $this; } }
                 $f = function (array $a): array { return $a; };
                 $g = fn(Coll $c): Coll => $c;',
                [],
            ],
            'suppressedOnTheClass' => [
                '/** @psalm-suppress MissingIterableValueType, MissingTypeArguments */
                 class A {
                    public array $p = [];
                    public function f(array $a): Coll { throw new Exception(); }
                 }',
                [],
            ],
            'suppressed' => [
                '/** @psalm-suppress MissingIterableValueType, MissingTypeArguments */
                 function f(array $a): Coll { throw new Exception(); }',
                [],
            ],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerReported')]
    public function testReported(string $code, array $expected): void
    {
        $this->assertSame($expected, $this->getMissingTypeIssues($code, true));
    }

    public function testOnlyClassesAreReportedByDefault(): void
    {
        $this->assertFalse($this->testConfig->report_missing_iterable_value_type);
        $this->assertSame(
            ['MissingTypeArguments: The type of what f returns names Coll without its type arguments TKey, TValue: write them in the docblock, or use Coll<*, *> to leave the type arguments unspecified'],
            $this->getMissingTypeIssues('function f(array $a): Coll { throw new Exception(); }', false),
        );
    }

    public function testErrorLevel(): void
    {
        $config = Config::loadFromXML(
            self::$src_dir_path,
            '<?xml version="1.0"?><psalm errorLevel="2"><projectFiles><directory name="." /></projectFiles></psalm>',
        );
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->assertSame(Config::REPORT_ERROR, $config->getReportingLevelForFile('MissingTypeArguments', $file_path));
        $config->level = 3;
        $this->assertSame(Config::REPORT_INFO, $config->getReportingLevelForFile('MissingTypeArguments', $file_path));
    }

    public function testDoesNotChangeHowTypesAreRead(): void
    {
        $code = '
            function f(Coll $c, array $a, iterable $i): void {
                /** @psalm-check-type-exact $c = Coll<array-key, mixed> */
                /** @psalm-check-type-exact $a = array<array-key, mixed> */
                /** @psalm-check-type-exact $i = iterable<mixed, mixed> */
                echo 1;
            }';

        $this->getMissingTypeIssues($code, true);
        $on = $this->getIssues(false);
        IssueBuffer::clear();
        $this->getMissingTypeIssues($code, false);

        $this->assertSame([], $on);
        $this->assertSame([], $this->getIssues(false));
    }

    /**
     * @return list<string>
     */
    private function getMissingTypeIssues(string $code, bool $report_iterables): array
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->setCustomErrorLevel('MissingTypeArguments', Config::REPORT_ERROR);
        $this->testConfig->report_missing_iterable_value_type = $report_iterables;
        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, self::CLASSES . $code);
        $this->analyzeFile($file_path, new Context());

        return $this->getIssues(true);
    }

    /**
     * @return list<string>
     */
    private function getIssues(bool $missing_types): array
    {
        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile(self::$src_dir_path . 'somefile.php') as $issue) {
            $is_missing_type = $issue->type === 'MissingTypeArguments' || $issue->type === 'MissingIterableValueType';

            if ($missing_types ? $is_missing_type : $issue->type === 'CheckType') {
                $issues[] = $issue->type . ': ' . $issue->message;
            }
        }

        return $issues;
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class TypeVariableTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testConflictingArgumentRequirementsAreReportedAtTheSecondCall(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param SplObjectStorage<object, array<int, string>> $s */
                function takesStrings(SplObjectStorage $s): void {}

                /** @param SplObjectStorage<object, array<int, int>> $s */
                function takesInts(SplObjectStorage $s): void {}

                function fill(): void {
                    $s = new SplObjectStorage();
                    takesStrings($s);
                    takesInts($s);
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ':' . $issue->column_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        $this->assertSame(
            [
                '11:31 IncompatibleTypeParameters: Type array<int, string> should be a subtype of array<int, int>',
                '11:31 IncompatibleTypeParameters: Type array<int, int> should be a subtype of array<int, string>',
            ],
            $issues,
        );
    }

    public function testMixedWritesBeforeAndAfterAnArgumentRequirementAreReportedWhereEachConflicts(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @param SplObjectStorage<object, array<int, string>> $s */
                function takes(SplObjectStorage $s): void {}

                /** @param mixed $g */
                function fill(object $o, object $o2, $g): void {
                    $s = new SplObjectStorage();
                    $s[$o] = (array) $g;
                    takes($s);
                    $s[$o2] = (array) $g;
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ':' . $issue->column_from . ' ' . $issue->type . ': ' . $issue->message;
        }

        $this->assertSame(
            [
                '9:27 MixedArgumentTypeCoercion: Type array<array-key, mixed> should be a subtype of array<int, string>',
                '10:31 MixedArgumentTypeCoercion: Type array<array-key, mixed> should be a subtype of array<int, string>',
            ],
            $issues,
        );
    }

    /** @param list<string> $expected */
    #[DataProvider('providerMixedArrayTypeVariableBounds')]
    public function testMixedArrayTypeVariableBounds(string $code, array $expected): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            $expected,
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ':' . $issue->column_from
                    . ' ' . $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerMixedArrayTypeVariableBounds(): iterable
    {
        yield 'bounded' => [
            '<?php
                /** @template TKey of array-key */
                final class Items {
                    /** @var list<TKey> */
                    public array $keys = [];

                    /** @param TKey $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }

                    /** @param array<TKey> $keys */
                    public function add(array $keys): void {
                        foreach ($keys as $key) { $this->keys[] = $key; }
                    }
                }

                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"> */;
                }',
            ['18:33 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'unbounded' => [
            '<?php
                /** @template T */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];

                    /** @param T $key */
                    public function __construct(mixed $key) { $this->keys[] = $key; }

                    /** @param array<T> $keys */
                    public function add(array $keys): void {
                        foreach ($keys as $key) { $this->keys[] = $key; }
                    }
                }

                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"|mixed> */;
                }',
            [],
        ];

        yield 'validWidening' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];

                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }

                    /** @param array<T> $keys */
                    public function add(array $keys): void {
                        foreach ($keys as $key) { $this->keys[] = $key; }
                    }
                }

                /** @param array<int> $more */
                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"|int> */;
                }',
            [],
        ];

        yield 'constructorless' => [
            '<?php
                /** @template T of array-key */
                final class Bag {
                    /** @var list<T> */
                    public array $values = [];

                    /** @param array<T> $values */
                    public function add(array $values): void {
                        foreach ($values as $v) { $this->values[] = $v; }
                    }
                }

                function f(array $more): void {
                    $bag = new Bag();
                    $bag->add(["a"]);
                    $bag->add($more);
                    $values = $bag->values;
                    /** @psalm-check-type-exact $values = list<"a"> */;
                    /** @psalm-trace $bag */;
                }',
            [
                '19:45 Trace: $bag: Bag<`_0:\'a\'>',
                '16:31 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key',
            ],
        ];

        yield 'mixedLiteral' => [
            '<?php
                /** @template T of array-key */
                final class Box {
                    /** @var list<T> */
                    public array $values = [];

                    /** @param T $v */
                    public function __construct(string|int $v) { $this->values[] = $v; }

                    /** @param array<T> $values */
                    public function add(array $values): void {
                        foreach ($values as $v) { $this->values[] = $v; }
                    }
                }

                function f(mixed $unknown): void {
                    $box = new Box("a");
                    $box->add([$unknown, 1]);
                    $values = $box->values;
                    /** @psalm-check-type-exact $values = list<"a"|1> */;
                }',
            ['18:31 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'functionBound' => [
            '<?php
                /** @template T */
                final class Box {
                    /** @var list<T> */
                    public array $values = [];

                    /** @param T $v */
                    public function __construct(mixed $v) { $this->values[] = $v; }

                    /** @param array<T> $values */
                    public function add(array $values): void {
                        foreach ($values as $v) { $this->values[] = $v; }
                    }
                }

                /**
                 * @template R of array-key
                 * @param R $v
                 * @return Box<R>
                 */
                function make(string|int $v): Box { return new Box($v); }

                function f(array $unknown): void {
                    $box = make("a");
                    $box->add($unknown);
                    $values = $box->values;
                    /** @psalm-check-type-exact $values = list<"a"> */;
                }',
            ['25:31 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'factoryReturn' => [
            '<?php
                /**
                 * @template TKey of array-key
                 * @template TValue
                 * @psalm-consistent-constructor
                 * @psalm-consistent-templates
                 */
                class Coll {
                    /** @param array<TKey, TValue> $items */
                    public function __construct(public array $items = []) {}

                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return static<K, V>
                     */
                    public function fill(array $items) { return new static($items); }

                    /** @param array<TKey> $keys */
                    public function only(array $keys): void {}
                }

                function f(array $more): void {
                    $c = (new Coll())->fill(["a" => 1]);
                    $c->only($more);
                    $items = $c->items;
                    /** @psalm-check-type-exact $items = array<"a", 1> */;
                }',
            ['26:30 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'reportedWithCleanReads' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                /** @param Items<string> $items */
                function g(Items $items, array $more): void {
                    $items->add($more);
                }
                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    foreach (array_flip($items->keys) as $key => $_) { echo $key; }
                    foreach ($items->keys as $key) { echo $key; }
                }',
            [
                '14:33 MixedArgumentTypeCoercion: Argument 1 of Items::add expects array<array-key, string>,'
                    . ' but parent type array<array-key, mixed> provided',
                '18:33 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key',
            ],
        ];

        yield 'legalDownstream' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                /** @param Items<string> $items */
                function takesStrings(Items $items): void {}
                /** @return Items<string> */
                function f(array $more): Items {
                    $items = new Items("a");
                    $items->add($more);
                    takesStrings($items);
                    return $items;
                }',
            ['17:33 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'propertyAssignmentWithDownstream' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                /** @param Items<string> $items */
                function takesStrings(Items $items): void {}

                /** @param list<mixed> $more */
                function f(array $more): void {
                    $items = new Items("a");
                    $items->keys = $more;
                    takesStrings($items);
                }',
            ['18:36 MixedPropertyTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'templateMixed' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                /**
                 * @template U
                 * @param list<U> $more
                 */
                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"> */;
                }',
            ['18:33 MixedArgumentTypeCoercion: Type U:fn-f as mixed should be a subtype of array-key'],
        ];

        yield 'loopRollback' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                function f(array $more, bool $again): void {
                    $items = new Items("a");
                    while ($again) {
                        $items->add($more);
                        $again = false;
                    }
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"> */;
                }',
            ['15:37 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'suppressionNoWidening' => [
            '<?php
                /** @template T of array-key */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(string|int $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }

                function f(array $more): void {
                    $items = new Items("a");
                    /** @psalm-suppress MixedArgumentTypeCoercion */
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"> */;
                }',
            [],
        ];

        yield 'forwardedUnboundedTemplate' => [
            '<?php
                /** @template T */
                final class Box {
                    /** @var list<T> */
                    public array $values = [];
                    /** @param T $value */
                    public function __construct(mixed $value) { $this->values[] = $value; }
                    /** @param array<T> $values */
                    public function add(array $values): void { foreach ($values as $value) { $this->values[] = $value; } }
                }

                /**
                 * @template T of array-key
                 * @param T $key
                 * @return Box<T>
                 */
                function make(string|int $key): Box { return new Box($key); }
                /**
                 * @template T
                 * @param Box<T> $box
                 * @param array<T> $values
                 */
                function addAll(Box $box, array $values): void { $box->add($values); }
                function f(array $more): void {
                    $box = make("a");
                    addAll($box, $more);
                    $values = $box->values;
                    /** @psalm-check-type-exact $values = list<"a"> */;
                }',
            ['26:21 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];

        yield 'compoundMixed' => [
            '<?php
                /** @template T of array<int> */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(array $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }
                /** @param Items<array<int>> $items */
                function takesInts(Items $items): void {}
                /** @param list<array> $more */
                function f(array $more): void {
                    $items = new Items([1]);
                    $items->add($more);
                    takesInts($items);
                }',
            [
                '16:33 MixedArgumentTypeCoercion: Type array<array-key, mixed>'
                    . ' should be a subtype of array<array-key, int>',
            ],
        ];

        yield 'nonEmptyMixed' => [
            '<?php
                /** @template T of non-empty-mixed */
                final class Items {
                    /** @var list<T> */
                    public array $keys = [];
                    /** @param T $key */
                    public function __construct(mixed $key) { $this->keys[] = $key; }
                    /** @param array<T> $keys */
                    public function add(array $keys): void { foreach ($keys as $key) { $this->keys[] = $key; } }
                }
                function f(array $more): void {
                    $items = new Items("a");
                    $items->add($more);
                    $keys = $items->keys;
                    /** @psalm-check-type-exact $keys = list<"a"> */;
                }',
            ['13:33 MixedArgumentTypeCoercion: Type mixed should be a subtype of non-empty-mixed'],
        ];

        yield 'emptyBag' => [
            '<?php
                /** @template T of array-key */
                final class Bag {
                    /** @param list<T> $values */
                    public function __construct(public array $values) {}
                    /** @param array<T> $values */
                    public function add(array $values): void { foreach ($values as $value) { $this->values[] = $value; } }
                }
                function f(array $more): void {
                    $bag = new Bag([]);
                    $bag->add($more);
                    $values = $bag->values;
                    /** @psalm-check-type-exact $values = list<array-key> */;
                }',
            ['11:31 MixedArgumentTypeCoercion: Type mixed should be a subtype of array-key'],
        ];
    }

    public function testAValueGivenToANestedVariableAfterItsHolderWasBuiltIsReportedOnce(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                final class Memo {
                    /** @param T $v */
                    public function set($v): void {}
                }

                /** @template T */
                final class Holder {
                    /** @param T $value */
                    public function __construct(public $value) {}
                }

                /** @param Holder<Memo<non-empty-string>> $h */
                function takesHolder(Holder $h): void {}

                function f(string $s): void {
                    $memo = new Memo();
                    $memo->set($s);
                    $holder = new Holder($memo);
                    takesHolder($holder);
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $issues = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->line_from . ':' . $issue->column_from . ' ' . $issue->type;
        }

        $this->assertSame(['19:32 ArgumentTypeCoercion'], $issues);
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerCallbacksOfAWidenedVariable')]
    public function testCallbacksOfAWidenedVariableAreReportedOnce(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':'
                    . $issue->column_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * A callback over a type variable that gained values after its construction
     * is checked against all of them, and a conflict is reported once.
     *
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerCallbacksOfAWidenedVariable(): iterable
    {
        $coll = '<?php
            final class A {}
            final class B {}
            final class C {}

            /** @template T */
            final class Coll {
                /** @param list<T> $items */
                public function __construct(private array $items) {}

                /** @param T $item */
                public function add($item): void { $this->items[] = $item; }

                /** @param callable(T): void $f */
                public function each(callable $f): void {}
            }
            ';

        yield 'objectCallbackTooNarrow' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([new A()]);
                    $c->add(new B());
                    $c->each(function (A $a): void {});
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 21:25: Type B should be a subtype of A',
            ],
        ];

        yield 'objectArrowCallbackTooNarrow' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([new A()]);
                    $c->add(new B());
                    $c->each(fn(A $a) => null);
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 21:25: Type B should be a subtype of A',
            ],
        ];

        yield 'scalarCallbackTooNarrow' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([1]);
                    $c->add("x");
                    $c->each(function (int $i): void {});
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 21:30: Type \'x\' should be a subtype of int',
            ],
        ];

        yield 'typedParamBoundsTheTemplateAnUntypedParamOfTheSameClosureSharesIt' => [
            'code' => '<?php
            /** @template T */
            final class Pairs {
                /** @param list<T> $items */
                public function __construct(private array $items) {}

                /** @param T $item */
                public function add($item): void { $this->items[] = $item; }

                /** @param callable(T, T): void $f */
                public function pair(callable $f): void {}
            }

            function f(): void {
                $c = new Pairs([1]);
                $c->pair(function ($x, int $y): void {});
                $c->add("x");
            }',
            'expected_issues' => [
                'IncompatibleTypeParameters 17:25: Type \'x\' should be a subtype of 1',
            ],
        ];

        yield 'callbackTakingNoConstructionSiteValue' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([new A()]);
                    $c->add(new B());
                    $c->each(function (C $x): void {});
                }',
            'expected_issues' => [
                'InvalidArgument 21:30: Argument 1 of Coll::each expects callable[impure](A):void, '
                    . 'but Closure[pure](C):void provided',
            ],
        ];

        yield 'callbackTakingEveryValue' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([new A()]);
                    $c->add(new B());
                    $c->each(function (object $x): void {});
                }',
            'expected_issues' => [],
        ];

        yield 'untypedCallbackBeforeAWideningAdd' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([1]);
                    $c->each(function ($x): void {});
                    $c->add("x");
                }',
            'expected_issues' => [],
        ];

        yield 'untypedCallbackBeforeAWideningAddInALoop' => [
            'code' => $coll . '
                function f(array $xs): void {
                    $c = new Coll([1]);
                    foreach ($xs as $_) {
                        $c->each(function ($x): void {});
                        $c->add("x");
                    }
                }',
            'expected_issues' => [],
        ];

        yield 'typedCallbackBeforeAWideningAdd' => [
            'code' => $coll . '
                function f(): void {
                    $c = new Coll([1]);
                    $c->each(function (int $x): void {});
                    $c->add("x");
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 21:29: Type \'x\' should be a subtype of 1',
            ],
        ];

        yield 'untypedCallbackOfAMethodTemplateBoundByAnArgument' => [
            'code' => $coll . '
                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): void $f
                 */
                function g(mixed $u, callable $f): void {}

                function f(): void {
                    g(1, function ($x): void {});
                    g(1, function (string $x): void {});
                }',
            'expected_issues' => [
                'InvalidScalarArgument 27:21: Type 1 should be a subtype of string',
            ],
        ];

        yield 'callbackAnalysedAgainForWhatItReturns' => [
            'code' => '<?php
                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): U $f
                 * @return U
                 */
                function iterate(mixed $u, callable $f): mixed {
                    return $f($u);
                }

                function f(): void {
                    iterate(0, function (int $x): int {
                        if ($x === 0) {
                            return 1;
                        }

                        undefined_function();

                        return $x + 1;
                    });
                }',
            'expected_issues' => [
                'UndefinedFunction 18:25: Function undefined_function does not exist, consider enabling the'
                    . ' allFunctionsGlobal config option if scanning legacy codebases',
            ],
        ];

        yield 'callbackAnalysedOnceForWhatItReturns' => [
            'code' => '<?php
                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): U $f
                 * @return U
                 */
                function iterate(mixed $u, callable $f): mixed {
                    return $f($u);
                }

                function f(): void {
                    $empty = [];
                    iterate("a", function (string $x) use ($empty): string {
                        echo $empty["k"];

                        return $x;
                    });
                }',
            'expected_issues' => [
                'EmptyArrayAccess 15:30: Cannot access value on empty array variable $empty',
                'MixedArgument 15:30: Argument 1 of echo cannot be mixed, expecting string',
            ],
        ];

        yield 'callbackReturningMixedItemsIsAnalysedOnce' => [
            'code' => '<?php
                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): U $f
                 * @return U
                 */
                function iterate(mixed $u, callable $f): mixed {
                    return $f($u);
                }

                /** @param array{n: int|null} $i */
                function f(array $i): void {
                    $last = 0;
                    iterate($i, function (array $x) use (&$last): array {
                        $last = $x["n"] === null ? 0 : $x["n"] + 1;

                        return ["n" => $last];
                    });
                    echo $last;
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 15:21: Type array<array-key, mixed> should be a subtype of'
                    . ' array{n: int|null}',
            ],
        ];

        yield 'variableWrittenByACallbackAnalysedAgain' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): U $f
                 * @return U
                 */
                function iterate(mixed $u, callable $f): mixed {
                    return $f($u);
                }

                /** @return Box<int> */
                function boxOfAnyInt(int $value): Box {
                    return new Box($value);
                }

                /**
                 * @template V
                 * @param V $value
                 * @return Box<V>
                 */
                function box(mixed $value): Box {
                    return new Box($value);
                }

                function f(): void {
                    $box = boxOfAnyInt(1);
                    iterate(0, function (int $x) use (&$box): int {
                        $box = box($x);

                        return $x + 1;
                    });
                    /** @psalm-trace $box */;
                }',
            'expected_issues' => [
                'Trace 39:45: $box: Box<`_2:int>|Box<int>',
            ],
        ];

        yield 'referenceToAVariableWrittenByACallbackAnalysedAgain' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $value */
                    public function __construct(public mixed $value) {}
                }

                /**
                 * @template U
                 * @param U $u
                 * @param callable(U): U $f
                 * @return U
                 */
                function iterate(mixed $u, callable $f): mixed {
                    return $f($u);
                }

                /** @return Box<int> */
                function boxOfAnyInt(int $value): Box {
                    return new Box($value);
                }

                /**
                 * @template V
                 * @param V $value
                 * @return Box<V>
                 */
                function box(mixed $value): Box {
                    return new Box($value);
                }

                function f(): void {
                    $box = boxOfAnyInt(1);
                    $alias = &$box;
                    iterate(0, function (int $x) use (&$box): int {
                        $box = box($x);

                        return $x + 1;
                    });
                    /** @psalm-trace $box, $alias */;
                }',
            'expected_issues' => [
                'Trace 40:53: $box: Box<`_2:int>|Box<int>',
                'Trace 40:53: $alias: Box<`_2:int>|Box<int>',
            ],
        ];

        yield 'untypedCallbackOfAConstrainedTemplateBoundByAnArgument' => [
            'code' => '<?php
                final class Response {}

                /**
                 * @template T of object
                 * @param T $v
                 * @param callable(T): void $f
                 */
                function withObject(object $v, callable $f): void {}

                /**
                 * @template K of array-key
                 * @template V
                 * @param array<K, V> $a
                 * @param callable(V, K): void $f
                 */
                function walk(array $a, callable $f): void {}

                /** @param array<string, int> $m */
                function f(Response $r, array $m): void {
                    withObject($r, function ($x): void {});
                    walk($m, function ($v, $k): void {});
                }',
            'expected_issues' => [],
        ];

        yield 'callbackNarrowerThanATemplateTheReceiverBinds' => [
            'code' => '<?php
                /** @template T of object */
                final class Box
                {
                    /** @param Closure(T): void $callback */
                    public function each(Closure $callback): void {}
                }

                /** @param Box<object> $box */
                function f(Box $box): void
                {
                    $box->each(function (stdClass $_item): void {});
                }',
            'expected_issues' => [
                'ArgumentTypeCoercion 12:32: Argument 1 of Box::each expects Closure[impure](object):void, '
                    . 'but parent type Closure[pure](stdClass):void provided',
            ],
        ];

        yield 'untypedCallbackOfATemplateTheReceiverBinds' => [
            'code' => '<?php
                /** @template T of object */
                final class Box
                {
                    /** @param Closure(T): void $callback */
                    public function each(Closure $callback): void {}
                }

                /** @param Box<stdClass> $box */
                function f(Box $box): void
                {
                    $box->each(function ($item): void {
                        /** @psalm-check-type-exact $item = stdClass */
                    });
                    $box->each(function (object $_item): void {});
                }',
            'expected_issues' => [],
        ];
    }

    /**
     * @param list<string> $expected_issues
     */
    #[DataProvider('providerBoundsOfReanalysedCode')]
    public function testBoundsOfReanalysedCodeAreReconciledOnce(string $code, array $expected_issues): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            $expected_issues,
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return iterable<string, array{code: string, expected_issues: list<string>}>
     * @psalm-pure
     */
    public static function providerBoundsOfReanalysedCode(): iterable
    {
        $sort = '<?php
            /** @param SplPriorityQueue<array{int, int}, string> $_queue */
            function sortIt(SplPriorityQueue $_queue): void {}
            ';

        yield 'foreachPassesOfAWidenedRange' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $q = new SplPriorityQueue();
                    $order = PHP_INT_MAX;
                    foreach ($ids as $id) {
                        $q->insert($id, [$m, --$order]);
                    }
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 12: Type list{mixed, int} should be a subtype of list{int, int}',
            ],
        ];

        yield 'nestedLoops' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $q = new SplPriorityQueue();
                    $order = PHP_INT_MAX;
                    foreach ($ids as $id) {
                        foreach ($ids as $id2) {
                            $q->insert($id . $id2, [$m, --$order]);
                        }
                    }
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 14: Type list{mixed, int} should be a subtype of list{int, int}',
            ],
        ];

        yield 'constructionAnalysedForEachReceiverType' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}
                }

                /** @param Box<int> $_b */
                function takesBoxOfInt(Box $_b): void {}

                final class TakesIntCallback {
                    /** @param Closure(int): void $_c */
                    public function m(Closure $_c): void {}
                }

                final class TakesStringCallback {
                    /** @param Closure(string): void $_c */
                    public function m(Closure $_c): void {}
                }

                function f(TakesIntCallback|TakesStringCallback $x): void {
                    $x->m(function ($v): void {
                        takesBoxOfInt(new Box($v));
                    });
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 23: Type string should be a subtype of int',
            ],
        ];

        yield 'conflictingInvariantArgumentsOfAConstructor' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @template T */
                final class Pair {
                    /**
                     * @param Box<T> $a
                     * @param Box<T> $b
                     */
                    public function __construct(public Box $a, public Box $b) {}

                    /** @param T $v */
                    public function set($v): void { $this->a->set($v); }
                }

                /**
                 * @param Box<int> $a
                 * @param Box<string> $b
                 */
                function f(Box $a, Box $b): void {
                    new Pair($a, $b);
                }',
            'expected_issues' => [
                'InvalidArgument 28: Incompatible types found for T (must have only one of int, string)',
            ],
        ];

        yield 'valueOutsideOfTheInvariantArgumentOfAConstructor' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @template T */
                final class Pair {
                    /**
                     * @param Box<T> $a
                     * @param Box<T> $b
                     */
                    public function __construct(public Box $a, public Box $b) {}

                    /** @param T $v */
                    public function set($v): void { $this->a->set($v); }
                }

                /** @param Box<int> $box */
                function f(Box $box): void {
                    $pair = new Pair($box, $box);
                    $pair->set("a");
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 26: Incompatible types found for type variable (\'a\' is not in int)',
            ],
        ];

        yield 'conflictingInvariantArgumentsForTwoTemplatesOfTheParent' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /**
                 * @template A
                 * @template B
                 */
                class Two {
                    /**
                     * @param Box<A> $a
                     * @param Box<B> $b
                     */
                    public function __construct(public Box $a, public Box $b) {}
                }

                /**
                 * @template T
                 * @extends Two<T, T>
                 */
                final class Twin extends Two {
                    /** @param T $v */
                    public function set($v): void { $this->a->set($v); }
                }

                /**
                 * @param Box<int> $a
                 * @param Box<string> $b
                 */
                function f(Box $a, Box $b): void {
                    new Twin($a, $b);
                    new Twin($a, $a);
                    new Twin(new Box(rand()), new Box(rand()));
                }',
            'expected_issues' => [
                'InvalidArgument 37: Incompatible types found for T (must have only one of int, string)',
            ],
        ];

        yield 'valueOutsideOfOneOfTheInvariantArgumentsOfAConstructor' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @template T */
                final class Pair {
                    /**
                     * @param Box<T> $a
                     * @param Box<T> $b
                     */
                    public function __construct(public Box $a, public Box $b) {}

                    /** @param T $v */
                    public function set($v): void { $this->a->set($v); }
                }

                /** @param Box<int> $box */
                function f(Box $box, int $i, string $s): void {
                    $pair = new Pair($box, new Box($i));
                    $pair->set($i);
                    $pair->set($s);
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 27: Incompatible types found for type variable (string is not in int, `_0:int)',
            ],
        ];

        yield 'suppressionWhereTheObjectIsBuiltAndIssueWhereItIsGiven' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @param Box<int> $_box */
                function takesBoxOfInt(Box $_box): void {}

                function f(string $s): void {
                    /** @psalm-suppress IncompatibleTypeParameters */
                    $box = new Box($s);
                    takesBoxOfInt($box);
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 17: Type string should be a subtype of int',
                'UnusedPsalmSuppress 15: This suppression is never used',
            ],
        ];

        yield 'conflictOfOneOfTheTemplatesOfTheParentReportedOnce' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /**
                 * @template A
                 * @template B
                 */
                class Three {
                    /**
                     * @param Box<A> $a
                     * @param Box<A> $a2
                     * @param Box<B> $b
                     */
                    public function __construct(public Box $a, public Box $a2, public Box $b) {}
                }

                /**
                 * @template T
                 * @extends Three<T, T>
                 */
                final class Trip extends Three {
                    /** @param T $v */
                    public function set($v): void { $this->a->set($v); }
                }

                /**
                 * @param Box<int> $a
                 * @param Box<string> $b
                 */
                function f(Box $a, Box $b): void {
                    new Trip($a, $b, $a);
                }',
            'expected_issues' => [
                'InvalidArgument 38: Incompatible types found for A (must have only one of int, string)',
            ],
        ];

        yield 'suppressionWhereTheOuterObjectIsBuiltAndIssueWhereTheInnerOneIs' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @param Box<Box<int>> $_box */
                function takesBoxOfBoxOfInt(Box $_box): void {}

                function f(): void {
                    $inner = new Box("a");
                    /** @psalm-suppress IncompatibleTypeParameters */
                    $outer = new Box($inner);
                    takesBoxOfBoxOfInt($outer);
                }',
            'expected_issues' => [
                "IncompatibleTypeParameters 15: Type 'a' should be a subtype of int",
                'UnusedPsalmSuppress 16: This suppression is never used',
            ],
        ];

        yield 'exactTypeConflictSuppressedWhereItIsReported' => [
            'code' => '<?php
                /** @template-covariant T */
                final class ReadOnlyBox {
                    /** @param callable(T): void $_f */
                    public function each(callable $_f): void {}
                }

                /** @return ReadOnlyBox<int> */
                function f(): ReadOnlyBox {
                    $box = new ReadOnlyBox();
                    /** @psalm-suppress IncompatibleTypeParameters */
                    $box->each(function (string $_s): void {});
                    return $box;
                }

                /** @return ReadOnlyBox<int> */
                function g(): ReadOnlyBox {
                    $box = new ReadOnlyBox();
                    $box->each(function (string $_s): void {});
                    return $box;
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 19: Incompatible types found for type variable (string is not in int)',
                'IncompatibleTypeParameters 19: Incompatible types found for type variable (string is not in int)',
            ],
        ];

        yield 'fourObjectsHoldingEachOtherGivenAsARecursiveType' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @psalm-type R = int|Box<R> */
                final class A {
                    /** @param R $_r */
                    public static function take(int|Box $_r): void {}

                    public static function f(): void {
                        $v0 = new Box(0);
                        $v1 = new Box(1);
                        $v2 = new Box(2);
                        $v3 = new Box(3);
                        $v0->set($v1);
                        $v0->set($v2);
                        $v0->set($v3);
                        $v1->set($v0);
                        $v1->set($v2);
                        $v1->set($v3);
                        $v2->set($v0);
                        $v2->set($v1);
                        $v2->set($v3);
                        $v3->set($v0);
                        $v3->set($v1);
                        $v3->set($v2);
                        self::take($v0);
                    }
                }',
            'expected_issues' => [],
        ];

        yield 'objectHoldingItselfAndAnotherValueGivenAsARecursiveType' => [
            'code' => '<?php
                /** @template T */
                final class Box {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}

                    /** @param T $v */
                    public function set($v): void { $this->v = $v; }
                }

                /** @psalm-type R = int|Box<R> */
                final class A {
                    /** @param R $_r */
                    public static function take(int|Box $_r): void {}

                    public static function f(): void {
                        $box = new Box("a");
                        $box->set($box);
                        self::take($box);
                    }
                }',
            'expected_issues' => [
                'IncompatibleTypeParameters 19: Type \'a\' should be a subtype of A::R',
            ],
        ];

        yield 'doWhileFirstIteration' => [
            'code' => $sort . '
                function f(mixed $m): void {
                    $q = new SplPriorityQueue();
                    $order = 10;
                    do {
                        $q->insert("a", [$m, --$order]);
                    } while ($order > 0);
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 11: Type list{mixed, int<0, 9>} should be a subtype of list{int, int}',
            ],
        ];

        yield 'closureCapturingByReference' => [
            'code' => $sort . '
                function f(mixed $m): void {
                    $q = new SplPriorityQueue();
                    $order = 10;
                    $insert = function () use (&$order, $q, $m): void {
                        $q->insert("a", [$m, --$order]);
                    };
                    $insert();
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 12: Type list{mixed, int} should be a subtype of list{int, int}',
            ],
        ];

        yield 'constructedInTheLoopCheckedAfterIt' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $order = PHP_INT_MAX;
                    $q = null;
                    foreach ($ids as $id) {
                        $q = new SplPriorityQueue();
                        $q->insert($id, [$m, --$order]);
                    }
                    if ($q !== null) {
                        sortIt($q);
                    }
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 14: Type list{mixed, int} should be a subtype of list{int, int}',
            ],
        ];

        yield 'loopWithASinglePass' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $q = new SplPriorityQueue();
                    foreach ($ids as $id) {
                        $q->insert($id, [$m, 1]);
                    }
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 11: Type list{mixed, 1} should be a subtype of list{int, int}',
            ],
        ];

        yield 'constructedInAPassCheckedInTheNextOne' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $q = null;
                    foreach ($ids as $id) {
                        if ($q !== null) {
                            sortIt($q);
                        }
                        $q = new SplPriorityQueue();
                        $q->insert($id, [$m, 1]);
                    }
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 10: Type list{mixed, 1} should be a subtype of list{int, int}',
            ],
        ];

        yield 'constructedInADoWhileIterationCheckedInTheNextOne' => [
            'code' => $sort . '
                function f(mixed $m): void {
                    $q = null;
                    do {
                        if ($q !== null) {
                            sortIt($q);
                        }
                        $q = new SplPriorityQueue();
                        $q->insert("a", [$m, 1]);
                    } while (rand(0, 1));
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 9: Type list{mixed, 1} should be a subtype of list{int, int}',
            ],
        ];

        yield 'constructedInAClosureAssigningByReference' => [
            'code' => $sort . '
                function f(mixed $m): void {
                    $q = null;
                    $construct = function () use (&$q, $m): void {
                        $q = new SplPriorityQueue();
                        $q->insert("a", [$m, 1]);
                    };
                    $construct();
                    if ($q !== null) {
                        sortIt($q);
                    }
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 13: Type list{mixed, 1} should be a subtype of list{int, int}',
            ],
        ];

        yield 'closurePassedAsArgument' => [
            'code' => $sort . '
                /** @param list<string> $ids */
                function f(array $ids, mixed $m): void {
                    $q = new SplPriorityQueue();
                    usort($ids, function (string $a, string $_b) use ($q, $m): int {
                        $q->insert($a, [$m, 1]);
                        return 0;
                    });
                    sortIt($q);
                }',
            'expected_issues' => [
                'MixedArgumentTypeCoercion 12: Type list{mixed, 1} should be a subtype of list{int, int}',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'nullAndFalseAssignedToAPropertyRecordABoundOnATypeVariable' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class A {
                        /** @var T */
                        public $prop;

                        /**
                         * @param T $value
                         */
                        public function __construct($value) {
                            $this->prop = $value;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->prop;
                        }
                    }

                    $obj = new A(1);
                    $obj->prop = null;
                    $obj->prop = false;
                    $r = $obj->get();',
                'assertions' => [
                    '$r===' => '1|false|null',
                ],
            ],
            'nullAndFalseArgumentsRecordABoundOnATypeVariable' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class A {
                        /**
                         * @param T $value
                         */
                        public function __construct(public $value) {}

                        /**
                         * @param T $value
                         */
                        public function set($value): void {
                            $this->value = $value;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->value;
                        }
                    }

                    $obj = new A(1);
                    $obj->set(null);
                    $obj->set(false);
                    $r = $obj->get();',
                'assertions' => [
                    '$r===' => '1|false|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullableVariableGivenToAParamOfATypeVariableKeepsItsNull' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function enqueue(?string $name): void {
                        $names = new SplQueue();
                        $names->enqueue($name);
                        if ($name === null) {
                            echo "no name";
                        }
                    }',
            ],
            'nullVariableGivenToObjectsBuiltBeforeAndInALoopKeepsItsNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /**
                         * @param T $value
                         */
                        public function __construct(public mixed $value) {}

                        /**
                         * @param T $value
                         */
                        public function set(mixed $value): void {
                            $this->value = $value;
                        }
                    }

                    $box = new Box(2);
                    $value = null;
                    foreach ([1, 2] as $_) {
                        $box->set($value);
                        $box = new Box(null);
                    }',
                'assertions' => [
                    '$value===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullableVariableGivenToANativeIntParamOfATypeVariableLosesItsNull' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     */
                    final class Box {
                        /**
                         * @param T $value
                         */
                        public function __construct(public int $value) {}

                        /**
                         * @param T $value
                         */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    /** @var ?int */
                    $value = 1;
                    $box = new Box(2);
                    $box->set($value);',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => ['IncompatibleTypeParameters'],
                'php_version' => '8.0',
            ],
            'nullableVariableGivenToATypeVariableWhoseConstraintRejectsNullLosesItsNull' => [
                'code' => '<?php
                    declare(strict_types=1);

                    function add(?DateTime $object): void {
                        $storage = new SplObjectStorage();
                        $storage->offsetSet($object);
                        echo $object->format("c");
                    }',
                'assertions' => [],
                'ignored_issues' => ['IncompatibleTypeParameters'],
            ],
            'nullVariableGivenToAParamOfATypeVariableThatRejectsNullKeepsItsNull' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     */
                    final class Box {
                        /**
                         * @param T $value
                         */
                        public function __construct(public int $value) {}

                        /**
                         * @param T $value
                         */
                        public function set(int $value): void {
                            $this->value = $value;
                        }
                    }

                    $box = new Box(2);
                    $value = null;
                    foreach ([1, 2] as $_) {
                        $box->set($value);
                        $box = new Box(3);
                    }',
                'assertions' => [
                    '$value===' => 'null',
                ],
                'ignored_issues' => ['IncompatibleTypeParameters'],
                'php_version' => '8.0',
            ],
            'aBoundRecordedAfterTheTypeWasPrintedIsInItsId' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /**
                         * @param T $v
                         */
                        public function set($v): void {}

                        /**
                         * @param Box<int> $v
                         */
                        public function setIntBox(Box $v): void {}
                    }

                    /** @var Box<string> */
                    $strings = new Box();
                    $ints = new Box();
                    $strings->setIntBox($ints);',
                'assertions' => [
                    '$ints===' => 'Box<`_1:int>',
                    '$ints' => 'Box<int>',
                ],
            ],
            'constructorClassStringOrTemplateParamIsBoundToTheTemplateOfAClassString' => [
                'code' => '<?php
                    /** @template TModel */
                    final class Select
                    {
                        /** @param class-string<TModel>|string|TModel $model */
                        public function __construct(public mixed $model) {}
                    }

                    /** @template TModel */
                    final class QB
                    {
                        /** @param class-string<TModel>|TModel|string $model */
                        public function __construct(private readonly string|object $model) {}

                        /** @return Select<TModel> */
                        public function select(): Select
                        {
                            return new Select(model: $this->model);
                        }

                        /**
                         * @param class-string<TModel> $class
                         * @return Select<TModel>
                         */
                        public function selectClass(string $class): Select
                        {
                            return new Select($class);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructorClassStringOrTemplateParamIsBoundToTheClassOfALiteralClassString' => [
                'code' => '<?php
                    final class Foo {}

                    /** @template T */
                    final class Select
                    {
                        /** @param class-string<T>|string|T $model */
                        public function __construct(public mixed $model) {}
                    }

                    /** @return Select<Foo> */
                    function f(): Select
                    {
                        return new Select(Foo::class);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorArrayOrBareTemplateParamIsBoundByTheItemsOfAnArrayArgument' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class MArr
                    {
                        /** @param array<TKey, TValue>|TValue $input */
                        public function __construct(mixed $input = []) {}

                        /** @param Closure(TValue, TKey): bool $f */
                        public function filter(Closure $f): void {}
                    }

                    $default = new MArr();
                    $default->filter(fn (string $p): bool => $p !== "");

                    /** @var list<non-empty-string> $list */
                    $list = ["a"];
                    $of_list = new MArr($list);
                    $of_list->filter(fn (string $p): bool => strlen($p) > 3);

                    $of_string = new MArr("x");',
                'assertions' => [
                    '$default===' => 'MArr<`_0:never, `_1:never>',
                    '$of_list===' => 'MArr<`_2:int<0, max>, `_3:non-empty-string>',
                    '$of_string===' => "MArr<`_4:array-key, `_5:'x'>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorClassStringParamsAreBoundByEachArgument' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /** @template T */
                    final class Pair
                    {
                        /**
                         * @param class-string<T> $a
                         * @param class-string<T> $b
                         */
                        public function __construct(string $a, string $b) {}

                        /** @param T $t */
                        public function set(mixed $t): void {}
                    }

                    $pair = new Pair(Foo::class, Bar::class);
                    $pair->set(new Bar());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundConstructorTemplateHeldBySiblingConstraints' => [
                'code' => '<?php
                    /**
                     * @template TItem of int
                     * @template TList as list<TItem>
                     */
                    final class Lists {
                        public function __construct() {}

                        /** @param TList $list */
                        public function add(array $list): void {}
                    }

                    /**
                     * @template T1 of int
                     * @template T2 of list<T1>
                     * @template T3 of list<T2>
                     */
                    final class Chain {
                        public function __construct() {}

                        /** @param T3 $lists */
                        public function add(array $lists): void {}
                    }

                    /** @param Iterator<int, SplFileInfo> $files */
                    function f(Iterator $files, RecursiveDirectoryIterator $dir): void {
                        $lists = new Lists();
                        $lists->add([1, 2]);
                        $lists->add([3]);

                        $chain = new Chain();
                        $chain->add([[1]]);

                        $all = new AppendIterator();
                        $all->append($files);
                        $all->append(new RecursiveIteratorIterator($dir));
                    }',
            ],
            'unboundConstructorTemplateHeldByInvariantSiblingConstraint' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @template TBox of Box<T>
                     */
                    final class Shelf {
                        public function __construct() {}

                        /** @param TBox $box */
                        public function put(Box $box): void {}
                    }

                    /**
                     * @param Box<int> $a
                     * @param Box<int> $b
                     */
                    function f(Box $a, Box $b): void {
                        $shelf = new Shelf();
                        $shelf->put($a);
                        $shelf->put($b);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundConstructorTemplateHeldByAWideningBoundSibling' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TIterator of Iterator<int, TValue>
                     */
                    final class Holder {
                        /** @param TValue $value */
                        public function __construct($value) {}

                        /** @param TIterator $iterator */
                        public function put(Iterator $iterator): void {}
                    }

                    /** @param Iterator<int, int> $ints */
                    function f(Iterator $ints): void {
                        $holder = new Holder("x");
                        $holder->put($ints);
                    }',
            ],
            'unboundConstructorTemplateViolatingSiblingConstraintIsSuppressed' => [
                'code' => '<?php
                    /**
                     * @template TItem of int
                     * @template TList as list<TItem>
                     */
                    final class Lists {
                        public function __construct() {}

                        /** @param TList $list */
                        public function add(array $list): void {}
                    }

                    function f(): void {
                        $lists = new Lists();
                        /** @psalm-suppress IncompatibleTypeParameters */
                        $lists->add(["a"]);
                    }',
            ],
            'falseArgumentRecordsABoundOnATypeVariable' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class A {
                        /**
                         * @param T $value
                         */
                        public function __construct($value) {}

                        /**
                         * @param T $value
                         */
                        public function takeValue($value): void {}
                    }

                    /** @var bool */
                    $value = true;
                    $obj = new A($value);
                    $obj->takeValue(false);',
            ],
            'magicPropertyOfObjectsBuiltEmptyOnEachBranch' => [
                'code' => '<?php
                    /**
                     * @template K as string
                     * @template V
                     */
                    final class Bag {
                        /** @var array<K, V> */
                        private array $properties;

                        /**
                         * @param array<K, V> $properties
                         * @psalm-mutation-free
                         */
                        public function __construct(array $properties) {
                            $this->properties = $properties;
                        }

                        /**
                         * @param K $name
                         * @return V
                         * @psalm-mutation-free
                         */
                        public function __get(string $name): mixed {
                            return $this->properties[$name];
                        }

                        /**
                         * @param K $name
                         * @param V $value
                         * @psalm-external-mutation-free
                         */
                        public function __set(string $name, mixed $value): void {
                            $this->properties[$name] = $value;
                        }
                    }

                    /**
                     * @param list<string> $keys
                     * @return array<string, Bag>
                     */
                    function count_keys(array $keys, bool $fresh): array {
                        $bags = [];
                        foreach ($keys as $key) {
                            if ($fresh || !isset($bags[$key])) {
                                $bag = new Bag([]);
                                $bag->count = 0;
                                $bags[$key] = $bag;
                            } else {
                                $bag = $bags[$key];
                            }
                            $bag->count = 1;
                        }
                        return $bags;
                    }',
                // __set() doesn't bind the variables of an object built empty
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicPropertyAssignment'],
                'php_version' => '8.0',
            ],
            'paramOfATemplateOrNullTakesAValueForAnObjectBuiltEmpty' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     */
                    final class Bag {
                        /** @param array<K, V> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param K|null $key
                         * @param V $value
                         */
                        public function set(int|string|null $key, mixed $value): void {}
                    }

                    $bag = new Bag();
                    $bag->set("x", 1);
                    $bag->set(null, 2);',
                'assertions' => [],
                'ignored_issues' => ['UnusedProperty'],
                'php_version' => '8.0',
            ],
            'objectBuiltEmptyThenFilled' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var array<T> */
                        private array $items = [];

                        /** @param array<T> $items */
                        public function __construct(array $items = []) {
                            foreach ($items as $item) {
                                $this->items[] = $item;
                            }
                        }

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /** @return T */
                        public function get(): mixed { return $this->items[0]; }

                        /** @return array<T> */
                        public function all(): array { return $this->items; }

                        /** @return array<T|null> */
                        public function allOrNull(): array { return $this->items; }

                        /** @param callable(T): void $callback */
                        public function each(callable $callback): void { array_map($callback, $this->items); }
                    }

                    $default = new Bag();
                    $still_empty = $default->first();
                    $default->push("hello");
                    $first = $default->first();
                    $get = $default->get();
                    $all = $default->all();
                    $all_or_null = $default->allOrNull();
                    echo $first === null ? "empty" : strlen($first);

                    $given = new Bag([]);
                    $given->push("hello");
                    $first_of_given = $given->first();
                    $given->each(static function (string $item): void { echo $item; });',
                'assertions' => [
                    '$still_empty' => 'null',
                    '$first===' => '\'hello\'|null',
                    '$get===' => '\'hello\'',
                    '$all' => 'array<array-key, string>',
                    '$all_or_null' => 'array<array-key, null|string>',
                    '$first_of_given===' => '\'hello\'|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyFromAnIterableThenFilled' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var array<T> */
                        private array $items = [];

                        /** @param iterable<T> $items */
                        public function __construct(iterable $items = []) {
                            foreach ($items as $item) {
                                $this->items[] = $item;
                            }
                        }

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    $bag = new Bag();
                    foreach ([1, 2] as $number) {
                        $bag->push($number);
                    }
                    $first = $bag->first();',
                'assertions' => [
                    '$first===' => '1|2|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'arraysGivenToAnIterableWidenItsTypeVariables' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     */
                    final class Pairs {
                        /** @var list<K> */
                        public array $keys;
                        /** @var list<V> */
                        public array $values;

                        /**
                         * @param K $key
                         * @param V $value
                         */
                        public function __construct(mixed $key, mixed $value) {
                            $this->keys = [$key];
                            $this->values = [$value];
                        }

                        /** @param iterable<K, V> $pairs */
                        public function add(iterable $pairs): void {
                            foreach ($pairs as $key => $value) {
                                $this->keys[] = $key;
                                $this->values[] = $value;
                            }
                        }
                    }

                    $list = new Pairs(0, "a");
                    $list->add([1.5, true]);
                    $list_key = $list->keys[0];
                    $list_value = $list->values[0];

                    $shape = new Pairs("a", 1);
                    $shape->add(["b" => null]);
                    $shape_key = $shape->keys[0];
                    $shape_value = $shape->values[0];

                    $empty = new Pairs("a", 1);
                    $empty->add([]);
                    $empty_value = $empty->values[0];',
                'assertions' => [
                    '$list_key===' => 'int<0, 1>',
                    '$list_value===' => '\'a\'|float(1.5)|true',
                    '$shape_key===' => '\'a\'|\'b\'',
                    '$shape_value===' => '1|null',
                    '$empty_value===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectsBuiltEmptyFilledOnOneBranch' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var array<T> */
                        private array $items = [];

                        /** @param array<T> $items */
                        public function __construct(array $items = []) {
                            foreach ($items as $item) {
                                $this->items[] = $item;
                            }
                        }

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /** @return T */
                        public function get(): mixed { return $this->items[0]; }
                    }

                    $filled = new Bag();
                    $filled->push("hello");
                    $empty = new Bag();
                    if (rand(0, 1)) {
                        $either = $empty;
                    } else {
                        $either = $filled;
                    }
                    $get = $either->get();
                    $either->push(5);
                    $first = $either->first();
                    $first_of_empty = $empty->first();',
                'assertions' => [
                    '$get===' => '\'hello\'',
                    '$first===' => '\'hello\'|5|null',
                    '$first_of_empty===' => '5|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectsBuiltEmptyMergedIntoEachOther' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var array<T> */
                        private array $items = [];

                        /** @param array<T> $items */
                        public function __construct(array $items = []) {
                            foreach ($items as $item) {
                                $this->items[] = $item;
                            }
                        }

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @param Bag<T> $other */
                        public function merge(Bag $other): void { $this->items = [...$this->items, ...$other->items]; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    $left = new Bag();
                    $right = new Bag();
                    $left->merge($right);
                    $right->merge($left);
                    $first_of_empty = $left->first();
                    $right->push(5);
                    $first = $right->first();',
                'assertions' => [
                    '$first_of_empty===' => 'null',
                    '$first===' => '5|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyTakesTheTypeOfTheGenericPropertyItIsAssignedTo' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string> */
                        public Bag $bag;

                        public function __construct() {
                            $b = new Bag();
                            $this->bag = $b;
                            $this->load();
                            $first = $b->first();
                            if ($first !== null) {
                                echo strlen($first);
                            }
                        }

                        private function load(): void { $this->bag->push("x"); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nestedVariableReadsEveryValueThatFlowedIntoIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var list<T> */
                        private array $items = [];
                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @template U */
                    final class Gen {
                        /** @var Bag<list<U>> */
                        public Bag $lists;
                        /** @var U */
                        public mixed $u;
                        /** @param U $u */
                        public function __construct(mixed $u) { $this->u = $u; $this->lists = new Bag(); }
                        /** @param U $u */
                        public function set(mixed $u): void { $this->u = $u; }
                    }

                    function pushBeforeSet(): void {
                        $g = new Gen("a");
                        $g->lists->push(["b"]);
                        $g->set("b");
                    }
                    function pushAfterSet(): void {
                        $g = new Gen("a");
                        $g->set("b");
                        $g->lists->push(["b"]);
                    }
                    function newValueAfterSet(): void {
                        $g = new Gen("a");
                        $g->set("b");
                        $g->lists->push([1]);
                    }
                    function newValueBeforeSet(): void {
                        $g = new Gen("a");
                        $g->lists->push([1]);
                        $g->set("b");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nestedVariableAmphpIterateReductionIsNotAFalsePositive' => [
                'code' => '<?php
                    /** @template-covariant T */ final class Fut {}
                    /** @template T */ final class WeakRef {
                        /** @param T $v */ private function __construct(private mixed $v) {}
                        /** @template V @param V $v @return WeakRef<V> */
                        public static function create(mixed $v): self { return new self($v); }
                        /** @return T|null */ public function get(): mixed { return $this->v; }
                    }
                    /** @template Tk of array-key @template Tv */ final class It {
                        /** @param Tk $key @param Fut<Tv> $future */
                        public function enqueue(int|string $key, Fut $future): void {}
                    }
                    /** @template Tk of array-key @template Tv @param iterable<Tk, Fut<Tv>> $futures */
                    function iterate(iterable $futures): void {
                        $iterator = new It();
                        if (\is_array($futures)) {
                            foreach ($futures as $key => $future) { $iterator->enqueue($key, $future); }
                        } else {
                            $ref = WeakRef::create($iterator);
                            $enqueue = static function (Fut $future, int|string $key) use ($ref): void {
                                $ref->get()?->enqueue($key, $future);
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'MixedMethodCall', 'LessSpecificReturnType'],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyTakesTheTypeOfThePropertyOfAGenericObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    /** @template U */
                    final class Holder {
                        /** @var Bag<U>|null */
                        public ?Bag $bag = null;

                        /** @param U $value */
                        public function __construct(private mixed $value) {}

                        /** @param U $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        public function load(): void { $this->bag?->push($this->value); }
                    }

                    /** @param Holder<string> $holder */
                    function f(Holder $holder): string {
                        $b = new Bag();
                        $holder->bag = $b;
                        return $b->first() ?? "none";
                    }

                    $holder = new Holder("a");
                    $b = new Bag();
                    $holder->bag = $b;
                    $holder->load();
                    $first = $b->first();
                    $b->push("b");',
                'assertions' => [
                    '$first===' => '\'a\'|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToAPropertyOnEachBranch' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Strings {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    final class Ints {
                        /** @var Bag<int>|null */
                        public ?Bag $bag = null;
                    }

                    function assignToEither(Strings|Ints $holder): void {
                        $holder->bag = new Bag();
                    }

                    function assignOrFill(Strings $strings, bool $condition): void {
                        $b = new Bag();
                        if ($condition) {
                            $strings->bag = $b;
                            return;
                        }
                        $b->push(1);
                    }

                    function assignOnEachBranch(Strings $strings, Ints $ints, bool $condition): int|string|null {
                        $b = new Bag();
                        if ($condition) {
                            $strings->bag = $b;
                        } else {
                            $ints->bag = $b;
                        }
                        return $b->first();
                    }

                    $strings = new Strings();
                    $b = new Bag();
                    if (rand(0, 1)) {
                        $strings->bag = $b;
                    }
                    $first = $b->first();',
                'assertions' => [
                    '$first' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToAPropertyInACondition' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    if (($holder->bag = $b) && rand(0, 1)) {
                        echo $b->first() ?? "none";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToAPropertyOfSeveralTypes' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Strings {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    final class Ints {
                        /** @var Bag<int>|null */
                        public ?Bag $bag = null;
                    }

                    final class Holder {
                        /** @var Bag<int>|Bag<string>|null */
                        public ?Bag $either = null;

                        /** @var Bag<string>|object|null */
                        public ?object $any = null;
                    }

                    /** @param Bag<int>|Bag<string> $bag */
                    function takesEither(Bag $bag): void {}

                    /** @return Bag<int>|Bag<string> */
                    function assignTwice(Holder $one, Holder $other): Bag {
                        $b = new Bag();
                        $one->either = $b;
                        $other->either = $b;
                        takesEither($b);
                        return $b;
                    }

                    /** @param list<Holder> $holders */
                    function assignInALoop(array $holders): void {
                        $b = new Bag();
                        foreach ($holders as $holder) {
                            $holder->either = $b;
                        }
                    }

                    function assignToObjectsOfSeveralTypes(Strings|Ints $one, Strings|Ints $other): void {
                        $b = new Bag();
                        $one->bag = $b;
                        $other->bag = $b;
                    }

                    function assignToAny(Holder $holder): void {
                        $b = new Bag();
                        $holder->any = $b;
                        $b->push(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'copyOfAnObjectBuiltEmptyHasItsOwnType' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $strings = null;

                        /** @var Bag<int>|null */
                        public ?Bag $ints = null;
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    $copy = clone $b;
                    $holder->strings = $b;
                    $first_of_copy = $copy->first();
                    $holder->ints = $copy;
                    $first = $b->first();

                    $filled = new Bag();
                    $copy_of_filled = clone $filled;
                    $filled->push("a");
                    $first_of_copy_of_filled = $copy_of_filled->first();

                    /** @param SplObjectStorage<stdClass, string> $storage */
                    function takesStrings(SplObjectStorage $storage): void {}

                    /** @param SplObjectStorage<stdClass, int> $storage */
                    function takesInts(SplObjectStorage $storage): void {}

                    $storage = new SplObjectStorage();
                    $copy_of_storage = clone $storage;
                    takesStrings($storage);
                    takesInts($copy_of_storage);',
                'assertions' => [
                    '$first_of_copy' => 'null',
                    '$first' => 'null|string',
                    '$first_of_copy_of_filled' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToAPropertyThenFilledWithWhatItTakes' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;

                        /** @var Bag<int>|Bag<string>|null */
                        public ?Bag $either = null;

                        public ?Bag $raw = null;
                    }

                    $holder = new Holder();

                    $b = new Bag();
                    foreach (["a", "b"] as $item) {
                        $holder->bag = $b;
                        $b->push($item);
                    }
                    (new Holder())->bag = $b;

                    $either = new Bag();
                    $holder->either = $either;
                    $either->push(1);

                    $raw = new Bag();
                    $holder->raw = $raw;
                    $first_of_raw = $raw->first();
                    $raw->push(1);',
                'assertions' => [
                    '$first_of_raw' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToCovariantProperties' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Reader {
                        /** @return T|null */
                        public function first(): mixed;
                    }

                    /**
                     * @template T
                     * @implements Reader<T>
                     */
                    final class Bag implements Reader {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Reader<string>|null */
                        public ?Reader $strings = null;

                        /** @var Reader<string|int>|null */
                        public ?Reader $scalars = null;
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    $holder->scalars = $b;
                    $holder->strings = $b;
                    $b->push("a");
                    $first = $b->first();',
                'assertions' => [
                    '$first===' => '\'a\'|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'possiblyEmptyArray' => [
                'code' => '<?php
                    /**
                     * @template TTKey as array-key
                     * @template TTValue
                     */
                    final class XIteratorOnArray {
                        /** @param array<TTKey, TTValue> $array */
                        public function __construct(array $array = []) {}
                        /** @param callable(TTValue, TTKey): mixed $func */
                        public function sortBy(callable $func): void {}
                    }

                    class Foo {}

                    /**
                     * @param array<Foo> $users
                     * @return XIteratorOnArray<array-key, Foo>
                     */
                    function filter(array $users): XIteratorOnArray {
                        return new XIteratorOnArray($users);
                    }',
            ],
            'multipleReturnTypes' => [
                'code' => '<?php
                    /** @template-covariant TKey */
                    class It {
                        /** @param array<TKey, mixed> $array */
                        public function __construct(array $array = []) {}
                        /**
                         * @param callable(TKey): mixed $func
                         */
                        public function sortBy(callable $func): void {}
                    }

                    /** @return It<string>|It<int> */
                    function takeNew(): It {
                        return random_int(0, 1) === 0 ? new It([0]) : new It(["hello"]);
                    }',
            ],
            'multipleReturnTypesNotCovariant' => [
                'code' => '<?php
                    /** @template TKey */
                    class It {
                        /** @param array<TKey, mixed> $array */
                        public function __construct(array $array = []) {}
                        /**
                         * @param callable(TKey): mixed $func
                         */
                        public function sortBy(callable $func): void {}
                    }

                    /** @return It<string>|It<int> */
                    function takeNew(): It {
                        return random_int(0, 1) === 0 ? new It([0]) : new It(["hello"]);
                    }',
            ],
            'emptyConstructionAgainstUnionKeyReturn' => [
                // an empty `new It()` returned where the declared type is a
                // union of two key instantiations (It<string>|It<int>). Hack
                // accepts this: it localizes the declared union to
                // It<string|int> (covariant), so the variable only gains an
                // upper bound.
                'code' => '<?php
                    /** @template-covariant TKey */
                    class It {
                        /** @param array<TKey, mixed> $array */
                        public function __construct(array $array = []) {}
                        /**
                         * @param callable(TKey): mixed $func
                         */
                        public function sortBy(callable $func): void {}
                    }

                    /** @return It<string>|It<int> */
                    function takeNew(): It {
                        return new It();
                    }',
            ],
            'methodCallOnIteratorElement' => [
                'code' => '<?php
                    final class User {
                        public function getId(): ?int { return null; }
                    }

                    /** @template TTValue */
                    final class XIteratorOnArray {
                        /** @param array<TTValue> $array */
                        public function __construct(array $array = []) {}
                        /** @param callable(TTValue, TTValue): mixed $func */
                        public function sortBy(callable $func): void {}
                        /** @return list<TTValue> */
                        public function toArray(): array { throw new \Exception("stub"); }
                    }

                    /** @param array<User> $users */
                    function prepareData(array $users): void {
                        $users = (new XIteratorOnArray($users))->toArray();
                        foreach ($users as $user) {
                            $user->getId();
                        }
                    }',
            ],
            'arrayAccess' => [
                'code' => '<?php
                    /** @template TTValue */
                    final class a {
                        /** @param non-empty-array<TTValue> $array */
                        public function __construct(array $array = [0]) {}
                        /** @param callable(TTValue, TTValue): mixed $func */
                        public function sortBy(callable $func): void {}
                        /** @return non-empty-list<TTValue> */
                        public function toArray(): array { throw new \Exception("stub"); }
                    }

                    function match2(): void {
                        $r = (new a([[1, 2]]))->toArray();
                        echo (string) $r[0][0];
                    }',
            ],
            'arrayAccessOnNestedTypeVariableElement' => [
                // a type variable whose bound is itself another type variable
                // (the element of a `list<TValue>` whose TValue was inferred
                // from an `array<string, TValue>` that already held a variable)
                // must resolve through the whole chain to its concrete array
                // bound, not stop one level short and be rejected as a non-array
                // (InvalidArrayAccess).
                'code' => '<?php
                    /** @template TValue */
                    final class XIter {
                        /** @param array<TValue> $array */
                        public function __construct(array $array = []) {}
                        /** @param callable(TValue, TValue): mixed $func */
                        public function sortBy(callable $func): void {}
                        /** @return array<string, TValue> */
                        public function toAssoc(): array { throw new \Exception("stub"); }
                        /** @return list<TValue> */
                        public function toList(): array { throw new \Exception("stub"); }
                    }

                    /** @param array<array{id: int}> $rows */
                    function run(array $rows): void {
                        $assoc = (new XIter($rows))->toAssoc();
                        $list = (new XIter($assoc))->toList();
                        foreach ($list as $row) {
                            echo $row["id"];
                        }
                    }',
            ],
            'methodCallOnTypeVariableArrayElement' => [
                // a type variable that surfaces as an array value (here through
                // a conditional `@return`) and is then read out and used as a
                // method-call receiver must resolve to its object bound rather
                // than crash the nullability-stripping that follows a call on a
                // from-docblock receiver ("We must have some types here!").
                'code' => '<?php
                    /** @template TValue */
                    final class XIter {
                        /** @param array<TValue> $array */
                        public function __construct(array $array = []) {}
                        /**
                         * @template TCallback as (callable(TValue): mixed)|null
                         * @param TCallback $callback
                         * @return array<string, (TCallback is null ? TValue : mixed)>
                         */
                        public function toAssocArray(?callable $callback = null): array {
                            throw new \Exception("stub");
                        }
                    }

                    final class OrgFilter {
                        public function getIdStr(): string { return ""; }
                    }

                    /**
                     * @param array<OrgFilter> $orgs
                     * @return array<string, list<OrgFilter>>
                     */
                    function groupThem(array $orgs): array { throw new \Exception("stub"); }

                    /**
                     * @param array<OrgFilter> $orgs
                     * @return list<string>
                     */
                    function run(array $orgs): array {
                        $byType = groupThem($orgs);
                        foreach ($byType as $type => $grp) {
                            $byType[$type] = (new XIter($grp))->toAssocArray();
                        }
                        $out = [];
                        foreach ($byType as $inFilter) {
                            if (array_key_exists("x", $inFilter)) {
                                $out[] = $inFilter["x"]->getIdStr();
                            }
                        }
                        return $out;
                    }',
            ],
            'castTypeVariableToString' => [
                // a type variable read out of a `list<TValue>` element is
                // castable through the bound its construction inferred;
                // `(string) $var` must resolve it rather than reject the bare
                // variable (InvalidCast "`_N cannot be cast to string").
                'code' => '<?php
                    /** @template TValue */
                    final class XIter {
                        /** @param array<TValue> $array */
                        public function __construct(array $array) {}
                        /** @param callable(TValue, TValue): mixed $func */
                        public function sortBy(callable $func): void {}
                        /** @return list<TValue> */
                        public function toArray(): array { throw new \Exception("stub"); }
                    }

                    function run(): void {
                        foreach ((new XIter([1]))->toArray() as $v) {
                            echo (string) $v;
                        }
                    }',
            ],
            'propertyFetchThenMethodCallOnElement' => [
                // a type variable reached through a property fetch is the object
                // it was inferred to be; the method call resolves through its
                // bounds (Hack: no errors).
                'code' => '<?php
                    final class User { public function getId(): int { return 0; } }

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}
                        /** @param callable(T, T): mixed $func */
                        public function sortBy(callable $func): void {}
                    }

                    function pchain(): void {
                        $b = new Box(new User());
                        echo $b->value->getId();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nestedConstructionElementArithmetic' => [
                // nested `new Box(new Box(5))`: the inner element resolves to int
                // and supports arithmetic (Hack: no errors).
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public $value) {}
                        /** @param callable(T, T): mixed $func */
                        public function sortBy(callable $func): void {}
                    }

                    function nested(): void {
                        $bb = new Box(new Box(5));
                        $inner = $bb->value;
                        echo $inner->value + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boxStoredInAPairThatTheBoxIsGivenAnotherBoxTerminates' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function set($v): void {}
                    }

                    /** @template T */
                    final class Pair {
                        /** @param Box<T> $b */
                        public function add(Box $b): void {}
                    }

                    function f(): void {
                        $p = new Pair();
                        $box = new Box();
                        $p->add($box);
                        $box->set(new Box());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boxesGivenEachOtherTerminate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T $v */
                        public function add(mixed $v): void {
                            $this->items[] = $v;
                        }

                        /** @return list<T> */
                        public function all(): array {
                            return $this->items;
                        }
                    }

                    $a = new Box();
                    $b = new Box();
                    $a->add($b);
                    $b->add($a);
                    $a->add(1);
                    $x = $a->all();',
                'assertions' => [
                    '$a===' => 'Box<`_0:1|Box<`_1:Box<`_0>>>',
                    '$x===' => 'list<`_0:1|Box<`_1:Box<`_0>>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultHoldingItselfGivenWithADeclaredTypeForTheSameTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    /**
                     * @template V
                     * @param V $item
                     * @return Box<V>
                     */
                    function make(mixed $item): Box { return new Box($item); }

                    /**
                     * @template T
                     * @param Box<T> $a
                     * @param Box<T> $b
                     */
                    function pair(Box $a, Box $b): void { $a->all(); $b->all(); }

                    /** @param Box<int|Box<int|Box<int>>> $other */
                    function f(Box $other): void {
                        $box = make(1);
                        $box->add($box);
                        pair($box, $other);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boxStoredInAPairThatIsPassedToAPairParameterAfterTheAdd' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function set($v): void {}
                    }

                    /** @template T */
                    final class Pair {
                        /** @param Box<T> $b */
                        public function add(Box $b): void {}
                    }

                    /** @param Pair<Box<string>> $pair */
                    function takesPair(Pair $pair): void {}

                    function f(): void {
                        $p = new Pair();
                        $box = new Box();
                        $p->add($box);
                        $box->set(new Box());
                        takesPair($p);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boxStoredInAPairThatIsPassedToAPairParameterBeforeTheAdd' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function set($v): void {}
                    }

                    /** @template T */
                    final class Pair {
                        /** @param Box<T> $b */
                        public function add(Box $b): void {}
                    }

                    /** @param Pair<Box<string>> $pair */
                    function takesPair(Pair $pair): void {}

                    function f(): void {
                        $p = new Pair();
                        $box = new Box();
                        takesPair($p);
                        $p->add($box);
                        $box->set(new Box());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'weakMapCreatedInAWeakMapOfTypedWeakMaps' => [
                'code' => '<?php
                    final class Memo {
                        /** @var ?WeakMap<stdClass, WeakMap<stdClass, array{expansions: array<string, int>}|false>> */
                        private static ?WeakMap $memo = null;

                        public static function get(stdClass $outer, stdClass $inner): int {
                            self::$memo ??= new WeakMap();
                            $by_inner = self::$memo[$outer] ??= new WeakMap();

                            $entry = $by_inner[$inner] ?? null;
                            /** @psalm-check-type-exact $entry = array{expansions: array<string, int>}|false|null */;

                            if ($entry === null) {
                                $entry = ["expansions" => []];
                                $by_inner[$inner] = $entry;
                            }

                            if ($entry === false) {
                                return 0;
                            }

                            $entry["expansions"]["k"] = 1;
                            $by_inner[$inner] = $entry;
                            /** @psalm-check-type-exact $entry = array{expansions: array{k: 1, ...<string, int>}} */;

                            return $entry["expansions"]["k"];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyFetchOnTypeVariableIteratorElement' => [
                // reading an element out of a `list<TValue>` return yields a
                // bare type variable; used as a property-fetch receiver it must
                // resolve through its object bound — as a method call already
                // does — rather than being rejected as a non-object.
                'code' => '<?php
                    final class User { public int $id = 0; }

                    /** @template TValue */
                    final class XIter {
                        /** @param array<TValue> $array */
                        public function __construct(array $array = []) {}
                        /** @param callable(TValue, TValue): mixed $func */
                        public function sortBy(callable $func): void {}
                        /** @return list<TValue> */
                        public function toArray(): array { throw new \Exception("stub"); }
                    }

                    /** @param array<User> $users */
                    function run(array $users): void {
                        $items = (new XIter($users))->toArray();
                        foreach ($items as $user) {
                            echo $user->id;
                        }
                    }',
            ],
            'unboundTemplateSolvesToClosureParam' => [
                // an unbound `new Box()` never gets a lower bound, so the
                // closure parameter only constrains the variable from above
                // (`T <: Item`); that is satisfiable, so no error — as Hack
                // reports (it solves the variable)
                'code' => '<?php
                    class Item {
                        public int $id = 0;
                    }

                    /** @template T */
                    class Box {
                        public function __construct() {}

                        /** @param callable(T): mixed $cb */
                        public function each($cb): void {}
                    }

                    function process(): void {
                        $box = new Box();
                        $box->each(static function (Item $item): int {
                            return $item->id;
                        });
                    }',
            ],
            'untypedClosureParamResolvesInferredObjectElement' => [
                'code' => '<?php
                    /** @template TValue */
                    class Collection {
                        /** @param iterable<TValue> $data */
                        public function __construct(iterable $data) {}

                        /** @param callable(TValue): string $cb */
                        public function each($cb): void {}
                    }

                    class Item {
                        public int $id = 0;
                    }

                    function process(): void {
                        $c = new Collection([new Item()]);
                        $c->each(static function ($item): string {
                            return (string) $item->id;
                        });
                    }',
            ],
            'closureOfUnknownReturnTypeIsTheCallableNotAnItem' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param (callable(T): bool)|T $key */
                        public function contains(mixed $key): bool { return $key === $this->items; }
                    }

                    /** @param list<DateTime> $models */
                    function f(mixed $x, array $models): void {
                        $collection = new Collection($models);
                        $collection->contains(fn($model) => $x[$model->getTimestamp()]);
                        $collection->contains(fn($model) => $x[$model->getTimestamp()]);
                        /** @psalm-check-type-exact $collection = Collection<DateTime> */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType', 'MixedArrayAccess'],
                'php_version' => '8.1',
            ],
            'closureThatIsNotTheCallableIsAnItem' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param (callable(T): bool)|T $key */
                        public function contains(mixed $key): bool { return $key === $this->items; }
                    }

                    $collection = new Collection([1]);
                    $collection->contains(fn(): string => "a");
                    /** @psalm-check-type-exact $collection = Collection<1|Closure[pure]():"a"> */;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureThatIsNotTheCallableIsAnItemWhateverItsParameterTakes' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param (callable(array<string, mixed>): bool)|T $key */
                        public function contains(mixed $key): bool { return $key === $this->items; }
                    }

                    /** @param Closure(array<string, int>): string $closure */
                    function f(Closure $closure): void {
                        $collection = new Collection([1]);
                        $collection->contains($closure);
                        /** @psalm-check-type-exact $collection = Collection<1|Closure(array<string, int>):string> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureRet' => [
                'code' => '<?php

                    /**
                     * @template TContext as array
                     */
                    class a {

                        /**
                         * @param (callable(): TContext)|null $row_context
                         */
                        public function __construct(
                            protected $row_context = null,
                        ) {
                        }

                        /**
                         * @psalm-type TReturn = string|null|Stringable|int|float|list<Stringable|string>
                         *
                         * @param (callable(TContext): TReturn) $content
                         */
                        public function column($content): void {
                        }
                    }

                    $table = new a(
                        /**
                         * @return array{a: array<int, int>, b: array<string, string>}
                         */
                        static function (): array {
                            throw new AssertionError;
                        },
                    );

                    $table->column(static function (array $ctx): string {
                        /** @psalm-check-type-exact $ctx = array{a: array<int, int>, b: array<string, string>} */;
                        return "";
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundConstructorTemplate' => [
                'code' => '<?php
                    /** @template T of int|string */
                    class Box {
                        public function __construct() {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    function good(): void {
                        $box = new Box();
                        $box->add(1);
                        $box->add("two");
                    }

                    /** @template T */
                    class Holder {
                        public function __construct() {}
                    }

                    function passesThrough(): Holder {
                        return new Holder();
                    }',
            ],
            'constructorBoundWidening' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     */
                    class Box {
                        /** @param T $t */
                        public function __construct(public $t) {}
                        /** @param T $item */
                        public function set($item): void {
                            $this->t = $item;
                        }
                    }

                    function good(): Box {
                        $box = new Box(1);
                        $box->set("two");
                        return $box;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newObjectThatNothingCanConstrainIsWidenedToTheDeclaredType' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /** @param non-empty-string $locale */
                    function saveLocale(string $locale): string {
                        return save(new Setting($locale));
                    }

                    /**
                     * @param positive-int $port
                     * @return Setting<int>
                     */
                    function port(int $port): Setting {
                        $setting = new Setting($port);

                        return $setting;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectThatNothingCanConstrainIsWidenedAsItsInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface Value {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /**
                     * @template T
                     * @implements Value<T>
                     */
                    final class Fixed implements Value {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        public function get(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Value<string> $value */
                    function save(Value $value): string {
                        return $value->get();
                    }

                    /** @param non-empty-string $locale */
                    function saveLocale(string $locale): string {
                        return save(new Fixed($locale));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectWithAnInheritedConstructorThatNothingCanConstrainIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Setting {
                        /** @param T $value */
                        public function __construct(protected readonly mixed $value) {}
                    }

                    /**
                     * @template TValue
                     * @extends Setting<TValue>
                     */
                    final class Named extends Setting {}

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): void {}

                    /** @param Named<string> $setting */
                    function saveNamed(Named $setting): void {}

                    /** @param non-empty-string $locale */
                    function saveLocale(string $locale): void {
                        save(new Named($locale));
                        saveNamed(new Named($locale));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'eitherOfTwoNewObjectsThatNothingCanConstrainIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /**
                     * @param non-empty-string $locale
                     * @param non-empty-string $fallback
                     */
                    function saveLocale(string $locale, string $fallback, bool $known): string {
                        $setting = $known ? new Setting($locale) : new Setting($fallback);

                        return save($setting);
                    }

                    /**
                     * @param non-empty-string $locale
                     * @param numeric-string $number
                     * @return list<Setting<string>>
                     */
                    function settings(string $locale, string $number): array {
                        return [new Setting($locale), new Setting($number)];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newImmutableObjectKeepsItsTypeArgumentAfterACallTakingAWiderOne' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-immutable
                     */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): void {}

                    /** @param Setting<array-key> $setting */
                    function saveKey(Setting $setting): void {}

                    /** @param Setting<non-empty-string> $setting */
                    function saveNonEmpty(Setting $setting): void {}

                    /** @return non-empty-string */
                    function locale(): string {
                        return "fr";
                    }

                    $setting = new Setting(locale());
                    save($setting);
                    saveKey($setting);
                    saveNonEmpty($setting);',
                'assertions' => [
                    '$setting===' => 'Setting<non-empty-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectThatNothingCanConstrainBindsTheTemplateOfACallWithAnotherArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Keys {
                        /** @param list<T> $keys */
                        public function __construct(private readonly array $keys) {}

                        /** @param T $key */
                        private function has(mixed $key): bool {
                            return in_array($key, $this->keys, true);
                        }

                        /**
                         * @template U
                         * @param Keys<U> $keys
                         * @param U $key
                         */
                        public static function contain(Keys $keys, mixed $key): bool {
                            return $keys->has($key);
                        }
                    }

                    /**
                     * @param list<string> $list
                     * @param non-empty-string $name
                     */
                    function contain(array $list, int $index, string $name, string $other): bool {
                        return Keys::contain(new Keys(array_keys($list)), $index)
                            && Keys::contain(new Keys([$name]), $other);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenForATemplateIsKnownByWhatTheCallBindsItTo' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /**
                         * @template U
                         * @param self<U> $holder
                         * @param U $value
                         */
                        public static function fill(self $holder, mixed $value): void {
                            $holder->box()->value = $value;
                        }
                    }

                    /** @return non-empty-string */
                    function name(): string {
                        return "a";
                    }

                    /**
                     * @template T
                     * @param Holder<T>|null $holder
                     * @param T $value
                     */
                    function fill(?Holder $holder, mixed $value): void {
                        if ($holder) {
                            $holder->box()->value = $value;
                        }
                    }

                    /** @var string $other */
                    $other = "";

                    $first = new Holder(name());
                    fill($first, $other);
                    $named = new Holder(name());
                    fill(value: $other, holder: $named);
                    $static = new Holder(name());
                    Holder::fill($static, $other);',
                'assertions' => [
                    '$first===' => 'Holder<string>',
                    '$named===' => 'Holder<string>',
                    '$static===' => 'Holder<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeArgumentThatAMethodTakesFromANewObjectIsWidened' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Deck {
                        /** @param array<TKey, TValue> $cards */
                        final public function __construct(private array $cards) {}

                        /**
                         * @template TResult
                         * @param callable(TValue): TResult $convert
                         * @return self<TKey, TResult>
                         */
                        public function convert(callable $convert): self {
                            return new self(array_map($convert, $this->cards));
                        }

                        /** @return array<TKey, TValue> */
                        public function cards(): array {
                            return $this->cards;
                        }
                    }

                    /**
                     * @template K of array-key
                     * @template V
                     * @extends Deck<K, V>
                     */
                    final class Hand extends Deck {}

                    /** @param Deck<int, string> $deck */
                    function display(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    $suits = new Deck(["spade", "heart"]);
                    $labels = $suits->convert(static fn (string $suit): string => $suit . "!");
                    display($labels);

                    display((new Deck(["spade"]))->convert(static fn (string $suit): string => $suit . "!"));

                    $hand = new Hand(["spade", "heart"]);
                    $handLabels = $hand->convert(static fn (string $suit): string => $suit . "!");
                    display($handLabels);',
                'assertions' => [
                    '$suits' => 'Deck<int, string>',
                    '$labels' => 'Deck<int, string>',
                    '$handLabels' => 'Deck<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeArgumentThatAMethodTakesFromANewObjectIsWidenedInALoop' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Deck {
                        /** @param array<TKey, TValue> $cards */
                        final public function __construct(private array $cards) {}

                        /**
                         * @template TResult
                         * @param callable(TValue): TResult $convert
                         * @return self<TKey, TResult>
                         */
                        public function convert(callable $convert): self {
                            return new self(array_map($convert, $this->cards));
                        }

                        /** @return array<TKey, TValue> */
                        public function cards(): array {
                            return $this->cards;
                        }
                    }

                    /** @param Deck<int, string> $deck */
                    function display(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    function displayAll(int $times): void {
                        $suits = new Deck(["spade", "heart"]);

                        for ($i = 0; $i < $times; $i++) {
                            display($suits->convert(static fn (string $suit): string => $suit . "!"));
                        }

                        display($suits);

                        for ($i = 0; $i < $times; $i++) {
                            $suits = $suits->convert(static fn (string $suit): string => $suit . "!");
                        }

                        display($suits);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectOfEachPassOverALoopIsNotWidenedWithTheLastOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /** @return T */
                        public function value(): mixed {
                            return $this->box->value;
                        }
                    }

                    /** @param Box<string> $box */
                    function clearBox(Box $box): void {
                        $box->value = "";
                    }

                    /** @param non-empty-string $name */
                    function display(string $name): void {
                        echo $name;
                    }

                    /** @param list<non-empty-string> $names */
                    function displayAll(array $names): void {
                        foreach ($names as $name) {
                            $holder = new Holder($name);
                            $box = $holder->box();
                            display($holder->value());
                            display($box->value);
                            clearBox($box);
                        }

                        while ($names) {
                            $holder = new Holder(array_shift($names));
                            $box = $holder->box();
                            display($holder->value());
                            clearBox($box);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectThatACallReturnsInEachPassOverALoopIsNotWidenedWithTheLastOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @return Box<R>
                     */
                    function box(mixed $value): Box {
                        return new Box($value);
                    }

                    /** @param Box<string> $box */
                    function clearBox(Box $box): void {
                        $box->value = "";
                    }

                    /** @param non-empty-string $name */
                    function display(string $name): void {
                        echo $name;
                    }

                    /** @param list<non-empty-string> $names */
                    function displayAll(array $names): void {
                        foreach ($names as $name) {
                            $box = box($name);
                            display($box->value);
                            clearBox($box);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectWidenedInNestedLoopsKeepsOneTypeVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /** @return T */
                        public function value(): mixed {
                            return $this->box->value;
                        }
                    }

                    /** @param Box<string> $box */
                    function clearBox(Box $box): void {
                        $box->value = "";
                    }

                    /** @param non-empty-string $name */
                    function display(string $name): void {
                        echo $name;
                    }

                    $holder = new Holder("a");

                    while (rand(0, 1)) {
                        while (rand(0, 1)) {
                            clearBox($holder->box());
                        }
                    }',
                'assertions' => [
                    '$holder===' => "Holder<'a'>|Holder<`_0:string>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectReassignedFromItsOwnMethodInNestedLoopsKeepsOneTypeVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /**
                         * @template R
                         * @param callable(T): R $convert
                         * @return Box<R>
                         */
                        public function map(callable $convert): Box {
                            return new Box($convert($this->value));
                        }
                    }

                    /** @param Box<string> $box */
                    function clearBox(Box $box): void {
                        $box->value = "";
                    }

                    $box = new Box("a");
                    $chained = new Box("a");

                    while (rand(0, 1)) {
                        while (rand(0, 1)) {
                            $box = $box->map(static fn (string $value): string => $value . "!");
                            clearBox($box);

                            $chained = $chained
                                ->map(static fn (string $value): string => $value . "!")
                                ->map(static fn (string $value): string => $value . "?");
                            clearBox($chained);
                        }
                    }',
                'assertions' => [
                    '$box===' => "Box<`_0:'a'>|Box<`_2:string>|Box<`_5:string>",
                    '$chained===' => "Box<`_1:'a'>|Box<`_4:string>|Box<`_7:string>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectIsWidenedWithTheObjectItsMethodReturns' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /** @return T */
                        public function value(): mixed {
                            return $this->box->value;
                        }
                    }

                    /** @return non-empty-string */
                    function name(): string {
                        return "a";
                    }

                    /** @param Box<string> $box */
                    function clear(Box $box): void {
                        $box->value = "";
                    }

                    $holder = new Holder(name());
                    $box = $holder->box();
                    clear($box);
                    $value = $holder->value();

                    $untouched = new Holder(name());
                    $untouched->box();
                    $untouchedValue = $untouched->value();',
                'assertions' => [
                    '$value===' => 'string',
                    '$untouchedValue===' => 'non-empty-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newImmutableObjectKeepsItsTypeArgumentWhenTheObjectItsMethodReturnsIsWidened' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-immutable
                     */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}

                        /** @return self<T> */
                        public function copy(): self {
                            return new self($this->value);
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): void {}

                    /** @param Setting<non-empty-string> $setting */
                    function saveNonEmpty(Setting $setting): void {}

                    /** @return non-empty-string */
                    function locale(): string {
                        return "fr";
                    }

                    $setting = new Setting(locale());
                    save($setting->copy());
                    saveNonEmpty($setting);',
                'assertions' => [
                    '$setting===' => 'Setting<non-empty-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectWidenedAsAParentOfItsSecondTemplateKeepsTheFirst' => [
                'code' => '<?php
                    /** @template T */
                    interface Getter {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /**
                     * @template K
                     * @template V
                     * @implements Getter<V>
                     */
                    final class Entry implements Getter {
                        /**
                         * @param K $key
                         * @param V $value
                         */
                        public function __construct(private readonly mixed $key, private readonly mixed $value) {}

                        public function get(): mixed {
                            return $this->value;
                        }

                        /** @return K */
                        public function key(): mixed {
                            return $this->key;
                        }
                    }

                    /** @param Getter<string> $getter */
                    function save(Getter $getter): void {}

                    /** @return non-empty-string */
                    function locale(): string {
                        return "fr";
                    }

                    $entry = new Entry(random_int(0, 5) > 2, locale());
                    save($entry);
                    $literal = new Entry(random_int(0, 5) > 2, "fr");
                    save($literal);',
                'assertions' => [
                    '$entry===' => 'Entry<bool, string>',
                    '$literal===' => 'Entry<bool, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'earlierInvariantArgumentPinStaysSilent' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @param Box<int> $box */
                    function takesIntBox(Box $box): int {
                        return $box->value;
                    }

                    function inspect(): void {
                        $box = new Box(1);
                        takesIntBox($box);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invariantArgumentsThatFitEachOther' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    /** @param Collection<Animal>|Collection<Dog> $_c */
                    function takesEither(Collection $_c): void {}

                    /**
                     * @template T
                     * @param Collection<T> $_c
                     */
                    function takesAny(Collection $_c): void {}

                    function f(): void {
                        $c = new Collection([new Dog()]);
                        takesEither($c);
                        takesAny($c);
                        takesDogs($c);
                        takesDogs($c);

                        $c = new Collection([new Dog()]);
                        foreach ([1, 2] as $_) {
                            takesAnimals($c);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentsWiderThanTheContent' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @param callable(T): void $_f */
                        public function each(callable $_f): void {}
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    /** @param Collection<int> $_c */
                    function takesInts(Collection $_c): void {}

                    /** @param Collection<1|2> $_c */
                    function takesOneOrTwo(Collection $_c): void {}

                    /** @param Collection<int|null> $_c */
                    function takesNullableInts(Collection $_c): void {}

                    /**
                     * @template T
                     * @template L of list<T>
                     */
                    final class Lists {
                        /** @param L $items */
                        public function __construct(public array $items) {}
                    }

                    /** @param Lists<Animal, list<Animal>> $_l */
                    function takesLists(Lists $_l): void {}

                    function f(): void {
                        $c = new Collection([1, 2]);
                        $c->each(function (int $_): void {});
                        takesInts($c);

                        $c = new Collection([new Dog()]);
                        $c->each(function (Animal $_): void {});
                        takesAnimals($c);

                        $c = new Collection([1]);
                        takesOneOrTwo($c);
                        takesInts($c);

                        $c = new Collection([1]);
                        takesNullableInts($c);
                        takesNullableInts($c);

                        $l = new Lists([new Dog()]);
                        takesLists($l);
                        takesLists($l);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentsOfTypesNamingTheTemplate' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    class Collection {
                        /** @param list<T> $items */
                        final public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return Collection<T|null> */
                        public function nullable(): Collection { return new Collection([...$this->items, null]); }

                        /** @return Collection<list<T>> */
                        public function chunk(): Collection { return new Collection([$this->items]); }

                        /** @return Collection<list<T|null>> */
                        public function nullableChunk(): Collection { return new Collection([[...$this->items, null]]); }

                        /** @return Collection<Collection<T>|Collection<int>> */
                        public function wrapped(): Collection { return new Collection([new Collection($this->items)]); }

                        /** @return Collection<array{first?: T}> */
                        public function first(): Collection { return new Collection([[\'first\' => $this->items[0]]]); }
                    }

                    /**
                     * @template T
                     * @extends Collection<T|null>
                     */
                    final class NullableCollection extends Collection {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    /** @param Collection<Dog|null> $_c */
                    function takesNullableDogs(Collection $_c): void {}

                    /** @param NullableCollection<Dog> $_c */
                    function takesNullableCollectionOfDogs(NullableCollection $_c): void {}

                    /** @param Collection<list<Dog>> $_c */
                    function takesListsOfDogs(Collection $_c): void {}

                    /** @param Collection<list<Dog|null>> $_c */
                    function takesListsOfNullableDogs(Collection $_c): void {}

                    /** @param Collection<array{first?: Dog}> $_c */
                    function takesFirstDogs(Collection $_c): void {}

                    /** @param Collection<Collection<Dog>|Collection<int>> $_c */
                    function takesWrappedDogs(Collection $_c): void {}

                    /** @return Collection<list<Dog>> */
                    function chunked(): Collection
                    {
                        return (new Collection([new Dog()]))->chunk();
                    }

                    function f(): void {
                        $c = new Collection([new Dog()]);
                        takesNullableDogs($c->nullable());
                        takesListsOfDogs($c->chunk());
                        takesListsOfNullableDogs($c->nullableChunk());
                        takesFirstDogs($c->first());
                        takesWrappedDogs($c->wrapped());
                        takesDogs($c);

                        $c = new NullableCollection([new Dog()]);
                        takesNullableDogs($c);
                        takesNullableCollectionOfDogs($c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructorCallbackTakingMoreThanTheTemplate' => [
                'code' => '<?php
                    final class Dog {}

                    /** @template T */
                    final class Handler {
                        /**
                         * @param Closure(T|null): void $callback
                         * @param Closure(T|null): void $fallback
                         * @param T $last
                         */
                        public function __construct(
                            public Closure $callback,
                            public Closure $fallback,
                            public mixed $last,
                        ) {}
                    }

                    /** @param Handler<Dog|null> $_h */
                    function takesNullableHandler(Handler $_h): void {}

                    function f(): void {
                        takesNullableHandler(new Handler(function (?Dog $_): void {}, function (?Dog $_): void {}, new Dog()));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnTypeTheConstructorCallbackAllows' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Handler {
                        /**
                         * @param Closure(T): void $callback
                         * @param T $last
                         */
                        public function __construct(private Closure $callback, private mixed $last) {}

                        /** @param T $item */
                        public function handle(mixed $item): void
                        {
                            ($this->callback)($item);
                            $this->last = $item;
                        }
                    }

                    /** @return Handler<Animal> */
                    function animals(): Handler
                    {
                        return new Handler(function (Animal $_): void {}, new Dog());
                    }

                    /** @return Handler<Dog> */
                    function dogs(): Handler
                    {
                        return new Handler(function (object $_): void {}, new Dog());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'boundViolationSuppressed' => [
                'code' => '<?php
                    /** @template T of int */
                    class IntBox {
                        public function __construct() {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    /** @psalm-suppress IncompatibleTypeParameters */
                    function probe(): void {
                        $box = new IntBox();
                        $box->add("nope");
                    }',
            ],
            'violationSuppressedWhereTheObjectIsBuilt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @return Box<int> */
                    function f(): Box {
                        /** @psalm-suppress IncompatibleTypeParameters */
                        $box = new Box("a");
                        return $box;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'violationOfAnInvariantArgumentSuppressedWhereTheValueIsGiven' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @template T */
                    final class Pair {
                        /**
                         * @param Box<T> $a
                         * @param Box<T> $b
                         */
                        public function __construct(public Box $a, public Box $b) {}

                        /** @param T $v */
                        public function set($v): void { $this->a->set($v); }
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): void {
                        $pair = new Pair($box, $box);
                        /** @psalm-suppress IncompatibleTypeParameters */
                        $pair->set("a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentsOfTwoNewObjectsOfTheSameType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @template T */
                    final class Pair {
                        /**
                         * @param Box<T> $a
                         * @param Box<T> $b
                         */
                        public function __construct(public Box $a, public Box $b) {}

                        /** @param T $v */
                        public function set($v): void { $this->a->set($v); }
                    }

                    /**
                     * @template T
                     * @param T $v
                     * @return Box<T>
                     */
                    function box(mixed $v): Box { return new Box($v); }

                    /** @return Pair<int> */
                    function f(int $i, int $j): Pair {
                        return new Pair(new Box($i), new Box($j));
                    }

                    /** @return Pair<int> */
                    function g(int $i, int $j): Pair {
                        return new Pair(box($i), box($j));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectHoldingItselfGivenAsARecursiveType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @psalm-type R = int|Box<R> */
                    final class A {
                        /** @param R $_r */
                        public static function take(int|Box $_r): void {}

                        public static function f(): void {
                            $box = new Box(1);
                            $box->set($box);
                            self::take($box);
                        }

                        public static function g(): void {
                            $box = new Box(1);
                            self::take($box);
                            $box->set($box);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectHoldingItselfInAShapeGivenAsARecursiveType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @psalm-type L = array{v: int, next: Box<L>|null} */
                    final class A {
                        /** @param Box<L> $_box */
                        public static function take(Box $_box): void {}

                        public static function f(): void {
                            $box = new Box(["v" => 1, "next" => null]);
                            $box->set(["v" => 2, "next" => $box]);
                            self::take($box);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectsHoldingEachOtherGivenAsARecursiveType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set($v): void { $this->v = $v; }
                    }

                    /** @psalm-type R = int|Box<R> */
                    final class A {
                        /** @param R $_r */
                        public static function take(int|Box $_r): void {}

                        public static function f(): void {
                            $a = new Box(1);
                            $b = new Box(2);
                            $a->set($b);
                            $b->set($a);
                            self::take($a);
                            self::take($b);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'untypedClosureParamResolvesInferredArrayContext' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TContext as array
                     */
                    class Table {
                        /**
                         * @template TChunkData
                         * @param iterable<array-key, TValue> $data
                         * @param (callable(TValue, TChunkData): TContext)|null $row_context
                         */
                        public function __construct(iterable $data, $row_context = null) {}

                        /**
                         * @param (callable(TValue): string)|(callable(TValue, TContext): string) $content
                         */
                        public function column($content): void {}
                    }

                    class Row {}

                    function render(): void {
                        $table = new Table(
                            [new Row()],
                            /** @return array{ids: list<int>} */
                            static function (Row $r, $chunk): array {
                                return ["ids" => [1, 2]];
                            }
                        );
                        $table->column(static function (Row $r, $context): string {
                            $ids = $context["ids"];
                            return implode(",", $ids);
                        });
                    }',
            ],
            'selfReferentialBoundFromClosureParamDoesNotRecurse' => [
                'code' => '<?php
                    interface Item {}
                    final class Stat implements Item {}

                    /**
                     * @template TKey as array-key
                     * @template TValue as Item
                     * @implements Iterator<TKey, TValue>
                     */
                    abstract class Collection implements Countable, Iterator {
                        /**
                         * @template TMapped
                         * @template TCallback as (Closure(TValue): TMapped)|null
                         * @param TCallback $callback
                         * @return list<(TCallback is null ? TValue : TMapped)>
                         */
                        public function map(?Closure $callback = null): array {
                            return [];
                        }

                        public function isEmpty(): bool {
                            foreach ($this as $_) {
                                return false;
                            }
                            return true;
                        }

                        /** @return self<TKey, TValue> */
                        public function limit(int $length): self {
                            return $this;
                        }
                    }

                    /**
                     * @template TTKey as array-key
                     * @template TTValue as Item
                     * @extends Collection<TTKey, TTValue>
                     */
                    class ArrayCollection extends Collection {
                        /** @var array<TTKey, TTValue> */
                        protected array $items = [];

                        /** @param array<TTKey, TTValue> $items */
                        public function __construct(array $items = []) {
                            $this->items = $items;
                        }

                        public function rewind(): void { reset($this->items); }
                        /** @return TTValue|null */
                        public function current() { return current($this->items) ?: null; }
                        /** @return TTKey|null */
                        public function key() { return key($this->items); }
                        public function next(): void { next($this->items); }
                        public function valid(): bool { return key($this->items) !== null; }
                        public function count(): int { return count($this->items); }

                        /** @param TTValue $item */
                        public function add($item): void {
                            echo count([$item]);
                        }

                        /**
                         * @template TNew as Item
                         * @param iterable<array-key, TNew> $items
                         * @psalm-self-out ArrayCollection<TTKey|int, TTValue|TNew>
                         * @return self<TTKey|int, TTValue|TNew>
                         */
                        public function addAll(iterable $items): self {
                            return $this;
                        }
                    }

                    /** @return ArrayCollection<int, Stat> */
                    function find(): ArrayCollection {
                        return new ArrayCollection([]);
                    }

                    function run(bool $fresh, int $limit): void {
                        $calls = new ArrayCollection([]);
                        if ($fresh) {
                            $calls = $calls->addAll(find()->limit($limit));
                        }
                        $rest = $limit - count($calls);
                        if ($rest > 0) {
                            $calls = $calls->addAll(find()->limit($rest));
                        }
                        if (!$calls->isEmpty()) {
                            $ids = $calls->map(static function ($obj): int {
                                return 1;
                            });
                            echo count($ids);
                        }
                    }',
            ],
            'closureThatIsAnItemOfTheCollectionItsParameterComesFrom' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param (callable(T): bool)|T $key */
                        public function contains(mixed $key): bool { return $key === $this->items; }
                    }

                    /**
                     * @param list<int> $groups
                     * @param list<DateTime> $models
                     */
                    function f(array $groups, array $models): bool {
                        $collection = new Collection($models);
                        $found = false;
                        foreach ($groups as $_) {
                            $found = $collection->contains(fn($model) => [$model]);
                        }

                        return $found;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureReturnType'],
                'php_version' => '8.1',
            ],
            'mixedConstructorArgumentKeepsPlainMixedParam' => [
                'code' => '<?php
                    abstract class Base {}

                    /**
                     * @param mixed $class
                     * @return list<Base>
                     */
                    function fromMixed($class): array {
                        $rc = new ReflectionClass($class);
                        $name = $rc->getName();

                        if (!$rc->isSubclassOf(Base::class)) {
                            return [];
                        }

                        $o = $rc->newInstanceArgs([]);

                        return [$o];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
            ],
            'mixedBoundTemplateIsClampedToConstraintOnLaterCalls' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TContext as array
                     */
                    class Table {
                        /**
                         * @param iterable<array-key, TValue> $data
                         * @param (callable(TValue): TContext)|null $row_context
                         */
                        public function __construct(iterable $data, $row_context = null) {}

                        /**
                         * @param (callable(TValue): string)|(callable(TValue, TContext): string) $content
                         */
                        public function column($content): void {}
                    }

                    final class Row {
                        public function getIdStr(): string { return "x"; }
                    }

                    /**
                     * @param iterable<array-key, Row> $data
                     * @param array $stat
                     */
                    function build(iterable $data, array $stat): void {
                        $table = new Table(
                            $data,
                            static function (Row $item) use ($stat) {
                                if (isset($stat[$item->getIdStr()])) {
                                    return $stat[$item->getIdStr()];
                                }
                                return [];
                            },
                        );
                        $table->column(static function (Row $item, $context): string {
                            return (string) ($context["shows"] ?? 0);
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion', 'MixedReturnStatement'],
            ],
            'contravariantClosureParamIsAnUpperBound' => [
                // the closure must accept whatever the collection holds: that
                // bounds the element variable from above, not from below
                'code' => '<?php
                    interface Base {}
                    interface Marker {}
                    class Thing implements Base, Marker {}

                    /** @template T as Base */
                    class Coll {
                        /** @param list<T> $items */
                        public function __construct(array $items) {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    /** @template T as Base */
                    class Table {
                        /** @param Coll<T> $c */
                        public function __construct(Coll $c) {}

                        /** @param T $item */
                        public function add($item): void {}

                        /** @param callable(T): void $cb */
                        public function each(callable $cb): void {}
                    }

                    function f(): void {
                        $t = new Table(new Coll([new Thing()]));
                        $t->each(static function (Marker $x): void {});
                    }',
            ],
            'emptyConstructionBindsNestedTemplateToNever' => [
                'code' => '<?php
                    /** @template T as object */
                    class Coll {
                        /** @param list<T> $items */
                        public function __construct(array $items = []) {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    /** @template T as object */
                    class Box {
                        /** @param Coll<T> $c */
                        public function __construct(Coll $c) {}

                        /** @param T $t */
                        public function put($t): void {}
                    }

                    /** @return Box<never> */
                    function f(): Box {
                        return new Box(new Coll([]));
                    }',
            ],
            'emptyConstructionIsAbsorbedByLaterWidening' => [
                // `new Coll()` infers `never` for T; once something else is
                // added the variable adds nothing to the element type
                'code' => '<?php
                    /** @template T */
                    class Coll {
                        /** @param array<T> $items */
                        public function __construct(array $items = []) {}

                        /**
                         * @template U
                         * @param U $item
                         * @psalm-self-out Coll<T|U>
                         */
                        public function add($item): void {}

                        /** @param callable(T): void $cb */
                        public function each(callable $cb): void {}

                        /** @return T|null */
                        public function first() {
                            return null;
                        }

                        /** @return list<T> */
                        public function toList(): array {
                            return [];
                        }
                    }

                    class Node {
                        public int $v = 0;
                    }

                    function f(): void {
                        $c = new Coll();
                        $c->add(new Node());
                        $c->each(static function ($n): void {
                            echo $n->v;
                        });
                        $c->each(static function (Node $n): void {
                            echo $n->v;
                        });
                        $f = $c->first();
                        if ($f !== null) {
                            echo $f->v;
                        }
                        foreach ($c->toList() as $n) {
                            echo $n->v;
                        }
                    }',
            ],
            'unionAlternativesConstrainOnlyOneOfThem' => [
                // a declared union of generic alternatives requires the value
                // to satisfy one of them, not all of them at once
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     */
                    class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(array $items = []) {}

                        /**
                         * @param TKey $k
                         * @param TValue $v
                         */
                        public function set($k, $v): void {}
                    }

                    class Item {}

                    /** @return Coll<string, Item>|Coll<int, Item> */
                    function emptyColl(): Coll {
                        return new Coll();
                    }

                    /**
                     * @param list<Item> $items
                     * @return Coll<string, Item>|Coll<int, Item>
                     */
                    function fromList(array $items): Coll {
                        return new Coll($items);
                    }

                    /**
                     * @param list<Item> $items
                     * @return Coll<array-key, Item>|Coll<never, never>
                     */
                    function emptyOrItems(bool $b, array $items): Coll {
                        if ($b) {
                            return new Coll();
                        }
                        return new Coll($items);
                    }

                    /** @param Coll<string, Item>|Coll<int, Item> $c */
                    function take(Coll $c): void {}

                    /** @param list<Item> $items */
                    function pass(array $items): void {
                        take(new Coll($items));
                        take(new Coll());
                    }',
            ],
            'resolvedListFromTypeVariableStaysPossiblyEmpty' => [
                'code' => '<?php
                    /**
                     * @template-covariant TKey as array-key
                     * @template T
                     */
                    final class Box {
                        /** @var array<TKey, T> */
                        private array $items;

                        /** @param array<TKey, T> $items */
                        public function __construct(array $items) {
                            $this->items = $items;
                        }

                        /** @param T $item */
                        public function add($item): void {}

                        /** @return list<T> */
                        public function toList(): array {
                            return array_values($this->items);
                        }
                    }

                    final class Picker {
                        /**
                         * @template T
                         * @param array<T> $array
                         * @return ($array is non-empty-array<T> ? non-empty-list<T> : list<T>)
                         */
                        public function pick(array $array): array {
                            return array_slice(array_values($array), 0, 1);
                        }
                    }

                    /**
                     * @param list<array{a: int}> $in
                     * @return list<array{a: int}>
                     */
                    function run(array $in): array {
                        return (new Picker())->pick((new Box($in))->toList());
                    }',
            ],
            'typedClosureParamNarrowsThroughNestedTypeVariable' => [
                'code' => '<?php
                    /** @template T */
                    class Inner {
                        /** @param list<T> $items */
                        public function __construct(array $items) {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    /** @template T */
                    class Outer {
                        /** @param Inner<T> $inner */
                        public function __construct(Inner $inner) {}

                        /** @param callable(T): string $cb */
                        public function each($cb): void {}
                    }

                    class Base {}
                    class Row extends Base {
                        public function name(): string { return ""; }
                    }

                    function render(): void {
                        $outer = new Outer(new Inner([new Row()]));
                        $outer->each(static function (Base $row): string {
                            return $row->name();
                        });
                    }',
            ],
            'castsResolveTypeVariableFromForeach' => [
                'code' => '<?php
                    /**
                     * @template K as array-key
                     * @template V
                     */
                    class Map {
                        /** @param array<K, V> $data */
                        public function __construct(array $data) {}

                        /**
                         * @param K $k
                         * @param V $v
                         */
                        public function set($k, $v): void {}

                        /** @return array<K, V> */
                        public function all(): array { return []; }
                    }

                    /** @param array<string, float> $data */
                    function dump(array $data): void {
                        $map = new Map($data);
                        foreach ($map->all() as $k => $v) {
                            echo (int) $k;
                            echo "key: {$k}";
                            echo (int) $v;
                            echo (string) $v;
                        }
                    }',
            ],
            'mixedConstructorArgumentResolvesToConstraint' => [
                'code' => '<?php
                    interface Entity {
                        public function id(): int;
                    }

                    /** @template T as Entity */
                    class Repo {
                        /** @param array<T> $entities */
                        public function __construct(array $entities) {}

                        /** @param T $entity */
                        public function add($entity): void {}

                        /** @return T|null */
                        public function first(): ?Entity { return null; }

                        /** @param callable(T): void $cb */
                        public function each($cb): void {}
                    }

                    function ids(array $untyped): void {
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $repo = new Repo($untyped);
                        $first = $repo->first();
                        if ($first !== null) {
                            echo $first->id();
                        }
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $repo->each(static function ($entity): void {
                            echo $entity->id();
                        });
                    }',
            ],
            'mixedConstructionCallableParamRequirementSuppressed' => [
                // the suppression on the call statement covers the coercion
                // reported when the variable's bounds reconcile
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param iterable<array-key, T> $items */
                        public function __construct(private iterable $items) {}

                        /** @param T $item */
                        public function add($item): void {}

                        /** @param callable(T): string $cb */
                        public function map(callable $cb): void {
                            foreach ($this->items as $item) {
                                $cb($item);
                            }
                        }
                    }

                    final class Foo {
                        public int $x = 0;
                    }

                    /** @param iterable<array-key, mixed> $items */
                    function mapMixed(iterable $items): void {
                        $c = new Collection($items);
                        /** @psalm-suppress MixedArgumentTypeCoercion */
                        $c->map(static fn (Foo $foo): string => (string) $foo->x);
                    }

                    /** @param iterable<array-key, Foo> $items */
                    function mapTyped(iterable $items): void {
                        $c = new Collection($items);
                        $c->map(static fn (Foo $foo): string => (string) $foo->x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundConstructionSatisfiesTypedProperty' => [
                // nothing bound the variable from below, so the property type
                // pins it without a mixed coercion
                'code' => '<?php
                    final class Holder {
                        /** @var SplFixedArray<int> */
                        public SplFixedArray $fixed;

                        public function __construct() {
                            $this->fixed = new SplFixedArray(5);
                            $this->fixed[0] = 1;
                        }
                    }',
            ],
            'constructorlessConstructionReturnedAsTypedGeneric' => [
                'code' => '<?php
                    /** @template T */
                    final class NoCtor {
                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /** @return NoCtor<int> */
                    function make(): NoCtor {
                        return new NoCtor();
                    }',
            ],
            'constructorlessConstructionWidenedPastTemplateDefault' => [
                // as with an empty constructor, the default only stands for a
                // template nothing can constrain after construction
                'code' => '<?php
                    /** @template T = int */
                    final class NoCtor {
                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /** @return NoCtor<string> */
                    function make(): NoCtor {
                        $n = new NoCtor();
                        $n->add("a");
                        return $n;
                    }',
            ],
            'constructionOfATemplateConstrainedThroughAGrandparentMember' => [
                'code' => '<?php
                    /** @template T */
                    class GP {
                        public function __construct() {}

                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /**
                     * @template U
                     * @extends GP<U>
                     */
                    class P extends GP {}

                    /**
                     * @template W
                     * @extends P<W>
                     */
                    final class GrandChild extends P {
                        public function __construct() {}
                    }

                    /** @return GrandChild<int> */
                    function grand(): GrandChild {
                        return new GrandChild();
                    }',
            ],
            'constructionOfATemplateConstrainedThroughADocblockInheritedParam' => [
                'code' => '<?php
                    /** @template T */
                    abstract class AbsBase {
                        /** @param T $x */
                        abstract public function add($x): void;
                    }

                    /**
                     * @template U
                     * @extends AbsBase<U>
                     */
                    final class Impl extends AbsBase {
                        public function add($x): void {}
                    }

                    /** @return Impl<int> */
                    function impl(): Impl {
                        return new Impl();
                    }',
            ],
            'constructionOfATemplateConstrainedThroughInheritedMembers' => [
                'code' => '<?php
                    /** @template T */
                    class Collection {
                        public function __construct() {}

                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /**
                     * @template U
                     * @extends Collection<U>
                     */
                    final class ChildCollection extends Collection {
                        public function __construct() {}
                    }

                    /** @template T */
                    trait Pushes {
                        /** @param T $x */
                        public function push($x): void {}
                    }

                    /** @template V */
                    final class Stack {
                        /** @use Pushes<V> */
                        use Pushes;
                    }

                    /** @template T */
                    class Slot {
                        /** @var T|null */
                        public $item = null;
                    }

                    /**
                     * @template W
                     * @extends Slot<W>
                     */
                    final class ChildSlot extends Slot {}

                    /** @return ChildCollection<int> */
                    function collection(): ChildCollection {
                        return new ChildCollection();
                    }

                    /** @return Stack<int> */
                    function stack(): Stack {
                        return new Stack();
                    }

                    /** @return ChildSlot<int> */
                    function slot(): ChildSlot {
                        return new ChildSlot();
                    }',
            ],
            'constructionOfACovariantTemplateNothingCanConstrain' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Coll {
                        public function __construct() {}

                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }
                    }

                    /** @template-covariant T */
                    final class ConstructorlessColl {
                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }
                    }

                    /** @return Coll<int> */
                    function ints(): Coll {
                        return new Coll();
                    }

                    /** @return ConstructorlessColl<string> */
                    function strings(): ConstructorlessColl {
                        return new ConstructorlessColl();
                    }

                    $c = new Coll();',
                'assertions' => [
                    '$c===' => 'Coll<never>',
                ],
            ],
            'constructorlessConstructionOfUnconstrainableTemplate' => [
                'code' => '<?php
                    /** @template T = int */
                    final class WithDefault {}

                    /** @template T of string */
                    final class WithConstraint {}

                    $a = new WithDefault();
                    $b = new WithConstraint();',
                'assertions' => [
                    '$a===' => 'WithDefault<int>',
                    '$b' => 'WithConstraint<string>',
                ],
            ],
            'constructionOfATemplateOnlyATemplateOfAnInheritedMethodNamesLikeIt' => [
                'code' => '<?php
                    class Collection {
                        public function __construct() {}

                        /**
                         * @template T
                         * @param T $x
                         */
                        public function add($x): void {}
                    }

                    /** @template T = int */
                    final class ChildCollection extends Collection {
                        public function __construct() {}
                    }

                    $c = new ChildCollection();',
                'assertions' => [
                    '$c===' => 'ChildCollection<int>',
                ],
            ],
            'constructionOfATemplateOnlyAProtectedInheritedMethodTakes' => [
                'code' => '<?php
                    /** @template T */
                    class Collection {
                        /** @param T $x */
                        protected function add($x): void {}
                    }

                    /**
                     * @template U = int
                     * @extends Collection<U>
                     */
                    final class ChildCollection extends Collection {}

                    $c = new ChildCollection();',
                'assertions' => [
                    '$c===' => 'ChildCollection<int>',
                ],
            ],
            'constructionOfAnInvariantTemplateNothingCanConstrain' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @return list<T> */
                        public function all(): array {
                            return $this->items;
                        }
                    }

                    /** @return Box<int> */
                    function box(): Box {
                        return new Box();
                    }

                    /** @return Coll<int> */
                    function ints(): Coll {
                        return new Coll();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructionOfATemplateNothingCanConstrainWhereItsConstraintDoesNotFit' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @template L of list<T>
                     */
                    final class Lists {}

                    /** @return Lists<stdClass, list<stdClass>> */
                    function lists(): Lists {
                        return new Lists();
                    }',
            ],
            'constructionOfATemplateNothingCanConstrainOrADeclaredObject' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    final class Boxes {
                        /** @var array<string, Box<int>> */
                        private array $boxes = [];

                        /** @return Box<int> */
                        public function get(string $name): Box {
                            return $this->boxes[$name] ??= new Box();
                        }
                    }',
            ],
            'nullArgumentLeavesATemplateNothingCanConstrainOpen' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Listener {
                        /** @param (callable(T): void)|null $callback */
                        public function __construct(?callable $callback) {}
                    }

                    /** @return Listener<int> */
                    function listener(): Listener {
                        return new Listener(null);
                    }

                    /** @template-covariant T of int|string */
                    final class Producer {
                        /** @param (callable(): T)|null $callback */
                        public function __construct(?callable $callback) {}
                    }

                    $producer = new Producer(null);',
                'assertions' => [
                    '$producer===' => 'Producer<never>',
                ],
            ],
            'constructionInsideTheClassOfATemplateOnlyAPrivatePropertyHolds' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     */
                    final class Table {
                        /** @var array<K, V> */
                        private array $rows = [];

                        /**
                         * @template G of array-key
                         * @param callable(V): G $key
                         * @return Table<G, V>
                         */
                        public function keyBy(callable $key): self {
                            $table = new Table();
                            foreach ($this->rows as $row) {
                                $table->rows[$key($row)] = $row;
                            }

                            return $table;
                        }

                        /**
                         * @template G of array-key
                         * @param callable(V): G $_key
                         * @return Table<G, V>
                         */
                        public function emptyBy(callable $_key): self {
                            return new Table();
                        }
                    }',
            ],
            'readsOfATemplateNothingCanConstrainGiveItsConstraint' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Repository {
                        /** @var list<T> */
                        private array $items = [];

                        public function __construct(string $file) {
                            echo $file;
                        }

                        /** @return list<T> */
                        public function all(): array {
                            return $this->items;
                        }

                        /** @return T|null */
                        public function first(): ?object {
                            return $this->items[0] ?? null;
                        }
                    }

                    $repository = new Repository("file");
                    $first = $repository->first();
                    $item = null;

                    foreach ($repository->all() as $item) {
                        echo $item::class;
                    }',
                'assertions' => [
                    '$first' => 'null|object',
                    '$item' => 'null|object',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorlessWeakMapReturnedAsTypedGeneric' => [
                'code' => '<?php
                    /** @return WeakMap<stdClass, int> */
                    function make(): WeakMap {
                        return new WeakMap();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorlessWeakMapSatisfiesTypedProperty' => [
                'code' => '<?php
                    final class Foo {}

                    final class Cache {
                        /** @var WeakMap<Foo, int> */
                        private WeakMap $map;

                        public function __construct() {
                            $this->map = new WeakMap();
                        }

                        public function get(Foo $key): int {
                            return $this->map[$key] ??= 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructorlessCovariantConstructionSatisfiesTwoInstantiations' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Coll {
                        /**
                         * @template U
                         * @param callable(T): U $f
                         * @return Coll<U>
                         */
                        public function map(callable $f): Coll {
                            return new Coll();
                        }
                    }

                    /** @param Coll<int> $c */
                    function takesInts(Coll $c): void {}

                    /** @param Coll<string> $c */
                    function takesStrings(Coll $c): void {}

                    function both(): void {
                        $c = new Coll();
                        takesInts($c);
                        takesStrings($c);
                    }',
            ],
            'constructorlessConstructionAsParamDefault' => [
                'code' => '<?php
                    /** @param WeakMap<stdClass, int> $m */
                    function f(WeakMap $m = new WeakMap()): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readSitesResolveTypeVariableFromForeach' => [
                'code' => '<?php
                    /** @template T */
                    class Stream {
                        /** @param list<T> $data */
                        public function __construct(array $data) {}

                        /** @param T $item */
                        public function add($item): void {}

                        /** @return list<T> */
                        public function toList(): array {
                            return [];
                        }
                    }

                    class Node {
                        public int $v = 0;
                        public function touch(): void {}
                    }

                    /** @param list<Node> $nodes */
                    function walk(array $nodes): void {
                        $stream = new Stream($nodes);
                        foreach ($stream->toList() as $node) {
                            echo $node->v;
                            $node->touch();
                        }
                    }',
            ],
            'constructedGenericObjectInfersCalleeTemplate' => [
                // vimeo/psalm#11963: a type variable in an argument must still
                // bind the callee's template, rather than leaving it at its
                // constraint.
                'code' => '<?php
                    interface ObjectFactoryInterface
                    {
                        /**
                         * @template T of object
                         * @param ReflectionClass<T> $reflectionClass
                         * @return T
                         */
                        public function create(ReflectionClass $reflectionClass): object;
                    }

                    final class Hydrator
                    {
                        public function __construct(private ObjectFactoryInterface $objectFactory) {}

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function create(string $class): object
                        {
                            return $this->objectFactory->create(new ReflectionClass($class));
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'constructedGenericObjectInfersCalleeTemplateThroughVariable' => [
                'code' => '<?php
                    interface ObjectFactoryInterface
                    {
                        /**
                         * @template T of object
                         * @param ReflectionClass<T> $reflectionClass
                         * @return T
                         */
                        public function create(ReflectionClass $reflectionClass): object;
                    }

                    final class Hydrator
                    {
                        public function __construct(private ObjectFactoryInterface $objectFactory) {}

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function create(string $class): object
                        {
                            $reflectionClass = new ReflectionClass($class);

                            return $this->objectFactory->create($reflectionClass);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringParamOfAnObjectWhoseTypeVariableOnlyValuesBindTakesAWiderClass' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Ref {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}
                        /** @param class-string<T> $class */
                        public function set(string $class): void {}
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $o */
                        public function __construct(public object $o) {}
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}
                    }

                    class Foo {}
                    final class Sub extends Foo {}

                    $b = new Box(new Sub());
                    $b->setClass(Foo::class);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyInitialisedFromTemplatedMethodCallInConstructor' => [
                // vimeo/psalm#11963: the constructor initialisation pass must see
                // `$this` as the generic self type, so a class-string<T> property
                // still pins the type variable to T.
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    final class ReflectionStubber
                    {
                        /** @var ReflectionClass<T> */
                        private readonly ReflectionClass $reflectionStub;

                        /** @param class-string<T> $stubbedClass */
                        public function __construct(
                            private readonly string $stubbedClass,
                        ) {
                            $this->reflectionStub = $this->getReflectionStub();
                        }

                        /** @return ReflectionClass<T> */
                        private function getReflectionStub(): ReflectionClass
                        {
                            return new ReflectionClass($this->stubbedClass);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByForeach' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(): mixed { return $this->value; }

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @param Box<T> $box
                     * @return T
                     */
                    function unbox(Box $box): mixed { return $box->get(); }

                    final class Foo { public function bar(): void {} }

                    /** @var array<string, int> $arr */
                    $arr = [];
                    $key = null;
                    $val = null;
                    foreach (unbox(new Box($arr)) as $k => $v) {
                        $key = $k;
                        $val = $v;
                    }',
                'assertions' => [
                    '$key' => 'null|string',
                    '$val' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByDestructuring' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(): mixed { return $this->value; }

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @param Box<T> $box
                     * @return T
                     */
                    function unbox(Box $box): mixed { return $box->get(); }

                    final class Foo { public function bar(): void {} }

                    /** @var array{string, int} $tuple */
                    $tuple = ["a", 1];
                    [$a, $b] = unbox(new Box($tuple));',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByClone' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(): mixed { return $this->value; }

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @param Box<T> $box
                     * @return T
                     */
                    function unbox(Box $box): mixed { return $box->get(); }

                    final class Foo { public function bar(): void {} }

                    $copy = clone unbox(new Box(new Foo()));',
                'assertions' => [
                    '$copy' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByForeachOverAListOfIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param iterable<T> $items */
                        public function __construct(iterable $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /** @return list<T> */
                        public function all(): array { return []; }
                    }

                    /** @var array<string, int> $counts */
                    $counts = [];
                    $names = new Bag(array_keys($counts));
                    $name = null;
                    $count = null;
                    foreach ($names->all() as $name) {
                        $count = $counts[$name];
                    }',
                'assertions' => [
                    '$name===' => 'null|string',
                    '$count===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByForeachKey' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /** @return array<T, int> */
                        public function counts(): array { return []; }
                    }

                    /** @var string $s */
                    $s = "a";
                    $box = new Box($s);
                    $key = null;
                    foreach ($box->counts() as $key => $_) {
                        $_ = [$key => true];
                    }',
                'assertions' => [
                    '$key===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByForeachOverAnIteratorAggregate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements IteratorAggregate<int, T>
                     */
                    final class Set implements IteratorAggregate {
                        /** @param iterable<T> $items */
                        public function __construct(iterable $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        public function getIterator(): Iterator { return new ArrayIterator([]); }
                    }

                    final class Foo { const C = 1; }

                    $set = new Set([new Foo()]);
                    $c = null;
                    foreach ($set as $foo) {
                        $c = $foo::C;
                    }',
                'assertions' => [
                    '$c===' => '1|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByArrayFetchAndDestructuring' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /** @return non-empty-list<T> */
                        public function all(): array { return [$this->value]; }

                        /** @return array{0: T, k: T} */
                        public function shape(): array { return [$this->value, "k" => $this->value]; }
                    }

                    final class Foo { const C = 1; }

                    $box = new Box(new Foo());
                    $item = $box->all()[0];
                    $item_by_key = $box->shape()["k"];
                    [$first] = $box->all();
                    ["k" => $kth] = $box->shape();
                    $fetched = $item::C;
                    $fetched_by_key = $item_by_key::C;
                    $destructured = $first::C;
                    $destructured_by_key = $kth::C;',
                'assertions' => [
                    '$fetched===' => '1',
                    '$fetched_by_key===' => '1',
                    '$destructured===' => '1',
                    '$destructured_by_key===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableOfANestedListResolvedByTheInnerForeach' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /** @return list<list<T>> */
                        public function chunks(): array { return [[$this->value]]; }
                    }

                    final class Foo { const C = 1; }

                    $box = new Box(new Foo());
                    $c = null;
                    foreach ($box->chunks() as $chunk) {
                        foreach ($chunk as $foo) {
                            $c = $foo::C;
                        }
                    }',
                'assertions' => [
                    '$c===' => '1|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByIssetCoalesceAndArrayKeyExists' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /** @return array<string, T> */
                        public function byName(): array { return ["a" => $this->value]; }
                    }

                    final class Foo { const C = 1; }

                    $foos = (new Box(new Foo()))->byName();
                    $by_isset = null;
                    $by_key_exists = null;
                    if (isset($foos["a"])) {
                        $foo = $foos["a"];
                        $by_isset = $foo::C;
                    }
                    if (array_key_exists("b", $foos)) {
                        $foo = $foos["b"];
                        $by_key_exists = $foo::C;
                    }
                    $maybe_foo = $foos["c"] ?? null;',
                'assertions' => [
                    '$by_isset===' => '1|null',
                    '$by_key_exists===' => '1|null',
                    '$maybe_foo===' => 'Foo|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableResolvedByDestructuringAnArrayAccess' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements ArrayAccess<int, T>
                     */
                    final class Vec implements ArrayAccess {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        public function offsetExists(mixed $offset): bool { return isset($this->items[$offset]); }

                        /** @return T */
                        public function offsetGet(mixed $offset): mixed { return $this->items[$offset]; }

                        public function offsetSet(mixed $offset, mixed $value): void {}

                        public function offsetUnset(mixed $offset): void {}
                    }

                    final class Foo { const C = 1; }

                    $vec = new Vec([new Foo()]);
                    [$first] = $vec;
                    $c = $first::C;',
                'assertions' => [
                    '$c===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemOfAVariableAndAnArrayArmCombinesBoth' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /** @return non-empty-list<T|array<int, string>> */
                        public function items(): array { return [$this->value]; }
                    }

                    /** @var array<int, int> $ints */
                    $ints = [];
                    $box = new Box($ints);
                    $item = $box->items()[0];',
                'assertions' => [
                    '$item===' => 'array<int, int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateGivenToAConstructionIsItsBound' => [
                'code' => '<?php
                    /**
                     * @template Tk
                     * @template Tv
                     */
                    final class Queue {
                        /**
                         * @param Tk $key
                         * @param Tv $value
                         */
                        public function enqueue(mixed $key, mixed $value): void {}

                        /** @return Tk */
                        public function firstKey(): mixed { throw new Exception(); }

                        /** @return null|array{0: Tk, 1: Tv} */
                        public function consume(): ?array { return null; }
                    }

                    /**
                     * @template Tk
                     * @template Tv
                     * @param iterable<Tk, Tv> $values
                     * @return Tk
                     */
                    function firstKey(iterable $values): mixed {
                        $queue = new Queue();
                        foreach ($values as $key => $value) {
                            $queue->enqueue($key, $value);
                        }

                        return $queue->firstKey();
                    }

                    /**
                     * @template Tk
                     * @template Tv
                     * @param iterable<Tk, Tv> $values
                     * @return Generator<Tk, Tv, null, void>
                     */
                    function inOrder(iterable $values): Generator {
                        $queue = new Queue();
                        if (is_array($values)) {
                            foreach ($values as $key => $value) {
                                $queue->enqueue($key, $value);
                            }
                        }

                        while ($item = $queue->consume()) {
                            yield $item[0] => $item[1];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templatePartlyTakenByAConcreteParamPartIsTheBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param T|int $item */
                        public function add(mixed $item): void {}

                        /** @return list<T> */
                        public function all(): array { return []; }
                    }

                    /**
                     * @template T as int|string
                     * @param T $value
                     * @return list<T>
                     */
                    function f($value): array {
                        $bag = new Bag();
                        $bag->add($value);
                        $items = [];
                        foreach ($bag->all() as $item) {
                            $items[] = $item;
                        }

                        return $items;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // Known limit: an item read out of a construction is resolved to what its type variable stands for at
            // the read (as what a call returns is), and keeps no link to the variable. What the read requires
            // (`string` here) is no longer a bound of the variable, so the widening that follows isn't reported
            'knownLimitItemReadBeforeAWideningDoesNotConstrainIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param iterable<T> $items */
                        public function __construct(iterable $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /** @return list<T> */
                        public function all(): array { return []; }
                    }

                    function takesString(string $s): void {}

                    /** @param list<string> $names */
                    function f(array $names): void {
                        $bag = new Bag($names);
                        foreach ($bag->all() as $name) {
                            takesString($name);
                        }
                        $bag->add(42);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // Known limit: the item a foreach reads is resolved once, before the loop is analysed, so what the body
            // adds to the iterated construction (`B` here) isn't seen by the reads of the item in later iterations
            'knownLimitForeachItemDoesNotSeeWhatTheLoopAdds' => [
                'code' => '<?php
                    final class A { public function a(): void {} }
                    final class B {}

                    function f(): void {
                        $it = new ArrayObject([new A()]);
                        foreach ($it as $item) {
                            if (count($it) === 1) {
                                $it->append(new B());
                            }
                            $item->a();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructorWithSiblingImplementationsSatisfiesInvariantProperty' => [
                'code' => '<?php
                    /** @template V */
                    final class Collection {
                        /** @param list<V> $items */
                        public function __construct(public array $items) {}
                    }

                    interface Foo {}
                    interface Bar extends Foo {}
                    interface Baz extends Foo {}

                    function createBar(): Bar { return new class implements Bar {}; }
                    function createBaz(): Baz { return new class implements Baz {}; }

                    final class Ctx {
                        /** @var Collection<Foo> */
                        public Collection $items;

                        public function __construct() {
                            $this->items = new Collection([createBar(), createBaz()]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureCallResolvesTypeVariableInReturn' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return T */
                        public function get(): mixed { return $this->v; }

                        /** @return Closure():T */
                        public function getter(): Closure { return fn() => $this->v; }
                    }

                    $b = new Box(1);
                    $g = $b->get(...);
                    $r = $g();
                    $dynamic = $b->{"get"}(...)();
                    $fromGetter = $b->getter()();',
                'assertions' => [
                    '$r===' => '1',
                    '$dynamic===' => '1',
                    '$fromGetter===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfMagicMethodResolvesTypeVariableInReturn' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed { return $this->v; }
                    }

                    $b = new Box(1);
                    $r = $b->get(...)();',
                'assertions' => [
                    '$r===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfMethodResolvesTypeVariableThroughLaterBounds' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public int|string $v) {}

                        /** @param T $v */
                        public function set(int|string $v): void { $this->v = $v; }

                        /** @return T */
                        public function get(): int|string { return $this->v; }
                    }

                    $b = new Box(1);
                    $g = $b->get(...);
                    $b->set("two");
                    $r = $g();',
                'assertions' => [
                    '$r===' => "'two'|1",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionAndStaticCallResolveTypeVariableInReturn' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return list<T> */
                        public function all(): array { return [$this->v]; }
                    }

                    final class Util {
                        /**
                         * @template R
                         * @param list<R> $l
                         * @return R
                         */
                        public static function first(array $l): mixed { return $l[0]; }
                    }

                    /**
                     * @template R
                     * @param list<R> $l
                     * @return R
                     */
                    function first(array $l): mixed { return $l[0]; }

                    $b = new Box(1);
                    $fromFunction = first($b->all());
                    $fromStatic = Util::first($b->all());
                    $fromCallMap = current($b->all());',
                'assertions' => [
                    '$fromFunction===' => '1',
                    '$fromStatic===' => '1',
                    '$fromCallMap===' => '1|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultThatNothingCanConstrainIsWidenedToTheDeclaredType' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return Setting<R>
                         */
                        public static function of(mixed $value): Setting {
                            return new Setting($value);
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @return Setting<R>
                     */
                    function setting(mixed $value): Setting {
                        return new Setting($value);
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /** @param non-empty-string $locale */
                    function saveLocale(string $locale): void {
                        save(Setting::of($locale));
                        save(setting($locale));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultOfATemplateNothingCanConstrain' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    /** @template T */
                    final class Value {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function get(): mixed { return $this->value; }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @return Value<R>
                     */
                    function value(mixed $value): Value { return new Value($value); }

                    /** @return Value<Animal> */
                    function animal(): Value { return value(new Dog()); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultThatNothingCanConstrainIsWidenedPastTheConstraintOfTheCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    class Animal {}
                    final class Dog extends Animal {}

                    /**
                     * @template R of Animal
                     * @param R $value
                     * @return Setting<R>
                     */
                    function setting(Animal $value): Setting {
                        return new Setting($value);
                    }

                    /** @param Setting<object> $setting */
                    function save(Setting $setting): void {}

                    /** @param Setting<Animal> $setting */
                    function saveAnimal(Setting $setting): void {}

                    save(setting(new Dog()));
                    saveAnimal(setting(new Dog()));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultIsWidenedWhenNoObjectBindsTheTemplate' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {
                            $this->items[] = $item;
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param Collection<R>|null $rest
                     * @return Collection<R>
                     */
                    function collect(mixed $value, ?Collection $rest = null): Collection {
                        return new Collection([$value, ...($rest->items ?? [])]);
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param Collection<R> ...$rest
                     * @return Collection<R>
                     */
                    function merge(mixed $value, Collection ...$rest): Collection {
                        $items = [$value];
                        foreach ($rest as $collection) {
                            foreach ($collection->items as $item) {
                                $items[] = $item;
                            }
                        }
                        return new Collection($items);
                    }

                    /**
                     * @template R
                     * @param Collection<R>|list<R> $value
                     * @return Collection<R>
                     */
                    function wrap(Collection|array $value): Collection {
                        return new Collection($value instanceof Collection ? $value->items : $value);
                    }

                    /** @param Collection<Animal> $animals */
                    function take(Collection $animals): void {}

                    function test(Dog $dog): void {
                        take(collect($dog));
                        take(collect($dog, null));
                        take(merge($dog));
                        take(wrap([$dog]));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenAnObjectKnownNowhereElseIsWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /** @param Box<T> $box */
                        public function __construct(private readonly Box $box) {}
                    }

                    /** @param Editor<int> $editor */
                    function editCount(Editor $editor): void {}

                    /** @param Editor<string> $editor */
                    function editName(Editor $editor): void {}

                    /**
                     * @param list<string> $names
                     * @param non-empty-string $name
                     */
                    function edit(array $names, string $name): void {
                        editCount(new Editor(new Box(count($names))));
                        editName(new Editor(new Box($name)));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultIsWidenedToTheDeclaredType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<string>
                     */
                    function viaVariable(Collection $ids): Collection
                    {
                        $urls = $ids->map(fn(int $id): string => "/posts/" . $id);

                        return $urls;
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<string>
                     */
                    function viaMethod(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $id): string => "/posts/" . $id);
                    }

                    /** @return Collection<string> */
                    function viaStaticMethod(int $id): Collection { return Collection::of("/posts/" . $id); }

                    /** @return Collection<string> */
                    function viaFunction(int $id): Collection { return box("/posts/" . $id); }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<Animal>
                     */
                    function ofObjects(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $_): Animal => new Dog());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionGivenNothingForATemplateReturnsAnOpenObject' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    $omitted = collect();
                    $omitted->put(1, "a");
                    $empty = collect([]);
                    $empty->put(1, "a");
                    $first = $empty->first();',
                'assertions' => [
                    '$omitted===' => "Coll<`_0:1, `_1:'a'>",
                    '$empty===' => "Coll<`_2:1, `_3:'a'>",
                    '$first===' => "'a'|null",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodGivenNothingForATemplateReturnsAnOpenObject' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template K of array-key
                         * @template V
                         * @param array<K, V> $items
                         * @return self<K, V>
                         */
                        public function with(array $items = []): self { return new self($items); }
                    }
                    /** @param Coll<int, int> $ints */
                    function test(Coll $ints): void {
                        $omitted = $ints->with();
                        $omitted->put("a", "b");
                        $empty = $ints->with([]);
                        $empty->put("a", "b");
                        /** @psalm-check-type-exact $first = \'b\'|null */
                        $first = $empty->first();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticMethodGivenNothingForATemplateReturnsAnOpenObject' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template K of array-key
                         * @template V
                         * @param iterable<K, V>|null $items
                         * @return static<K, V>
                         */
                        public static function make(?iterable $items = null): static { return new static(is_array($items) ? $items : []); }
                    }
                    $omitted = Coll::make();
                    $omitted->put("a", "b");
                    $empty = Coll::make([]);
                    $empty->put("a", "b");',
                'assertions' => [
                    '$omitted===' => "Coll<`_0:'a', `_1:'b'>",
                    '$empty===' => "Coll<`_2:'a', `_3:'b'>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallTakesTheTypeItIsReturnedOrPassedAs' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    /** @param Coll<int, string> $names */
                    function take(Coll $names): void {}

                    /** @return Coll<int, string> */
                    function neverFilled(): Coll { return collect(); }

                    /** @return Coll<int, string> */
                    function filled(int $key, string $value): Coll {
                        $names = collect();
                        $names->put($key, $value);
                        return $names;
                    }

                    take(collect());
                    take(collect([]));
                    $names = collect();
                    take($names);
                    $names->put(1, "a");',
                'assertions' => [
                    '$names===' => 'Coll<int, string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallFilledInALoop' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    /** @param Coll<int, string> $names */
                    function take(Coll $names): void {}

                    /** @param list<string> $values */
                    function test(array $values): void {
                        $names = collect();
                        foreach ($values as $key => $value) {
                            $names->put($key, $value);
                        }
                        take($names);

                        foreach ($values as $value) {
                            $each = collect();
                            $each->put(1, $value);
                            take($each);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallInALoopHasNoValueOfTheLastPass' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    function take(?int $value): void {}

                    /** @param list<int> $values */
                    function test(array $values): void {
                        foreach ($values as $value) {
                            $names = collect();
                            $names->put(1, $value);
                            take($names->first());
                            $names->put(2, "a");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallNeverFilledIsReadAsEmpty' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    $names = collect();
                    $first = $names->first();
                    $all = $names->all();',
                'assertions' => [
                    '$first===' => 'null',
                    '$all===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallWithABoundedTemplate' => [
                'code' => '<?php
                    interface Model {}
                    final class User implements Model {}
                    final class Post implements Model {}

                    /** @template T */
                    final class Query {
                        /** @param T $item */
                        public function add(mixed $item): void {}
                    }

                    /**
                     * @template T of Model
                     * @param array<int, T> $models
                     * @return Query<T>
                     */
                    function query(array $models = []): Query { return new Query(); }

                    /**
                     * @template T of Model
                     * @param class-string<T>|null $class
                     * @return Query<T>
                     */
                    function queryOf(?string $class = null): Query { return new Query(); }

                    $query = query();
                    $query->add(new User());
                    $query->add(new Post());
                    $of_class = queryOf();
                    $of_class->add(new User());',
                'assertions' => [
                    '$query===' => 'Query<`_0:Post|User>',
                    '$of_class===' => 'Query<`_1:User>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallWithACovariantTemplate' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Stream {
                        /** @param T $item */
                        public function push(mixed $item): void {}

                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    /**
                     * @template T
                     * @param iterable<T>|null $items
                     * @return Stream<T>
                     */
                    function stream(?iterable $items = null): Stream { return new Stream(); }

                    $stream = stream();
                    $stream->push(1);
                    $first = $stream->first();',
                'assertions' => [
                    '$stream===' => 'Stream<`_0:1>',
                    '$first===' => '1|null',
                ],
                'ignored_issues' => ['InvalidTemplateParam'],
                'php_version' => '8.1',
            ],
            'callResultOfAMethodReturningStaticIsWidenedToTheDeclaredType' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Items {
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return static<R>
                         */
                        abstract public function map(callable $callback): static;
                    }

                    /**
                     * @param Items<int> $numbers
                     * @return Items<string>
                     */
                    function names(Items $numbers): Items {
                        return $numbers->map(fn(int $number): string => "item.$number");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfATraitMethodReturningStaticIsWidenedToTheDeclaredType' => [
                'code' => '<?php
                    trait Mapping {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        abstract public function with(mixed $value): static;
                    }

                    /** @template T */
                    abstract class Items {
                        use Mapping;
                    }

                    /**
                     * @param Items<int> $numbers
                     * @return Items<int|string>
                     */
                    function withName(Items $numbers, string $name): Items {
                        return $numbers->with($name);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticIsWidenedWhenSubclassConstrainsTemplate' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Items {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        abstract public function with(mixed $value): static;
                    }

                    /**
                     * @template T
                     * @extends Items<T>
                     */
                    abstract class MutableItems extends Items {
                        /** @param T $value */
                        abstract public function add(mixed $value): void;
                    }

                    /** @param MutableItems<int|string> $items */
                    function addNumber(MutableItems $items): void {
                        $items->add(5);
                    }

                    /** @param MutableItems<int> $items */
                    function viaStatic(MutableItems $items, string $name): void {
                        addNumber($items->with($name));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticIsWidenedWhenCalledThroughParent' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Items {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        public function with(mixed $value): static {
                            throw new Exception(get_debug_type($value));
                        }
                    }

                    /**
                     * @template T
                     * @extends Items<T>
                     */
                    abstract class MutableItems extends Items {
                        /** @param T $value */
                        abstract public function add(mixed $value): void;

                        public function viaParent(string $name): void {
                            addNumber(parent::with($name));
                        }
                    }

                    /** @param MutableItems<int|string> $items */
                    function addNumber(MutableItems $items): void {
                        $items->add(5);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticMapsReorderedSubclassTemplates' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    abstract class BasePair {
                        /**
                         * @template R1
                         * @template R2
                         * @param R1 $first
                         * @param R2 $second
                         * @return static<R1, R2>
                         */
                        abstract public function withPair(mixed $first, mixed $second): static;
                    }

                    /**
                     * @template X
                     * @template Y
                     * @extends BasePair<Y, X>
                     */
                    abstract class MutablePair extends BasePair {
                        /** @param X $value */
                        abstract public function addX(mixed $value): void;
                    }

                    /** @param MutablePair<int|string, bool> $pair */
                    function acceptPair(MutablePair $pair): void {
                        $pair->addX(5);
                    }

                    /** @param MutablePair<int, bool> $pair */
                    function widenReordered(MutablePair $pair, string $name): void {
                        acceptPair($pair->withPair(true, $name));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticFollowsMultiLevelInheritance' => [
                'code' => '<?php
                    /** @template U */
                    abstract class BaseItems {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        abstract public function with(mixed $value): static;
                    }

                    /**
                     * @template U
                     * @extends BaseItems<U>
                     */
                    abstract class MiddleItems extends BaseItems {}

                    /**
                     * @template V
                     * @extends MiddleItems<V>
                     */
                    abstract class LeafItems extends MiddleItems {
                        /** @param V $value */
                        abstract public function add(mixed $value): void;
                    }

                    /** @param LeafItems<int|string> $items */
                    function addNumber(LeafItems $items): void {
                        $items->add(5);
                    }

                    /** @param LeafItems<int> $items */
                    function viaMultiLevel(LeafItems $items, string $name): void {
                        addNumber($items->with($name));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticWidensCovariantParentInInvariantSubclass' => [
                'code' => '<?php
                    /** @template-covariant T */
                    abstract class CovParent {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        abstract public function with(mixed $value): static;
                    }

                    /**
                     * @template T
                     * @extends CovParent<T>
                     */
                    abstract class InvariantChild extends CovParent {
                        /** @param T $value */
                        abstract public function add(mixed $value): void;
                    }

                    /** @param InvariantChild<int|string> $items */
                    function addNumber(InvariantChild $items): void {
                        $items->add(5);
                    }

                    /** @param InvariantChild<int> $items */
                    function viaCovariantParent(InvariantChild $items, string $name): void {
                        addNumber($items->with($name));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callResultTakesTheTypeOfPropertiesAndParameters' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    final class Holder {
                        /** @var Collection<Animal> */
                        private Collection $animals;

                        public function __construct() { $this->animals = box(new Dog()); }

                        /** @return Collection<Animal> */
                        public function get(): Collection { return $this->animals; }
                    }

                    /** @param Collection<Animal> $_animals */
                    function takesAnimals(Collection $_animals): void {}

                    takesAnimals(box(new Dog()));',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultKeepsWhatItWasInferredAs' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    $dogs = box(new Dog());
                    $dogs->first()?->bark();
                    $dog = $dogs->first();

                    $looped = box(new Dog());
                    foreach ([1, 2, 3] as $_) {
                        $looped = $looped->map(fn(Dog $dog): Dog => clone $dog);
                    }
                    $item = $looped->first();

                    $widened = box(new Dog());
                    $widened->add(new Animal());
                    $animal = $widened->first();',
                'assertions' => [
                    '$dog===' => 'Dog|null',
                    '$item===' => 'Dog|null',
                    '$animal===' => 'Animal|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultIsWidenedByTheNextCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @param Collection<int> $ids */
                    function chained(Collection $ids): void
                    {
                        $ids->map(fn(int $id): string => "a" . $id)->add(5);
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<int|string>
                     */
                    function widened(Collection $ids): Collection
                    {
                        $urls = $ids->map(fn(int $id): string => "a" . $id);
                        $urls->add(5);

                        return $urls;
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<int>|Collection<string>
                     */
                    function oneOfTwo(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $id): string => "a" . $id);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAClosureThatReturnsAnotherCallResult' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    final class Factory {
                        /**
                         * @template R
                         * @param callable(int): R $callback
                         * @return Collection<R>
                         */
                        public static function make(callable $callback): Collection
                        {
                            return new Collection([$callback(1)]);
                        }
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<Collection<int>>
                     */
                    function viaMethod(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $_): Collection => box(1));
                    }

                    /** @return Collection<Collection<int|string>> */
                    function viaStaticMethod(): Collection
                    {
                        return Factory::make(fn(int $_): Collection => box(1));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenToAParameterNamingATemplateInsideIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<Collection<T>> $_collections
                     * @return Collection<T>
                     */
                    function flatten(Collection $_collections): Collection { return new Collection([]); }

                    /**
                     * @template T
                     * @param Collection<list<T>> $_lists
                     * @return T
                     */
                    function firstOf(Collection $_lists): mixed { throw new Exception(); }

                    /** @param Collection<int> $_ids */
                    function takesInts(Collection $_ids): void {}

                    /** @param Collection<string> $_names */
                    function takesStrings(Collection $_names): void {}

                    /** @param Collection<int> $ids */
                    function f(Collection $ids, int $id): void
                    {
                        takesInts(flatten(box(box($id))));
                        takesInts(flatten($ids->map(fn(int $i): Collection => box($i))));
                    }

                    $flat = flatten(box(box(random_int(0, 9))));
                    $first = firstOf(box([random_int(0, 9)]));',
                'assertions' => [
                    '$flat' => 'Collection<int<0, 9>>',
                    '$first' => 'int<0, 9>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultReadAsAnArray' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    final class User { public int $age = 1; }

                    $n = random_int(0, 9);

                    $filtered = array_filter(box($n > 3 ? $n : null)->all());
                    $column = array_column(box(["id" => $n])->all(), "id");
                    $ages = array_column(box(new User())->all(), "age");
                    $merged = array_merge(...box([$n, $n])->all());

                    $boxes = box(box(1))->all();
                    $boxes[0]->add("a");',
                'assertions' => [
                    '$filtered' => 'array<int<0, max>, int<4, 9>>',
                    '$column' => 'list<int<0, 9>>',
                    '$ages' => 'list<int>',
                    '$merged' => 'list<int<0, 9>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultWidenedByAFunctionThatAddsToIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $collection
                     * @param T $item
                     */
                    function addTo(Collection $collection, mixed $item): void { $collection->add($item); }

                    /** @param Collection<int|string> $_ids */
                    function takesBoth(Collection $_ids): void {}

                    function f(int $id, string $name): void
                    {
                        $ids = box($id);
                        addTo($ids, $name);
                        takesBoth($ids);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultsThatDifferByALiteralGivenToAGenericFunction' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $_collection
                     * @return T
                     */
                    function peek(Collection $_collection): mixed { throw new Exception(); }

                    function f(int $id, bool $b): int
                    {
                        $ids = $b ? box($id) : box(5);

                        return peek($ids) + 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultThatFitsADeclaredTypeMergedWithIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $first
                     * @param Collection<T> $_second
                     * @param T $item
                     */
                    function merge(Collection $first, Collection $_second, mixed $item): void { $first->add($item); }

                    /** @param Collection<non-empty-string> $names */
                    function f(Collection $names): void { merge($names, box("a"), "b"); }

                    /**
                     * @template T
                     * @param Collection<T> $_collection
                     * @return T
                     */
                    function peek(Collection $_collection): mixed { throw new Exception(); }

                    /**
                     * @param list<int> $ids
                     * @return list<int>
                     */
                    function g(array $ids, bool $b): array { return peek($b ? box($ids) : box([])); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenToAParameterNamingATemplateInAClassStringOrAUnion' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    final class User {}

                    /**
                     * @template T of object
                     * @param Collection<class-string<T>> $_classes
                     * @return T
                     */
                    function make(Collection $_classes): object { throw new Exception(); }

                    /**
                     * @template T
                     * @param Collection<T|null> $_items
                     * @return T
                     */
                    function notNull(Collection $_items): mixed { throw new Exception(); }

                    /**
                     * @template T
                     * @param Collection<T> $_items
                     * @return (T is array ? 1 : 2)
                     */
                    function kind(Collection $_items): int { throw new Exception(); }

                    $user = make(box(User::class));
                    $not_null = notNull(box(rand(0, 1) ? random_int(0, 9) : null));
                    $kind = kind(box(random_int(0, 9)));',
                'assertions' => [
                    '$user' => 'User',
                    '$not_null' => 'int<0, 9>',
                    '$kind===' => '2',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionOnATemplateNothingBindsMayTakeEitherBranch' => [
                'code' => '<?php
                    class Dog {}

                    /** @template T of object|null */
                    final class Query {
                        public function __construct(string $sql) {
                            echo $sql;
                        }

                        /** @return (T is Dog ? int : string) */
                        public function key(): int|string {
                            return 1;
                        }

                        /** @return (T is null ? null : string) */
                        public function name(): ?string {
                            return null;
                        }
                    }

                    /** @template T of int|string */
                    final class Out {}

                    /**
                     * @template T of int|string
                     * @param Out<T> $_out
                     * @return (T is string ? 1 : 2)
                     */
                    function kind(Out $_out): int {
                        return 1;
                    }

                    $query = new Query("");
                    $key = $query->key();
                    $name = $query->name();
                    $kind = kind(new Out());

                    if ($name !== null) {
                        echo $name;
                    }',
                'assertions' => [
                    '$key===' => 'int|string',
                    '$name===' => 'null|string',
                    '$kind===' => '1|2',
                ],
                'ignored_issues' => ['InvalidReturnStatement', 'InvalidReturnType'],
                'php_version' => '8.0',
            ],
            'conditionOnATemplateIsOnTheValuesTheObjectHasSoFar' => [
                'code' => '<?php
                    class Dog {}
                    class Cat {}

                    /** @template T of object */
                    final class Pets {
                        /** @param T $pet */
                        public function add(object $pet): void {}

                        /** @return (T is Dog ? int : string) */
                        public function key(): int|string {
                            return 1;
                        }
                    }

                    $pets = new Pets();
                    $of_any = $pets->key();
                    $pets->add(new Dog());
                    $of_dogs = $pets->key();
                    $pets->add(new Cat());
                    $of_both = $pets->key();',
                'assertions' => [
                    '$of_any===' => 'int|string',
                    '$of_dogs===' => 'int',
                    '$of_both===' => 'int|string',
                ],
                'ignored_issues' => ['InvalidReturnStatement', 'InvalidReturnType'],
                'php_version' => '8.0',
            ],
            'branchOfAConditionOnATemplateStaysOpenToWidening' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param T $item */
                        public function __construct(mixed $item) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /** @return (T is null ? null : Coll<T>) */
                        public function filled(): ?Coll {
                            return null;
                        }
                    }

                    $filled = (new Coll(1))->filled();
                    $filled->add("a");

                    /** @template T */
                    final class Box {
                        /** @return (T is null ? never : self<T>) */
                        public function filled(): self {
                            return $this;
                        }
                    }

                    /** @return Box<int> */
                    function ints(): Box {
                        return (new Box())->filled();
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnStatement', 'InvalidReturnType'],
                'php_version' => '8.0',
            ],
            'callResultWidenedToWhatTheCallbackTakes' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param callable(R): void $callback
                     * @return Collection<R>
                     */
                    function tap(mixed $value, callable $callback): Collection
                    {
                        $callback($value);

                        return new Collection([$value]);
                    }

                    /** @return Collection<Animal> */
                    function typed(): Collection { return tap(new Dog(), function (Animal $_): void {}); }

                    /** @return Collection<Animal> */
                    function untyped(): Collection { return tap(new Dog(), function ($_): void {}); }

                    /** @return Collection<Animal> */
                    function named(): Collection { return tap(callback: function (Animal $_): void {}, value: new Dog()); }

                    /**
                     * @template R
                     * @param R $value
                     * @param callable(R): void $first
                     * @param callable(R): void $second
                     * @return Collection<R>
                     */
                    function tapTwice(mixed $value, callable $first, callable $second): Collection
                    {
                        $first($value);
                        $second($value);

                        return new Collection([$value]);
                    }

                    /** @return Collection<Animal> */
                    function typedThenUntyped(): Collection
                    {
                        return tapTwice(new Dog(), function (Animal $_): void {}, function ($_): void {});
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultOfATypeDerivedFromItsTemplates' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @template R
                     * @param T $value
                     * @param (callable(T): R)|null $callback
                     * @return Collection<($callback is null ? T : R)>
                     */
                    function then(mixed $value, ?callable $callback): Collection { throw new Exception(); }

                    /**
                     * @template R of array
                     * @template K of key-of<R>
                     * @param R $row
                     * @param K $key
                     * @return Collection<R[K]>
                     */
                    function column(array $row, string $key): Collection { throw new Exception(); }

                    $then = then(1, fn(int $_): string => "a" . rand(0, 9));
                    $column = column(["name" => "x", "age" => 3], "age");',
                'assertions' => [
                    '$then' => 'Collection<string>',
                    '$column===' => 'Collection<3>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultInALoopKeepsOneVariablePerCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @var Collection<string> $query */
                    $query = new Collection([]);
                    foreach ([["x", "y"], ["z"]] as $filters) {
                        foreach ($filters as $filter) {
                            if ($filter === "x") {
                                $query = $query->map(fn(string $s): string => $s . "x");
                            } else {
                                $query = $query->map(fn(string $s): string => $s . "y");
                            }
                        }
                    }',
                'assertions' => [
                    '$query===' => 'Collection<`_0:non-falsy-string>|Collection<`_1:non-falsy-string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAClassWithATemplateMixin' => [
                'code' => '<?php
                    final class Dog { public function bark(): int { return 1; } }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Proxy {
                        /** @param T $object */
                        public function __construct(public mixed $object) {}

                        /** @param T $object */
                        public function set(mixed $object): void { $this->object = $object; }

                        public function __call(string $_name, array $_args): mixed { return null; }
                    }

                    /**
                     * @template R
                     * @param R $object
                     * @return Proxy<R>
                     */
                    function proxy(mixed $object): Proxy { return new Proxy($object); }

                    $ofCall = proxy(new Dog())->bark();
                    $ofNew = (new Proxy(new Dog()))->bark();',
                'assertions' => [
                    '$ofCall' => 'int',
                    '$ofNew' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfMethodKeepsNestedTypeVariables' => [
                // as in the result of the call, a variable nested in the result stays the object's own
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public int|string $v) {}

                        /** @param T $v */
                        public function set(int|string $v): void { $this->v = $v; }

                        /** @return list<T> */
                        public function all(): array { return [$this->v]; }

                        /** @return static */
                        public function self(): static { return $this; }
                    }

                    $b = new Box(1);
                    $all = $b->all(...);
                    $self = $b->self(...)();
                    $r = $all();',
                'assertions' => [
                    '$r===' => 'list<`_0:1>',
                    '$self===' => 'Box<`_0:1>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'constructionInAClosureAnalysedForEachReceiverType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return T */
                        public function get(): mixed { return $this->v; }
                    }

                    final class TakesIntCallback {
                        /** @param Closure(int): int $_c */
                        public function m(Closure $_c): void {}
                    }

                    final class TakesFloatCallback {
                        /** @param Closure(float): float $_c */
                        public function m(Closure $_c): void {}
                    }

                    function f(TakesIntCallback|TakesFloatCallback $x): void {
                        $x->m(fn($v) => (new Box($v))->get());
                    }

                    function g(TakesFloatCallback|TakesIntCallback $x): void {
                        $x->m(fn($v) => (new Box($v))->get());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'loopPassReadsWhatAPreviousIterationRecorded' => [
                'code' => '<?php
                    /** @param list<string> $ids */
                    function f(array $ids): void {
                        $q = new SplPriorityQueue();
                        $priority = 0;
                        foreach ($ids as $id) {
                            if (!$q->isEmpty()) {
                                echo strlen($q->top());
                            }
                            $q->insert($id, ++$priority);
                        }
                    }',
            ],
            'mixedWriteAfterPropertyRequirementSuppressedAtTheWrite' => [
                'code' => '<?php
                    final class Groups {
                        /** @var SplObjectStorage<object, array<int, string>> */
                        private SplObjectStorage $groups;

                        public function __construct() {
                            $this->groups = new SplObjectStorage();
                        }

                        /** @param mixed $g */
                        public function reset(object $o, $g): void {
                            $this->groups = new SplObjectStorage();
                            /** @psalm-suppress MixedArgumentTypeCoercion */
                            $this->groups[$o] = (array) $g;
                        }
                    }',
            ],
            'constructionCoalesceAssignedToStaticPropertyTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class C {
                        /** @var SplObjectStorage<H, array<int, string>>|null */
                        private static ?SplObjectStorage $m = null;

                        /** @return array<int, string> */
                        public static function f(H $h): array {
                            return (self::$m ??= new SplObjectStorage())[$h] ?? [];
                        }
                    }',
            ],
            'constructionAssignedToStaticPropertyTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class C {
                        /** @var SplObjectStorage<H, array<int, string>>|null */
                        private static ?SplObjectStorage $m = null;

                        /** @return array<int, string> */
                        public static function f(H $h): array {
                            self::$m = new SplObjectStorage();
                            return self::$m[$h] ?? [];
                        }
                    }',
            ],
            'constructionCoalesceAssignedToPropertyItemTakesItsType' => [
                'code' => '<?php
                    final class D {
                        /** @var array<string, SplObjectStorage<object, array<string, bool>>> */
                        private array $r = [];

                        /** @return array<string, bool> */
                        public function f(string $e, object $o): array {
                            $w = $this->r[$e] ??= new SplObjectStorage();
                            $m = $w[$o] ?? [];
                            $m["x"] = true;
                            $w[$o] = $m;
                            return $m;
                        }
                    }',
            ],
            'constructionCoalesceAssignedToItemOfAnotherObjectPropertyTakesItsType' => [
                'code' => '<?php
                    final class D {
                        /** @var array<string, SplObjectStorage<object, array<string, bool>>> */
                        public array $r = [];
                    }

                    $d = new D();
                    $w = $d->r["e"] ??= new SplObjectStorage();
                    $m = $w[new stdClass()] ?? [];',
                'assertions' => [
                    '$m===' => 'array<string, bool>',
                ],
            ],
            'constructionCoalesceAssignedToStaticPropertyItemTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class S {
                        /** @var array<string, SplObjectStorage<H, array<int, string>>> */
                        private static array $r = [];

                        /** @return array<int, string> */
                        public static function f(H $h, string $e): array {
                            return (self::$r[$e] ??= new SplObjectStorage())[$h] ?? [];
                        }
                    }',
            ],
            'constructionAssignedToADocumentedStaticVariableTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    function f(H $h): int {
                        /** @var SplObjectStorage<H, int>|null */
                        static $st = null;
                        $st = new SplObjectStorage();
                        return $st[$h];
                    }',
            ],
            'constructionAssignedThroughAPropertyReferenceTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class R {
                        /** @var SplObjectStorage<H, array<int, string>>|null */
                        private ?SplObjectStorage $m = null;

                        /** @return array<int, string> */
                        public function f(H $h): array {
                            $ref = &$this->m;
                            $ref = new SplObjectStorage();
                            return $ref[$h] ?? [];
                        }
                    }',
            ],
            'constructionAssignedToPropertyItemTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var array<string, SplObjectStorage<H, array<int, string>>> */
                        private array $r = [];

                        /** @return array<int, string> */
                        public function f(H $h, string $e): array {
                            $this->r[$e] = new SplObjectStorage();
                            return $this->r[$e][$h] ?? [];
                        }
                    }',
            ],
            'constructionAssignedToPropertyShapeItemTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var array{a?: SplObjectStorage<H, array<int, string>>} */
                        private array $s = [];

                        /** @return array<int, string> */
                        public function f(H $h): array {
                            $w = new SplObjectStorage();
                            $this->s["a"] = $w;
                            return $w[$h];
                        }
                    }',
            ],
            'constructionAppendedToListPropertyTakesItsType' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var list<SplObjectStorage<H, array<int, string>>> */
                        private array $l = [];

                        /** @return array<int, string> */
                        public function f(H $h): array {
                            $w = new SplObjectStorage();
                            $this->l[] = $w;
                            return $w[$h];
                        }
                    }',
            ],
            'arrayReduceOverListOfWidenedVariable' => [
                // the callback receives every value added after the construction,
                // not only what the constructor arguments implied
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([1]);
                    $c->add("x");
                    $last = array_reduce($c->all(), fn($carry, $i) => $i, null);
                    $mapped = array_map(fn($i) => $i, $c->all());',
                'assertions' => [
                    '$last===' => "'x'|1|null",
                    '$mapped===' => "list<'x'|1>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'untypedMethodCallbackOfWidenedVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([1]);
                    $c->add("x");
                    $mapped = $c->map(fn($i) => $i);
                    $c->each(function ($i): void {});',
                'assertions' => [
                    '$mapped===' => "list<'x'|1>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typedCallbackAcceptingEveryValueOfWidenedVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([1]);
                    $c->add("x");
                    $joined = array_reduce($c->all(), fn(string $carry, int|string $i): string => $carry . $i, "");
                    $c->each(function (int|string $i): void {});',
                'assertions' => [
                    '$joined===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callbackOfVariableWidenedWithTheSameType' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([1]);
                    $c->add(2);
                    $last = array_reduce($c->all(), fn($carry, $i) => $i, null);',
                'assertions' => [
                    '$last===' => '1|2|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAVariableResolvesThroughItsValues' => [
                'code' => '<?php
                    /** @template T as object */
                    class Box {
                        /** @param T $o */
                        public function __construct(object $o) {}

                        /** @param T $o */
                        public function add(object $o): void {}

                        /** @return class-string<T> */
                        public function getName(): string { throw new Exception(); }
                    }

                    final class P {}
                    final class Q {}

                    $box = new Box(new P());
                    $name = $box->getName();

                    $widened = new Box(new P());
                    $widened->add(new Q());
                    $widened_name = $widened->getName();',
                'assertions' => [
                    '$box===' => 'Box<`_0:P>',
                    '$name===' => 'class-string<P>',
                    '$widened_name===' => 'class-string<P>|class-string<Q>',
                ],
            ],
            'classStringOfAVariableResolvesInASubclass' => [
                'code' => '<?php
                    /** @template T as object */
                    class Base {
                        /** @param T $o */
                        public function __construct(object $o) {}

                        /** @return class-string<T> */
                        public function getName(): string { throw new Exception(); }

                        /** @param T $o */
                        public function isInstance(object $o): bool { return true; }
                    }

                    /**
                     * @template T as object
                     * @extends Base<T>
                     */
                    final class Child extends Base {
                        /** @param T $o */
                        public function __construct(object $o) { parent::__construct($o); }
                    }

                    final class P {}

                    $child = new Child(new P());
                    $name = $child->getName();',
                'assertions' => [
                    '$child===' => 'Child<`_0:P>',
                    '$name===' => 'class-string<P>',
                ],
            ],
            'keyOfValueOfAndIndexedAccessOfAVariableResolveThroughItsValues' => [
                'code' => '<?php
                    /** @template T of array<string, int> */
                    final class Row {
                        /** @param T $a */
                        public function __construct(array $a) {}

                        /** @param T $a */
                        public function add(array $a): void {}

                        /** @return key-of<T> */
                        public function key() { throw new Exception(); }

                        /** @return value-of<T> */
                        public function value() { throw new Exception(); }

                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         * @return T[K]
                         */
                        public function at(string $k) { throw new Exception(); }
                    }

                    $row = new Row(["a" => 1]);
                    $key = $row->key();
                    $value = $row->value();
                    $at = $row->at("a");

                    $widened = new Row(["a" => 1]);
                    $widened->add(["b" => 2]);
                    $widened_key = $widened->key();',
                'assertions' => [
                    '$row===' => 'Row<`_0:array{a: 1}>',
                    '$key===' => "'a'",
                    '$value===' => '1',
                    '$at===' => '1',
                    '$widened_key===' => "'a'|'b'",
                ],
            ],
            'propertiesOfAVariableResolveThroughItsValues' => [
                'code' => '<?php
                    /** @template T as object */
                    final class Box {
                        /** @param T $o */
                        public function __construct(object $o) {}

                        /** @param T $o */
                        public function add(object $o): void {}

                        /** @return properties-of<T> */
                        public function props() { throw new Exception(); }
                    }

                    final class P {
                        public int $x = 0;
                    }

                    $box = new Box(new P());
                    $props = $box->props();',
                'assertions' => [
                    '$box===' => 'Box<`_0:P>',
                    '$props===' => 'array{x: int}',
                ],
            ],
            'assertionOfAParentNarrowsTheVariableOfASubclass' => [
                'code' => '<?php
                    /** @template T as object */
                    class Base {
                        /** @param T $o */
                        public function __construct(object $o) {}

                        /** @param T $o */
                        public function isInstance(object $o): bool { return true; }

                        /**
                         * @template C of object
                         * @param class-string<C> $c
                         * @psalm-assert-if-true self<T&C> $this
                         */
                        public function isSubclassOf(string $c): bool { return true; }
                    }

                    /**
                     * @template T as object
                     * @extends Base<T>
                     */
                    final class Child extends Base {
                        /** @param T $o */
                        public function __construct(object $o) { parent::__construct($o); }
                    }

                    interface I {}
                    class P {}

                    $child = new Child(new P());
                    if (!$child->isSubclassOf(I::class)) {
                        throw new Exception();
                    }

                    $kept = new Child(new P());
                    assert($kept instanceof Base);',
                'assertions' => [
                    '$child===' => 'Child<P&I>',
                    '$kept===' => 'Child<`_1:P>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'assertionOnAVariableBoundToItsOwnObject' => [
                'code' => '<?php
                    /** @template T */
                    class Base {}

                    /**
                     * @template T
                     * @extends Base<T>
                     */
                    final class Box extends Base {
                        /** @param T $v */
                        public function __construct(mixed $v) {}

                        /** @param T $v */
                        public function add(mixed $v): void {}
                    }

                    final class P {}

                    $box = new Box(new P());
                    $box->add($box);
                    assert($box instanceof Base);',
                'assertions' => [
                    '$box===' => 'Box<`_0:Box<`_0>|P>',
                ],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'propertiesOfAVariableWithSeveralValues' => [
                'code' => '<?php
                    /** @template T as object */
                    final class Box {
                        /** @param T $o */
                        public function __construct(object $o) {}

                        /** @param T $o */
                        public function add(object $o): void {}

                        /** @return properties-of<T> */
                        public function props() { throw new Exception(); }
                    }

                    final class P {
                        public int $x = 0;
                    }

                    final class Q {
                        public string $x = "";
                    }

                    $box = new Box(new P());
                    $box->add(new Q());
                    $props = $box->props();',
                'assertions' => [
                    '$props===' => 'array{x: int|string}',
                ],
            ],
        ];
    }

    public function testMixedArgumentMessageShowsTheResolvedNestedVariable(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                final class Bag {
                    /** @var list<T> */
                    private array $items = [];
                    /** @param T $item */
                    public function push(mixed $item): void { $this->items[] = $item; }
                }

                /** @template U of string */
                final class Gen {
                    /** @var Bag<list<U>> */
                    public Bag $lists;
                    /** @param U $u */
                    public function __construct(mixed $u) { $this->lists = new Bag(); }
                }

                function f(mixed $m): void {
                    $g = new Gen("a");
                    $g->lists->push($m);
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $messages = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $messages[] = $issue->type . ': ' . $issue->message;
        }

        $this->assertSame(
            ["MixedArgument: Argument 1 of Bag::push cannot be mixed, expecting list<'a'>"],
            $messages,
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'nullAssignedToAPropertyOfATypeVariableBoundedByObject' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    final class A {
                        /** @var T */
                        public $prop;

                        /**
                         * @param T $value
                         */
                        public function __construct($value) {
                            $this->prop = $value;
                        }
                    }

                    $obj = new A(new stdClass());
                    $obj->prop = null;',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:34 - Type'
                    . ' null should be a subtype of object',
            ],
            'nullArgumentForATypeVariableBoundedByObject' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     */
                    final class A {
                        /**
                         * @param T $value
                         */
                        public function __construct(public $value) {}

                        /**
                         * @param T $value
                         */
                        public function set($value): void {
                            $this->value = $value;
                        }
                    }

                    $obj = new A(new stdClass());
                    $obj->set(null);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:31 - Type'
                    . ' null should be a subtype of object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constructionOfATemplateNothingCanConstrainTakenAsTwoTypeArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }
                    }

                    /** @param Coll<int> $_ints */
                    function takesInts(Coll $_ints): void {}

                    /** @param Coll<string> $_strings */
                    function takesStrings(Coll $_strings): void {}

                    $coll = new Coll();
                    takesInts($coll);
                    takesStrings($coll);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:34',
            ],
            'privatePropertyOfANewObjectGivenAnotherTypeThanTheOneReturned' => [
                'code' => '<?php
                    /** @template V */
                    final class Table {
                        /** @var list<V> */
                        private array $rows = [];

                        /** @return Table<int> */
                        public static function ints(): self {
                            $table = new Table();
                            $table->rows[] = "a";

                            return $table;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'falseArgumentIsCheckedAgainstADeclaredTypeArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class A {
                        /**
                         * @param T $value
                         */
                        public function __construct($value) {}

                        /**
                         * @param T $value
                         */
                        public function takeValue($value): void {}
                    }

                    /** @var A<int> */
                    $obj = new A(1);
                    $obj->takeValue(false);',
                'error_message' => 'InvalidArgument',
            ],
            'mixedConstructionCallableParamRequirement' => [
                // a value that entered the variable as mixed is then required to
                // be a Foo by the callable's parameter: reported at the call, as
                // the eager `Collection<mixed>` model did
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param iterable<array-key, T> $items */
                        public function __construct(private iterable $items) {}

                        /** @param T $item */
                        public function add($item): void {}

                        /** @param callable(T): string $cb */
                        public function map(callable $cb): void {
                            foreach ($this->items as $item) {
                                $cb($item);
                            }
                        }
                    }

                    final class Foo {
                        public int $x = 0;
                    }

                    /** @param iterable<array-key, mixed> $items */
                    function mapMixed(iterable $items): void {
                        $c = new Collection($items);
                        $c->map(static fn (Foo $foo): string => (string) $foo->x);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:25:29 - Type mixed should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedConstructionReturnedAsTypedGeneric' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add($item): void {
                            $this->items[] = $item;
                        }
                    }

                    final class Foo {}

                    /**
                     * @param list<mixed> $items
                     * @return Box<Foo>
                     */
                    function boxMixed(array $items): Box {
                        return new Box($items);
                    }',
                'error_message' => 'MixedReturnTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:20:32 - The type 'Box<mixed>' is more general than the declared return type 'Box<Foo>' for boxMixed",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'constructorlessConstructionSeesValuesAddedAfterward' => [
                'code' => '<?php
                    /** @template T */
                    final class NoCtor {
                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /** @return NoCtor<int> */
                    function make(): NoCtor {
                        $n = new NoCtor();
                        $n->add("a");
                        return $n;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:33 - Type 'a' should be a subtype of int",
            ],
            'constructorlessInvariantConstructionRejectsTwoInstantiations' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param T $x */
                        public function add($x): void {}
                    }

                    /** @param Coll<int> $c */
                    function takesInts(Coll $c): void {}

                    /** @param Coll<string> $c */
                    function takesStrings(Coll $c): void {}

                    function both(): void {
                        $c = new Coll();
                        takesInts($c);
                        takesStrings($c);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:17:38 - Type int should be a subtype of string',
            ],
            'constructorlessConstructionKeepsTemplateConstraint' => [
                'code' => '<?php
                    /** @template T of int */
                    final class NoCtor {
                        /** @param T $x */
                        public function add($x): void {}
                    }

                    $n = new NoCtor();
                    $n->add("a");',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:9:29 - Type 'a' should be a subtype of int",
            ],
            'mixedConstructionAssignedToTypedProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add($item): void {
                            $this->items[] = $item;
                        }
                    }

                    final class Foo {}

                    final class Holder {
                        /** @var Box<Foo> */
                        public Box $box;

                        /** @param list<mixed> $items */
                        public function __construct(array $items) {
                            $this->box = new Box($items);
                        }
                    }',
                'error_message' => 'MixedPropertyTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:21:42 - \$this->box expects 'Box<Foo>',  parent type `Box<mixed>` provided",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'propertyRequirementThenMixedWrite' => [
                // the property requires array<int, string> first, the mixed
                // value comes later: reported where it is written, as the
                // eager model reported the offsetSet() argument
                'code' => '<?php
                    final class Groups {
                        /** @var SplObjectStorage<object, array<int, string>> */
                        private SplObjectStorage $groups;

                        public function __construct() {
                            $this->groups = new SplObjectStorage();
                        }

                        /** @param mixed $g */
                        public function reset(object $o, $g): void {
                            $this->groups = new SplObjectStorage();
                            $this->groups[$o] = (array) $g;
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:13:49 - Type array<array-key, mixed> should be a subtype of array<int',
            ],
            'propertyRequirementThenCoercedWrite' => [
                'code' => '<?php
                    final class Names {
                        /** @var SplObjectStorage<object, non-empty-string> */
                        private SplObjectStorage $names;

                        public function __construct() {
                            $this->names = new SplObjectStorage();
                        }

                        public function reset(object $o, string $name): void {
                            $this->names = new SplObjectStorage();
                            $this->names[$o] = $name;
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:12:48 - Type string should be a subtype of non-empty-string',
            ],
            'mixedWriteThenPropertyRequirement' => [
                // the mixed value comes first: reported where the property
                // requires something else
                'code' => '<?php
                    final class Groups {
                        /** @var SplObjectStorage<object, array<int, string>> */
                        private SplObjectStorage $groups;

                        /** @param mixed $g */
                        public function __construct(object $o, $g) {
                            $s = new SplObjectStorage();
                            $s[$o] = (array) $g;
                            $this->groups = $s;
                        }
                    }',
                'error_message' => 'MixedPropertyTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:10:45 - Type array<array-key, mixed> should be a subtype of array<int',
            ],
            'argumentRequirementThenMixedWrite' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, array<int, string>> $s */
                    function takes(SplObjectStorage $s): void {}

                    /** @param mixed $g */
                    function fill(object $o, $g): void {
                        $s = new SplObjectStorage();
                        takes($s);
                        $s[$o] = (array) $g;
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:34 - Type array<array-key, mixed> should be a subtype of array<int',
            ],
            'argumentRequirementThenMixedWriteInLoop' => [
                // analyzing the loop body again doesn't make the requirement
                // come after the write
                'code' => '<?php
                    /** @param SplObjectStorage<object, array<int, string>> $s */
                    function takes(SplObjectStorage $s): void {}

                    /**
                     * @param list<object> $os
                     * @param mixed $g
                     */
                    function fill(array $os, $g): void {
                        $s = new SplObjectStorage();
                        foreach ($os as $o) {
                            takes($s);
                            $s[$o] = (array) $g;
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:13:38 - Type array<array-key, mixed> should be a subtype of array<int',
            ],
            'argumentRequirementThenCoercedPropertyWrite' => [
                // a value assigned to a property after the requirement is
                // reported as the property coercion, not the argument one
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public $v) {}
                    }

                    /** @param Box<non-empty-string> $b */
                    function takes(Box $b): void {}

                    /** @param non-empty-string $n */
                    function fill(string $n, string $s): void {
                        $b = new Box($n);
                        takes($b);
                        $b->v = $s;
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:15:33 - Type string should be a subtype of non-empty-string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentRequirementThenInvalidWrite' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, array<int, string>> $s */
                    function takes(SplObjectStorage $s): void {}

                    function fill(object $o): void {
                        $s = new SplObjectStorage();
                        takes($s);
                        $s[$o] = [1 => 2];
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:8:34 - Type array{1: 2} should be a subtype of array<int',
            ],
            'writeThenArgumentRequirementOfAnObjectBuiltEmpty' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Bag<int> $bag */
                    function takes(Bag $bag): void {}

                    $bag = new Bag();
                    $bag->push("hello");
                    takes($bag);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:16:27 - Type \'hello\' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeThenNarrowerCallbackOfAnObjectBuiltEmpty' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @param callable(T): void $callback */
                        public function each(callable $callback): void { array_map($callback, $this->items); }
                    }

                    $bag = new Bag();
                    $bag->push("hello");
                    $bag->each(static function (int $item): void { echo $item; });',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:16:32 - Type \'hello\' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'arrayGivenToAnIterableOfATypeVariableBoundedByObject' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Bag {
                        /** @param T $first */
                        public function __construct(public object $first) {}

                        /** @param iterable<T> $more */
                        public function add(iterable $more): void {
                            foreach ($more as $item) {
                                $this->first = $item;
                            }
                        }
                    }

                    /** @param array<int> $ints */
                    function f(array $ints): void {
                        $bag = new Bag(new stdClass());
                        $bag->add($ints);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:18:35 - Type int should be a subtype of object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedArrayGivenToAnIterableOfATypeVariable' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Bag {
                        /** @param T $first */
                        public function __construct(public object $first) {}

                        /** @param iterable<T> $more */
                        public function add(iterable $more): void {
                            foreach ($more as $item) {
                                $this->first = $item;
                            }
                        }
                    }

                    /** @return Bag<stdClass> */
                    function f(array $more): Bag {
                        $bag = new Bag(new stdClass());
                        $bag->add($more);
                        return $bag;
                    }',
                'error_message' => 'MixedReturnTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectBuiltEmptyRejectsWhatThePropertyItIsAssignedToDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    function f(Holder $holder): void {
                        $b = new Bag();
                        $holder->bag = $b;
                        $b->push(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:22:34 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anotherVariableOfAnObjectBuiltEmptyRejectsWhatThePropertyDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    $same = $b;
                    $holder->bag = $b;
                    $same->push(1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:23:33 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltFromAnEmptyArrayRejectsWhatTheStaticPropertyItIsAssignedToDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public static ?Bag $bag = null;
                    }

                    $b = new Bag([]);
                    Holder::$bag = $b;
                    $b->push(1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:21:30 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyRejectsWhatTheListPropertyItIsAppendedToDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var list<Bag<string>> */
                        public array $bags = [];
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    $holder->bags[] = $b;
                    $b->push(1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:22:30 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyRejectsWhatThePropertyOfItsParentTypeDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    interface Collection {
                        /** @param T $item */
                        public function push(mixed $item): void;
                    }

                    /**
                     * @template K of string
                     * @template V
                     * @implements Collection<V>
                     */
                    final class Bag implements Collection {
                        /**
                         * @param K $kind
                         * @param array<V> $items
                         */
                        public function __construct(public mixed $kind, private array $items = []) {}

                        /** @param V $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    final class Holder {
                        /** @var Collection<string>|null */
                        public ?Collection $items = null;
                    }

                    $holder = new Holder();
                    $b = new Bag("kind");
                    $holder->items = $b;
                    $b->push(1);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:32:30 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyAssignedToPropertiesOfDifferentTypes' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class Holder {
                        /** @var Bag<string>|null */
                        public ?Bag $strings = null;

                        /** @var Bag<int>|null */
                        public ?Bag $ints = null;
                    }

                    $holder = new Holder();
                    $b = new Bag();
                    $holder->strings = $b;
                    $holder->ints = $b;',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:25:37 - $holder->ints with declared type \'Bag<int>|null\' cannot',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectBuiltEmptyRejectsWhatThePropertyOfEachObjectDoesNotTake' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param array<T> $items */
                        public function __construct(private array $items = []) {}

                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }
                    }

                    final class One {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    final class Other {
                        /** @var Bag<string>|null */
                        public ?Bag $bag = null;
                    }

                    function f(One|Other $holder): void {
                        $b = new Bag();
                        $holder->bag = $b;
                        $b->push(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:27:34 - Argument 1 of Bag::push expects string, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unionAlternativesAllViolated' => [
                // what every alternative of the declared union requires is
                // still enforced
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     */
                    class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(array $items = []) {}

                        /**
                         * @param TKey $k
                         * @param TValue $v
                         */
                        public function set($k, $v): void {}
                    }

                    class Item {}
                    class Other {}

                    /**
                     * @param list<Other> $items
                     * @return Coll<string, Item>|Coll<int, Item>
                     */
                    function fromList(array $items): Coll {
                        return new Coll($items);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:25:32 - Type Other should be a subtype of Item',
            ],
            'coercedArgumentRequirementIsArgumentTypeCoercion' => [
                // a construction whose element type is only a parent of what a
                // call requires is reported as the eager model reported it
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }
                    }

                    class Base {}
                    final class Child extends Base {}

                    /** @param Box<Child> $b */
                    function takesChildBox(Box $b): void {}

                    /** @param list<Base> $items */
                    function pass(array $items): void {
                        takesChildBox(new Box($items));
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:19:39 - Type Base should be a subtype of Child',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'coercedPropertyRequirementIsPropertyTypeCoercion' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }
                    }

                    class Base {}
                    final class Child extends Base {}

                    final class Holder {
                        /** @var Box<Child> */
                        public Box $a;

                        /** @param list<Base> $x */
                        public function __construct(array $x) {
                            $this->a = new Box($x);
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:20:40 - Type Base should be a subtype of Child',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callbackTooNarrowForValueAddedAfterConstruction' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([1]);
                    $c->add("x");
                    $c->each(function (int $i): void {});',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:26:30 - Type \'x\' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueAddedAfterConstructionMustFitTheConstructorCallback' => [
                'code' => '<?php
                    /** @template T */
                    final class CallbackPipe {
                        /** @param Closure(T): void $callback */
                        public function __construct(private Closure $callback) {}
                        /** @param T $v */
                        public function push(mixed $v): void { ($this->callback)($v); }
                    }
                    function f(): void {
                        $p = new CallbackPipe(function (int $x): void {});
                        $p->push("s");
                        $p->push(1);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:34 - Type \'s\' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nestedVariableMessageShowsTheValueItStandsFor' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var list<T> */
                        private array $items = [];
                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @template U */
                    final class Gen {
                        /** @var Bag<list<U>> */
                        public Bag $lists;
                        /** @param U $u */
                        public function __construct(mixed $u) { $this->lists = new Bag(); }
                    }

                    function f(): void {
                        $g = new Gen("a");
                        $g->lists->push("notalist");
                    }',
                'error_message' => 'Argument 1 of Bag::push expects list<\'a\'>, but \'notalist\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedVariableRefusesAWrongValueThroughABoundedTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var list<T> */
                        private array $items = [];
                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @template U of string */
                    final class Gen {
                        /** @var Bag<list<U>> */
                        public Bag $lists;
                        /** @param U $u */
                        public function __construct(mixed $u) { $this->lists = new Bag(); }
                    }

                    function f(): void {
                        $g = new Gen("a");
                        $g->lists->push([1]);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:20:41 - Type 1 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedVariableArrayShapeMessageShowsResolvedType' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @var list<T> */
                        private array $items = [];
                        /** @param T $item */
                        public function push(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @template U of string */
                    final class Gen {
                        /** @var Bag<array{a: list<U>, b: int}> */
                        public Bag $shapes;
                        /** @param U $u */
                        public function __construct(mixed $u) { $this->shapes = new Bag(); }
                    }

                    function f(): void {
                        $g = new Gen("a");
                        $g->shapes->push(["a" => "x", "b" => "y"]);
                    }',
                'error_message' => 'offset \'a\' expects list<\'a\'>, \'x\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'untypedCallbackSeesObjectAddedAfterConstruction' => [
                'code' => '<?php
                    final class A {
                        public function onlyA(): int { return 1; }
                    }
                    final class B {}

                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }

                        /**
                         * @template R
                         * @param callable(T): R $f
                         * @return list<R>
                         */
                        public function map(callable $f): array { return array_map($f, $this->items); }

                        /** @param callable(T): void $f */
                        public function each(callable $f): void { foreach ($this->items as $i) { $f($i); } }
                    }

                    $c = new Coll([new A()]);
                    $c->add(new B());
                    $c->each(function ($x): void { $x->onlyA(); });',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:31:56 - Method B::onlyA does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'readSitesSeeValuesAddedAfterConstruction' => [
                // a value added after the construction is one the read may
                // see, not only what the constructor arguments implied
                'code' => '<?php
                    final class A {
                        public function onlyA(): int { return 1; }
                    }
                    final class B {}

                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add($item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function toList(): array { return $this->items; }
                    }

                    function f(): int {
                        $c = new Coll([new A()]);
                        $c->add(new B());
                        $sum = 0;
                        foreach ($c->toList() as $x) {
                            $sum += $x->onlyA();
                        }
                        return $sum;
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:24:41 - Method B::onlyA does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inhabitedVariableNotContainedByNeverReturn' => [
                // returning `a<int>` where `@return a<never>` is declared must be
                // rejected: an inhabited type variable is not a subtype of `never`
                // (Hack reports the invariant `nothing` mismatch, "Expected nothing
                // ... But got int"). The exact Psalm issue is not important — this
                // guards only that it stays an error, not silently accepted.
                'code' => '<?php
                    /** @template T */
                    final class a {
                        /** @param T $t */
                        public function __construct(public $t) {}
                        /** @param callable(T, T): mixed $func */
                        public function sortBy(callable $func): void {}
                    }

                    /** @return a<never> */
                    function f(): a { return new a(5); }',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedConstructorInferenceCoercesClosureParam' => [
                // the constructor infers TValue as mixed (lower bound mixed); the
                // closure parameter constrains it from above (TValue <: Item),
                // and mixed does not coerce to Item, so MixedArgumentTypeCoercion
                // is reported at reconciliation — as it is for a non-`new`
                // Table<mixed>, and as Hack reports ("Expected Item but got mixed")
                'code' => '<?php
                    class Item {
                        public int $id = 0;
                    }

                    /** @template TValue */
                    class Table {
                        /** @param iterable<array-key, TValue> $data */
                        public function __construct(iterable $data) {}

                        /** @param callable(TValue): mixed $content */
                        public function column($content): void {}
                    }

                    /** @param iterable<array-key, mixed> $items */
                    function prepareTable(iterable $items): void {
                        $table = new Table($items);
                        $table->column(static function (Item $item): int {
                            return $item->id;
                        });
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'constructorBoundThenClosureParamConflict' => [
                // an unbound variable gains a lower bound (int, via set) and an
                // upper bound (Item, via the closure parameter); they cannot
                // hold together, as Hack reports ("Expected Item but got int")
                'code' => '<?php
                    class Item {
                        public int $id = 0;
                    }

                    /** @template T */
                    class Box {
                        public function __construct() {}

                        /** @param T $v */
                        public function set($v): void {}

                        /** @param callable(T): mixed $cb */
                        public function each($cb): void {}
                    }

                    function process(): void {
                        $box = new Box();
                        $box->set(5);
                        $box->each(static function (Item $item): int {
                            return $item->id;
                        });
                    }',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'unboundConstructorTemplateViolatesSiblingConstraint' => [
                'code' => '<?php
                    /**
                     * @template TItem of int
                     * @template TList as list<TItem>
                     */
                    final class Lists {
                        public function __construct() {}

                        /** @param TList $list */
                        public function add(array $list): void {}
                    }

                    function bad(): void {
                        $lists = new Lists();
                        $lists->add(["a"]);
                    }',
                'error_message' => 'somefile.php:15:37 - Type \'a\' should be a subtype of int',
            ],
            'unboundConstructorTemplateViolatesChainedSiblingConstraints' => [
                'code' => '<?php
                    /**
                     * @template T1 of int
                     * @template T2 of list<T1>
                     * @template T3 of list<T2>
                     */
                    final class Chain {
                        public function __construct() {}

                        /** @param T3 $lists */
                        public function add(array $lists): void {}
                    }

                    function bad(): void {
                        $chain = new Chain();
                        $chain->add([["a"]]);
                    }',
                'error_message' => 'somefile.php:16:37 - Type \'a\' should be a subtype of int',
            ],
            'unboundConstructorTemplateViolatesInvariantSiblingConstraint' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @template TBox of Box<T>
                     */
                    final class Shelf {
                        public function __construct() {}

                        /** @param TBox $box */
                        public function put(Box $box): void {}
                    }

                    /**
                     * @param Box<int> $ints
                     * @param Box<string> $strings
                     */
                    function f(Box $ints, Box $strings): void {
                        $shelf = new Shelf();
                        $shelf->put($ints);
                        $shelf->put($strings);
                    }',
                'error_message' => 'somefile.php:25:37 - Type int should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'typeVariableBoundViolation' => [
                'code' => '<?php
                    /** @template T of int */
                    class IntBox {
                        public function __construct() {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    function probe(): void {
                        $box = new IntBox();
                        $box->add("nope");
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:12:35 - Type 'nope' should be a subtype of int",
            ],
            'constructorBoundConflictsWithDeclaredReturn' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     */
                    class Box {
                        /** @param T $t */
                        public function __construct(public $t) {}
                        /** @param T $item */
                        public function set($item): void {
                            $this->t = $item;
                        }
                    }

                    /** @return Box<string> */
                    function bad(): Box {
                        $box = new Box(1);
                        $box->set("two");
                        return $box;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:16:32 - Type 1 should be a subtype of string",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newObjectThatNothingCanConstrainOfAnotherTypeArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    function saveDebug(bool $debug): string {
                        return save(new Setting($debug));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'declaredObjectThatNothingCanConstrainIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /** @param Setting<non-empty-string> $setting */
                    function saveLocale(Setting $setting): string {
                        return save($setting);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectOrADeclaredOneThatNothingCanConstrainIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /**
                     * @param Setting<non-empty-string> $setting
                     * @param non-empty-string $locale
                     */
                    function saveLocale(Setting $setting, string $locale, bool $known): string {
                        return save($known ? $setting : new Setting($locale));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'declaredObjectOrANewOneThatNothingCanConstrainIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /**
                     * @param Setting<non-empty-string> $setting
                     * @param non-empty-string $locale
                     */
                    function saveLocale(Setting $setting, string $locale, bool $known): string {
                        return save($known ? new Setting($locale) : $setting);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'typeArgumentThatAMethodTakesFromANewObjectIsNotAnotherType' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Deck {
                        /** @param array<TKey, TValue> $cards */
                        final public function __construct(private array $cards) {}

                        /**
                         * @template TResult
                         * @param callable(TValue): TResult $convert
                         * @return self<TKey, TResult>
                         */
                        public function convert(callable $convert): self {
                            return new self(array_map($convert, $this->cards));
                        }

                        /** @return array<TKey, TValue> */
                        public function cards(): array {
                            return $this->cards;
                        }
                    }

                    /** @param Deck<string, string> $deck */
                    function display(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    $suits = new Deck(["spade", "heart"]);
                    display($suits->convert(static fn (string $suit): string => $suit . "!"));',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'typeArgumentThatAMethodTakesFromADeclaredObjectIsNotWidened' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Deck {
                        /** @param array<TKey, TValue> $cards */
                        final public function __construct(private array $cards) {}

                        /**
                         * @template TResult
                         * @param callable(TValue): TResult $convert
                         * @return self<TKey, TResult>
                         */
                        public function convert(callable $convert): self {
                            return new self(array_map($convert, $this->cards));
                        }

                        /** @return array<TKey, TValue> */
                        public function cards(): array {
                            return $this->cards;
                        }
                    }

                    /** @param Deck<int, string> $deck */
                    function display(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    /** @param Deck<int<0, 1>, string> $suits */
                    function displayLabels(Deck $suits): void {
                        display($suits->convert(static fn (string $suit): string => $suit . "!"));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectIsNotNarrowedAfterTheObjectItsMethodReturnsWasWidened' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Deck {
                        /** @param array<TKey, TValue> $cards */
                        final public function __construct(private array $cards) {}

                        /**
                         * @template TResult
                         * @param callable(TValue): TResult $convert
                         * @return self<TKey, TResult>
                         */
                        public function convert(callable $convert): self {
                            return new self(array_map($convert, $this->cards));
                        }

                        /** @return array<TKey, TValue> */
                        public function cards(): array {
                            return $this->cards;
                        }
                    }

                    /** @param Deck<int, string> $deck */
                    function display(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    /** @param Deck<int<0, 1>, string> $deck */
                    function displayPair(Deck $deck): void {
                        echo implode(", ", $deck->cards());
                    }

                    function displayLabels(): void {
                        $suits = new Deck(["spade", "heart"]);
                        display($suits->convert(static fn (string $suit): string => $suit . "!"));
                        displayPair($suits);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectIsWidenedInTheNextPassOverALoop' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /** @return T */
                        public function value(): mixed {
                            return $this->box->value;
                        }
                    }

                    /** @param Box<string> $box */
                    function clearBox(Box $box): void {
                        $box->value = "";
                    }

                    /** @param non-empty-string $name */
                    function display(string $name): void {
                        echo $name;
                    }

                    /** @param non-empty-string $name */
                    function displayOften(string $name, int $times): void {
                        $holder = new Holder($name);

                        for ($i = 0; $i < $times; $i++) {
                            $box = $holder->box();
                            display($holder->value());
                            clearBox($box);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectInAnArrayIsNotWidenedWithTheObjectItsMethodReturns' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    /** @param Box<string> $box */
                    function clear(Box $box): void {
                        $box->value = "";
                    }

                    /** @param non-empty-string $name */
                    function clearHeld(string $name): void {
                        $holders = ["a" => new Holder($name)];
                        clear($holders["a"]->box());
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectInAPropertyIsNotWidenedWithTheObjectItsMethodReturns' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    /** @param Box<string> $box */
                    function clear(Box $box): void {
                        $box->value = "";
                    }

                    final class Names {
                        /** @var Holder<non-empty-string>|null */
                        private ?Holder $holder = null;

                        /** @param non-empty-string $name */
                        public function clear(string $name): void {
                            $this->holder = new Holder($name);
                            clear($this->holder->box());
                        }
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenAnInvariantArgumentIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /** @param Box<T> $box */
                        public function __construct(private readonly Box $box) {}

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    /** @param Editor<string> $editor */
                    function clear(Editor $editor): void {
                        $editor->box()->value = "";
                    }

                    /** @param Box<non-empty-string> $box */
                    function clearBox(Box $box): void {
                        clear(new Editor($box));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenAnotherNewObjectIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /** @param Box<T> $box */
                        public function __construct(private readonly Box $box) {}

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    /** @param Editor<string> $editor */
                    function clear(Editor $editor): void {}

                    /** @param non-empty-string $name */
                    function clearName(string $name): void {
                        $box = new Box($name);
                        clear(new Editor($box));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenANewObjectIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /** @param Box<T> $box */
                        public function __construct(private readonly Box $box) {}

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    /** @param Editor<string> $editor */
                    function clear(Editor $editor): void {}

                    /**
                     * @template R
                     * @param Box<R> $box
                     * @return Editor<R>
                     */
                    function editor(Box $box): Editor {
                        return new Editor($box);
                    }

                    /** @param non-empty-string $name */
                    function clearName(string $name): void {
                        $box = new Box($name);
                        clear(editor($box));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenAnObjectByNameToAVariadicIsNotWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /**
                         * @param T $seed
                         * @param Box<T> ...$boxes
                         */
                        public function __construct(mixed $seed, Box ...$boxes) {}
                    }

                    /**
                     * @template T
                     * @param T $seed
                     * @param Box<T> ...$boxes
                     * @return Editor<T>
                     */
                    function make(mixed $seed, Box ...$boxes): Editor {
                        return new Editor($seed, ...$boxes);
                    }

                    /** @param Editor<Animal> $editor */
                    function edit(Editor $editor): void {}

                    /** @param Box<Dog> $box */
                    function takeDogs(Box $box): void {}

                    function test(Dog $dog): void {
                        $box = new Box($dog);
                        edit(new Editor($dog, box: $box));
                        takeDogs($box);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:38:30 - Argument 1 of edit expects Editor<Animal>, but Editor<Dog> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenAnObjectByNameToAVariadicIsNotWidened' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}
                    }

                    /** @template T */
                    final class Editor {
                        /**
                         * @param T $seed
                         * @param Box<T> ...$boxes
                         */
                        public function __construct(mixed $seed, Box ...$boxes) {}
                    }

                    /**
                     * @template T
                     * @param T $seed
                     * @param Box<T> ...$boxes
                     * @return Editor<T>
                     */
                    function make(mixed $seed, Box ...$boxes): Editor {
                        return new Editor($seed, ...$boxes);
                    }

                    /** @param Editor<Animal> $editor */
                    function edit(Editor $editor): void {}

                    /** @param Box<Dog> $box */
                    function takeDogs(Box $box): void {}

                    function test(Dog $dog): void {
                        $box = new Box($dog);
                        edit(make($dog, box: $box));
                        takeDogs($box);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:38:30 - Argument 1 of edit expects Editor<Animal>, but Editor<Dog> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templateNamedByNoParameterStaysNever' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template V
                     * @return Coll<int, V>
                     */
                    function collect(): Coll { return new Coll(); }

                    collect()->put(1, "a");',
                'error_message' => "Argument 2 of Coll::put expects never, but 'a' provided",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallTakesNoValueOutsideTheBound' => [
                'code' => '<?php
                    interface Model {}

                    /** @template T */
                    final class Query {
                        /** @param T $item */
                        public function add(mixed $item): void {}
                    }

                    /**
                     * @template T of Model
                     * @param array<int, T> $models
                     * @return Query<T>
                     */
                    function query(array $models = []): Query { return new Query(); }

                    query()->add("a");',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfAStaticCallTakesNoValueOutsideTheBoundOfTheSubclass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Coll {
                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /**
                         * @template V
                         * @param array<V> $items
                         * @return static<V>
                         */
                        public static function make(array $items = []): static { throw new Exception(); }
                    }

                    interface Model {}

                    /**
                     * @template TItem
                     * @extends Coll<TItem>
                     */
                    abstract class SortedColl extends Coll {}

                    /**
                     * @template TModel of Model
                     * @extends SortedColl<TModel>
                     */
                    final class Models extends SortedColl {}

                    Models::make()->add("a");',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallFilledWithAnotherTypeThanItIsPassedAs' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    /** @param Coll<int, string> $names */
                    function take(Coll $names): void {}

                    $names = collect();
                    $names->put(1, 2);
                    take($names);',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'openObjectOfACallFilledWithAnotherTypeThanItWasPassedAs' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    final class Coll {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items = []) {}

                        /**
                         * @param TKey $key
                         * @param TValue $value
                         */
                        public function put(int|string $key, mixed $value): void { $this->items[$key] = $value; }

                        /** @return TValue|null */
                        public function first(): mixed { return array_values($this->items)[0] ?? null; }

                        /** @return array<TKey, TValue> */
                        public function all(): array { return $this->items; }
                    }
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array<K, V> $items
                     * @return Coll<K, V>
                     */
                    function collect(array $items = []): Coll { return new Coll($items); }

                    /** @param Coll<int, string> $names */
                    function take(Coll $names): void {}

                    function test(): void {
                        $names = collect();
                        $names->put(1, "a");
                        take($names);
                        $names->put(1, 2);
                    }',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenACallbackTakingTheTemplateIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Handler {
                        /**
                         * @param T $value
                         * @param Closure(T): void $callback
                         */
                        public function __construct(private readonly mixed $value, private readonly Closure $callback) {}

                        /** @return Closure(T): void */
                        public function callback(): Closure {
                            return $this->callback;
                        }
                    }

                    /** @param Handler<string> $handler */
                    function handle(Handler $handler): void {
                        ($handler->callback())("");
                    }

                    /**
                     * @param non-empty-string $value
                     * @param Closure(non-empty-string): void $callback
                     */
                    function handleNonEmpty(string $value, Closure $callback): void {
                        handle(new Handler($value, $callback));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectWidenedByACallIsNotNarrowedByTheNextOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /** @param Setting<non-empty-string> $setting */
                    function saveNonEmpty(Setting $setting): string {
                        return $setting->value();
                    }

                    /** @param non-empty-string $locale */
                    function saveLocale(string $locale): void {
                        $setting = new Setting($locale);
                        save($setting);
                        saveNonEmpty($setting);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenAsItsOwnTypeIsNotWidenedByTheNextCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }
                    }

                    final class Registry {
                        /** @var Holder<non-empty-string>|null */
                        public static ?Holder $holder = null;
                    }

                    /** @param Holder<non-empty-string> $holder */
                    function register(Holder $holder): void {
                        Registry::$holder = $holder;
                    }

                    /** @param Holder<string> $holder */
                    function clear(Holder $holder): void {
                        $holder->box()->value = "";
                    }

                    /** @param non-empty-string $name */
                    function registerThenClear(string $name): void {
                        $holder = new Holder($name);
                        register($holder);
                        clear($holder);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'newObjectGivenForATemplateIsNotWidenedByTheNextCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @template T */
                    final class Holder {
                        /** @var Box<T> */
                        private readonly Box $box;

                        /** @param T $value */
                        public function __construct(mixed $value) {
                            $this->box = new Box($value);
                        }

                        /** @return Box<T> */
                        public function box(): Box {
                            return $this->box;
                        }

                        /**
                         * @template U
                         * @param self<U> $holder
                         * @param U $value
                         */
                        public static function fill(self $holder, mixed $value): void {
                            $holder->box()->value = $value;
                        }
                    }

                    /** @return non-empty-string */
                    function name(): string {
                        return "a";
                    }

                    /**
                     * @template T
                     * @param Holder<T> $holder
                     */
                    function register(Holder $holder): void {}

                    /** @param Holder<string> $holder */
                    function clear(Holder $holder): void {
                        $holder->box()->value = "";
                    }

                    $holder = new Holder(name());
                    register($holder);
                    clear($holder);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'declaredObjectThatReplacesANewOneInALoopIsNotWidened' => [
                'code' => '<?php
                    /** @template T */
                    final class Setting {
                        /** @param T $value */
                        public function __construct(private readonly mixed $value) {}

                        /** @return T */
                        public function value(): mixed {
                            return $this->value;
                        }
                    }

                    /** @param Setting<string> $setting */
                    function save(Setting $setting): string {
                        return $setting->value();
                    }

                    /**
                     * @param non-empty-string $locale
                     * @param list<Setting<non-empty-string>> $settings
                     */
                    function saveLast(string $locale, array $settings): string {
                        $last = new Setting($locale);

                        foreach ($settings as $setting) {
                            $last = $setting;
                        }

                        return save($last);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructorBoundWideningBeyondConstraint' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     */
                    class Box {
                        /** @param T $t */
                        public function __construct(public $t) {}
                        /** @param T $item */
                        public function set($item): void {
                            $this->t = $item;
                        }
                    }

                    function bad(): void {
                        $box = new Box(1);
                        $box->set(new DateTime());
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:16:35 - Type DateTime should be a subtype of int|string",
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'laterInvariantArgumentPinDoesNotBlameEarlierValidCall' => [
                // vimeo/psalm#11937: the invalid takesStringBox call is reported
                // at its call site; the valid takesIntBox call stays silent.
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @param Box<int> $box */
                    function takesIntBox(Box $box): int {
                        return $box->value;
                    }

                    /** @param Box<string> $box */
                    function takesStringBox(Box $box): string {
                        return $box->value;
                    }

                    function inspect(): void {
                        $box = new Box(1);
                        takesIntBox($box);
                        takesStringBox($box);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:21:40 - Type 1 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invariantArgumentsTheContentFitsConflict' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    function f(): void {
                        $c = new Collection([new Dog()]);
                        takesAnimals($c);
                        takesDogs($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:23:35 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentsTheContentFitsConflictAtTheLaterOne' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    function f(): void {
                        $c = new Collection([new Dog()]);
                        takesDogs($c);
                        takesAnimals($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:23:38 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentConflictsWithTheReturnType' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    /** @return Collection<Dog> */
                    function f(): Collection {
                        $c = new Collection([new Dog()]);
                        takesAnimals($c);

                        return $c;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:25:32 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'literalInvariantArgumentConflictsWithAnEarlierWiderOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<int> $_c */
                    function takesInts(Collection $_c): void {}

                    /** @param Collection<1|2> $_c */
                    function takesOneOrTwo(Collection $_c): void {}

                    function f(): void {
                        $c = new Collection([1]);
                        takesInts($c);
                        takesOneOrTwo($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:20:39 - Type int should be a subtype of 1|2',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'propertyTypeConflictsWithAnInvariantArgument' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }
                    }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    final class Kennel {
                        /** @var Collection<Animal> */
                        public Collection $animals;

                        public function __construct()
                        {
                            $c = new Collection([new Dog()]);
                            takesDogs($c);
                            $this->animals = $c;
                        }
                    }',
                'error_message' => 'PropertyTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:28:46 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentWiderThanTheConstructorClassString' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T of object */
                    final class Repository {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}

                        /** @param T $_o */
                        public function save(object $_o): void {}
                    }

                    /** @param Repository<Animal> $_r */
                    function takesAnimals(Repository $_r): void {}

                    function f(): void {
                        takesAnimals(new Repository(Dog::class));
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:18:38 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantArgumentWiderThanOneOfTheConstructorCallbacks' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Handler {
                        /**
                         * @param Closure(T): void $callback
                         * @param Closure(T|null): void $fallback
                         * @param T $last
                         */
                        public function __construct(
                            public Closure $callback,
                            public Closure $fallback,
                            public mixed $last,
                        ) {}
                    }

                    /** @param Handler<Animal> $_h */
                    function takesAnimalHandler(Handler $_h): void {}

                    function f(): void {
                        $h = new Handler(function (Dog $_): void {}, function (?Dog $_): void {}, new Dog());
                        takesAnimalHandler($h);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:24:44 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'returnTypeWiderThanTheConstructorCallbackAllows' => [
                'code' => '<?php
                    abstract class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Handler {
                        /**
                         * @param Closure(T): void $callback
                         * @param T $last
                         */
                        public function __construct(private Closure $callback, private mixed $last) {}

                        /** @param T $item */
                        public function handle(mixed $item): void
                        {
                            ($this->callback)($item);
                            $this->last = $item;
                        }
                    }

                    /** @return Handler<Animal> */
                    function animals(): Handler
                    {
                        $handler = new Handler(function (Dog $_): void {}, new Dog());

                        return $handler;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:26:32 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unboundVariablePassedToConflictingInvariantParams' => [
                // with no content, two incompatible invariant requirements are
                // still caught (mirror bounds stand in).
                'code' => '<?php
                    /** @template T */
                    class Box {
                        public function __construct() {}
                        /** @param T $v */
                        public function set($v): void {}
                    }

                    /** @param Box<int> $b */
                    function takesInt(Box $b): void {}

                    /** @param Box<string> $b */
                    function takesStr(Box $b): void {}

                    function f(): void {
                        $box = new Box();
                        takesInt($box);
                        takesStr($box);
                    }',
                'error_message' => 'IncompatibleTypeParameters',
            ],
            'globalScopeBoundViolation' => [
                'code' => '<?php
                    /** @template T of int */
                    class IntBox {
                        public function __construct() {}

                        /** @param T $item */
                        public function add($item): void {}
                    }

                    $box = new IntBox();
                    $box->add("nope");',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:31 - Type 'nope' should be a subtype of int",
            ],
            'typeVariableOfNamespacedFileScopeIsReconciled' => [
                // the namespace declaration must not skip the reconciliation of
                // the bounds the file's top-level statements collected
                'code' => '<?php
                    namespace Foo;

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @param Box<int> $box */
                    function takesIntBox(Box $box): int {
                        return $box->value;
                    }

                    takesIntBox(new Box("x"));',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:15:33 - Type 'x' should be a subtype of int",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureCallResultIsCheckedAgainstLaterBounds' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public int|string $v) {}

                        /** @param T $v */
                        public function set(int|string $v): void { $this->v = $v; }

                        /** @return T */
                        public function get(): int|string { return $this->v; }
                    }

                    function takesInt(int $_i): void {}

                    function f(): void {
                        $b = new Box(1);
                        $g = $b->get(...);
                        $b->set("two");
                        takesInt($g());
                    }',
                'error_message' => "InvalidScalarArgument - src" . DIRECTORY_SEPARATOR
                    . "somefile.php:20:34 - Argument 1 of takesInt expects int, but 'two'|1 provided",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallResultIsCheckedAgainstResolvedTypeVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return list<T> */
                        public function all(): array { return [$this->v]; }
                    }

                    /**
                     * @template R
                     * @param list<R> $l
                     * @return R
                     */
                    function first(array $l): mixed { return $l[0]; }

                    function takesString(string $_s): void {}

                    function f(): void {
                        $b = new Box(1);
                        takesString(first($b->all()));
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'closureCallResultIsCheckedAgainstResolvedTypeVariable' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @return T */
                        public function get(): mixed { return $this->v; }
                    }

                    function takesString(string $_s): void {}

                    function f(): void {
                        $b = new Box(1);
                        $g = $b->get(...);
                        takesString($g());
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAnotherTypeThanTheDeclaredOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<int>
                     */
                    function ids(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $id): string => "a" . $id);
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:27:32 - The inferred type \'Collection<lowercase-string&non-falsy-string>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAMethodReturningStaticOfAnotherTypeThanTheDeclaredOne' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Items {
                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return static<R>
                         */
                        abstract public function map(callable $callback): static;
                    }

                    /**
                     * @param Items<int> $numbers
                     * @return Items<int>
                     */
                    function names(Items $numbers): Items {
                        return $numbers->map(fn(int $number): string => "item.$number");
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:32',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.0',
            ],
            'callResultOfInheritedMethodReturningStaticRejectsIncompatibleSubclassType' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Items {
                        /**
                         * @template R
                         * @param R $value
                         * @return static<R>
                         */
                        abstract public function with(mixed $value): static;
                    }

                    /**
                     * @template T
                     * @extends Items<T>
                     */
                    abstract class MutableItems extends Items {
                        /** @param T $value */
                        abstract public function add(mixed $value): void;
                    }

                    /** @param MutableItems<int> $items */
                    function needInts(MutableItems $items): void {
                        $items->add(5);
                    }

                    /** @param MutableItems<int> $items */
                    function badCall(MutableItems $items, string $name): void {
                        needInts($items->with($name));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callResultOfAnotherTypeThanTheParameter' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @param Collection<int> $_ids */
                    function takesInts(Collection $_ids): void {}

                    /** @param Collection<int> $ids */
                    function f(Collection $ids): void
                    {
                        takesInts($ids->map(fn(int $id): string => "a" . $id));
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:27:35 - Argument 1 of takesInts expects Collection<int>, '
                    . 'but Collection<lowercase-string&non-falsy-string> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAnotherTypeThanTheProperty' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    final class Ids {
                        /** @param Collection<int> $ids */
                        public function __construct(public Collection $ids) {}
                    }

                    function f(Ids $ids): void
                    {
                        $ids->ids = $ids->ids->map(fn(int $id): string => "a" . $id);
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:28:37 - $ids->ids with declared type \'Collection<int>\' cannot be '
                    . 'assigned type \'Collection<lowercase-string&non-falsy-string',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAParentTypeOfTheDeclaredOne' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<Dog>
                     */
                    function dogs(Collection $ids): Collection
                    {
                        return $ids->map(fn(int $_): Animal => new Animal());
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:30:32 - The type \'Collection<Animal>\' is more general',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultOfAnotherTypeInAShape' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return array{ids: Collection<int>}
                     */
                    function ids(Collection $ids): array
                    {
                        return ["ids" => $ids->map(fn(int $id): bool => $id > 5)];
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:27:32 - The inferred type \'array{ids: Collection<bool>}\' does not match the declared return type '
                    . '\'array{ids: Collection<int>}\' for ids' . "\n"
                    . '  offset \'ids\' expects Collection<int>, Collection<bool> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenAnotherTypeByALaterUse' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<string>
                     */
                    function urls(Collection $ids): Collection
                    {
                        $urls = $ids->map(fn(int $id): string => "a" . $id);
                        $urls->add(5);

                        return $urls;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:28:36 - Type 5 should be a subtype of string',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenAnotherTypeByAFunctionThatAddsToIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $collection
                     * @param T $item
                     */
                    function addTo(Collection $collection, mixed $item): void { $collection->add($item); }

                    /** @param Collection<int> $_ids */
                    function takesInts(Collection $_ids): void {}

                    function f(int $id, string $name): void
                    {
                        $ids = box($id);
                        addTo($ids, $name);
                        takesInts($ids);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:42:35 - Type string should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultsGivenAnotherTypeByAFunctionThatAddsToEach' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $first
                     * @param Collection<T> $second
                     * @param T $item
                     */
                    function addToBoth(Collection $first, Collection $second, mixed $item): void
                    {
                        $first->add($item);
                        $second->add($item);
                    }

                    /** @param Collection<int> $_ids */
                    function takesInts(Collection $_ids): void {}

                    function f(int $id, string $name): void
                    {
                        $first = box($id);
                        $second = box($id);
                        addToBoth($first, $second, $name);
                        takesInts($second);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:48:35 - Type string should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultThatDoesNotFitADeclaredTypeMergedWithIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $first
                     * @param Collection<T> $_second
                     * @param T $item
                     */
                    function merge(Collection $first, Collection $_second, mixed $item): void { $first->add($item); }

                    /** @param Collection<non-empty-string> $names */
                    function f(Collection $names): void
                    {
                        merge($names, box(""), "b");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:39:25 - Incompatible types found for T (must have only one of non-empty-string',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultsHoldingEachOtherGivenForTheSameTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        private array $items = [];

                        /** @param T ...$items */
                        public function __construct(mixed ...$items) { $this->items = array_values($items); }

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }

                    /**
                     * @template V
                     * @param V $item
                     * @return Box<V>
                     */
                    function make(mixed $item): Box { return new Box($item); }

                    /**
                     * @template T
                     * @param Box<T> $a
                     * @param Box<T> $b
                     */
                    function pair(Box $a, Box $b): void { $a->all(); $b->all(); }

                    $a = make(1);
                    $b = make(2);
                    $a->add($b);
                    $b->add($a);
                    pair($a, $b);',
                'error_message' => 'Incompatible types found for T (must have only one of'
                    . ' 1|Box<2|Box<1|Box<mixed>>>, 2|Box<1|Box<2|Box<mixed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueThatDoesNotFitADeclaredTypeGivenWithACallResult' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<T> $first
                     * @param Collection<T> $_second
                     * @param T $item
                     */
                    function merge(Collection $first, Collection $_second, mixed $item): void { $first->add($item); }

                    /** @param Collection<non-empty-string> $names */
                    function f(Collection $names): void
                    {
                        merge($names, box("a"), "");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:39:25 - Incompatible types found for T',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultInsideAnotherGivenAnotherTypeByALaterUse' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    final class Factory {
                        /**
                         * @template R
                         * @param callable(int): R $callback
                         * @return Collection<R>
                         */
                        public static function make(callable $callback): Collection
                        {
                            return new Collection([$callback(1)]);
                        }
                    }

                    /** @return Collection<Collection<int>> */
                    function boxes(): Collection
                    {
                        $box = box(1);
                        $boxes = Factory::make(fn(int $_): Collection => $box);
                        $box->add("a");

                        return $boxes;
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:45:35 - Type \'a\' should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultInsideAnotherOfAnotherTypeThanTheDeclaredOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    final class Factory {
                        /**
                         * @template R
                         * @param callable(int): R $callback
                         * @return Collection<R>
                         */
                        public static function make(callable $callback): Collection
                        {
                            return new Collection([$callback(1)]);
                        }
                    }

                    /** @return Collection<Collection<int>> */
                    function boxes(): Collection
                    {
                        return Factory::make(fn(int $_): Collection => box("a"));
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:43:32 - The inferred type \'Collection<Collection<\'a\'>>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenToAParameterNamingATemplateInsideItKeepsItsType' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @param T $item
                     * @return Collection<T>
                     */
                    function box(mixed $item): Collection { return new Collection([$item]); }

                    /**
                     * @template T
                     * @param Collection<Collection<T>> $_collections
                     * @return Collection<T>
                     */
                    function flatten(Collection $_collections): Collection { return new Collection([]); }

                    /**
                     * @template T
                     * @param Collection<list<T>> $_lists
                     * @return T
                     */
                    function firstOf(Collection $_lists): mixed { throw new Exception(); }

                    /** @param Collection<int> $_ids */
                    function takesInts(Collection $_ids): void {}

                    /** @param Collection<string> $_names */
                    function takesStrings(Collection $_names): void {}

                    function f(int $id): void
                    {
                        takesStrings(flatten(box(box($id))));
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:50:38 - Argument 1 of takesStrings expects Collection<string>, but Collection<int> provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultPinnedByAnInvariantArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    /**
                     * @template R
                     * @param callable(): Collection<R> $factory
                     * @return Collection<R>
                     */
                    function call(callable $factory): Collection { return $factory(); }

                    /**
                     * @param Collection<Dog> $dogs
                     * @return Collection<Animal>
                     */
                    function animals(Collection $dogs): Collection { return call(fn(): Collection => $dogs); }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultPinnedByAClassString' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /** @return T|null */
                        public function first(): mixed { return $this->items[0] ?? null; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }

                        /**
                         * @template R
                         * @param R $value
                         * @return self<R>
                         */
                        public static function of(mixed $value): self { return new self([$value]); }
                    }

                    class Animal {}
                    final class Dog extends Animal { public function bark(): void {} }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    /**
                     * @template R of object
                     * @param class-string<R> $class
                     * @return Collection<R>
                     */
                    function ofClass(string $class): Collection { throw new Exception($class); }

                    /** @return Collection<Animal> */
                    function animals(): Collection { return ofClass(Dog::class); }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultThatNothingCanConstrainIsNotWidenedPastWhatACallbackTakes' => [
                'code' => '<?php
                    /** @template T */
                    final class Handler {
                        /**
                         * @param T $value
                         * @param Closure(T): void $callback
                         */
                        public function __construct(private readonly mixed $value, private readonly Closure $callback) {}

                        public function run(): void {
                            ($this->callback)($this->value);
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param Closure(R): void $callback
                     * @return Handler<R>
                     */
                    function handler(mixed $value, Closure $callback): Handler {
                        return new Handler($value, $callback);
                    }

                    /** @param Handler<string> $handler */
                    function handle(Handler $handler): void {}

                    /**
                     * @param non-empty-string $value
                     * @param Closure(non-empty-string): void $callback
                     */
                    function handleNonEmpty(string $value, Closure $callback): void {
                        handle(handler($value, $callback));
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultGivenAsTwoDifferentTypes' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(mixed $value): Collection { return new Collection([$value]); }

                    /** @param Collection<Animal> $_c */
                    function takesAnimals(Collection $_c): void {}

                    /** @param Collection<Dog> $_c */
                    function takesDogs(Collection $_c): void {}

                    function f(): void {
                        $c = box(new Dog());
                        takesAnimals($c);
                        takesDogs($c);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:40:35 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanTheTemplateConstraint' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R of Animal
                     * @param R $value
                     * @return Collection<R>
                     */
                    function box(Animal $value): Collection { return new Collection([$value]); }

                    /** @return Collection<object> */
                    function objects(): Collection { return box(new Dog()); }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:32:61 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanTheCallbackAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param callable(R): void $callback
                     * @param R $value
                     * @return Collection<R>
                     */
                    function tap(callable $callback, mixed $value): Collection
                    {
                        $callback($value);

                        return new Collection([$value]);
                    }

                    /** @return Collection<Animal> */
                    function animals(): Collection { return tap(function (Dog $_): void {}, new Dog()); }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:38:61 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultAlsoGivenOutByReference' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    final class Cat extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param-out Collection<R> $out
                     * @return Collection<R>
                     */
                    function box(mixed $value, mixed &$out): Collection
                    {
                        $out = new Collection([$value]);

                        return $out;
                    }

                    $c = box(new Dog(), $same);
                    $c->add(new Cat());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:40:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanTheCallbackAllowsAfterTheValue' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param callable(R): void $callback
                     * @return Collection<R>
                     */
                    function tap(mixed $value, callable $callback): Collection
                    {
                        $callback($value);

                        return new Collection([$value]);
                    }

                    /** @return Collection<object> */
                    function objects(): Collection { return tap(new Dog(), function (Animal $_): void {}); }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:38:61 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanTheCallbackOfAMethodAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    final class Factory {
                        /**
                         * @template R
                         * @param R $value
                         * @param callable(R): void $callback
                         * @return Collection<R>
                         */
                        public function tap(mixed $value, callable $callback): Collection
                        {
                            $callback($value);

                            return new Collection([$value]);
                        }
                    }

                    /** @return Collection<Animal> */
                    function animals(): Collection { return (new Factory())->tap(new Dog(), function (Dog $_): void {}); }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:40:61 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanTheCallbackOfAStaticMethodAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    final class Factory {
                        /**
                         * @template R
                         * @param R $value
                         * @param callable(R): void $callback
                         * @return Collection<R>
                         */
                        public static function tap(mixed $value, callable $callback): Collection
                        {
                            $callback($value);

                            return new Collection([$value]);
                        }
                    }

                    /** @return Collection<Animal> */
                    function animals(): Collection { return Factory::tap(new Dog(), function (Dog $_): void {}); }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:40:61 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanAVariadicCallbackAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param callable(R): void ...$callbacks
                     * @return Collection<R>
                     */
                    function tap(mixed $value, callable ...$callbacks): Collection
                    {
                        foreach ($callbacks as $callback) {
                            $callback($value);
                        }

                        return new Collection([$value]);
                    }

                    /** @return Collection<Animal> */
                    function animals(): Collection
                    {
                        return tap(new Dog(), function (Animal $_): void {}, function (Dog $_): void {});
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:42:32 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWiderThanACallbackThatTakesAUnionAllows' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template T
                     * @template R
                     * @param Collection<T> $_collection
                     * @param R $value
                     * @param callable(T|R): void $callback
                     * @return Collection<R>
                     */
                    function tap(Collection $_collection, mixed $value, callable $callback): Collection
                    {
                        $callback($value);

                        return new Collection([$value]);
                    }

                    /**
                     * @param Collection<int> $ids
                     * @return Collection<Animal>
                     */
                    function animals(Collection $ids): Collection
                    {
                        return tap($ids, new Dog(), function (int|Dog $_): void {});
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:45:32 - The inferred type \'Collection<Dog>\' does not match',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultPinnedByUnpackedCallbacks' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @param callable(R): void ...$callbacks
                     * @return Collection<R>
                     */
                    function tap(mixed $value, callable ...$callbacks): Collection
                    {
                        foreach ($callbacks as $callback) {
                            $callback($value);
                        }

                        return new Collection([$value]);
                    }

                    /** @return Collection<Animal> */
                    function animals(): Collection { return tap(new Dog(), ...[function (Dog $_): void {}]); }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultThatIsAnIntersectionNamingItsTemplateTwice' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    final class Cat extends Animal {}

                    /** @template T */
                    class Collection {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void { $this->items[] = $item; }

                        /**
                         * @template R
                         * @param callable(T): R $callback
                         * @return Collection<R>
                         */
                        public function map(callable $callback): Collection
                        {
                            return new Collection(array_map($callback, $this->items));
                        }
                    }

                    /** @template T */
                    interface HasFirst {
                        /** @return T */
                        public function first(): mixed;
                    }

                    /**
                     * @template R
                     * @param R $_value
                     * @return Collection<R>&HasFirst<R>
                     */
                    function box(mixed $_value): Collection { throw new Exception(); }

                    $c = box(new Dog());
                    $c->add(new Cat());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultThatIsTheObjectOfASelfOut' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    final class Cat extends Animal {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }

                        /**
                         * @template R
                         * @param R $_value
                         * @psalm-self-out self<R>
                         * @return self<R>
                         */
                        public function become(mixed $_value): self { throw new Exception(); }
                    }

                    $box = new Box(1);
                    $same = $box->become(new Dog());
                    $same->set(new Cat());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callResultWithItsTemplateInAnotherTypeArgument' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /**
                     * @template A
                     * @template B
                     */
                    final class Pair {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public function __construct(public mixed $a, public mixed $b) {}

                        /** @param A $a */
                        public function setA(mixed $a): void { $this->a = $a; }

                        /** @param B $b */
                        public function setB(mixed $b): void { $this->b = $b; }
                    }

                    /**
                     * @template R
                     * @param R $value
                     * @return Pair<R, list<R>>
                     */
                    function pair(mixed $value): Pair { return new Pair($value, [$value]); }

                    /** @return Pair<Animal, list<Dog>> */
                    function animals(): Pair { return pair(new Dog()); }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructionWrappingItsOwnResultInALoop' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }

                    /** @param Box<int> $_b */
                    function takesBoxOfInt(Box $_b): void {}

                    /** @param list<int> $xs */
                    function f(array $xs): void {
                        $b = new Box(1);
                        foreach ($xs as $_) {
                            $b = new Box($b);
                        }
                        takesBoxOfInt($b);
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:39',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructionAssignedToStaticPropertyRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    final class C {
                        /** @var SplObjectStorage<H, array<int, string>>|null */
                        private static ?SplObjectStorage $m = null;

                        public static function f(H $h): void {
                            $w = new SplObjectStorage();
                            self::$m = $w;
                            $w[$h] = 5;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:38 - Type 5 should be a subtype of array",
            ],
            'constructionAssignedToADocumentedStaticVariableRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    function f(H $h): void {
                        /** @var SplObjectStorage<H, int>|null */
                        static $st = null;
                        $st = new SplObjectStorage();
                        $st[$h] = "bad";
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:8:35 - Type 'bad' should be a subtype of int",
            ],
            'constructionAssignedToADocumentedGlobalRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    function f(H $h): void {
                        /** @var SplObjectStorage<H, int>|null */
                        global $g;
                        $g = new SplObjectStorage();
                        $g[$h] = "bad";
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:8:34 - Type 'bad' should be a subtype of int",
            ],
            'constructionAssignedThroughAPropertyReferenceRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    final class R {
                        /** @var SplObjectStorage<H, array<int, string>>|null */
                        private ?SplObjectStorage $m = null;

                        public function f(H $h): void {
                            $ref = &$this->m;
                            $ref = new SplObjectStorage();
                            $ref[$h] = 5;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:40 - Type 5 should be a subtype of array",
            ],
            'constructionAssignedToPropertyItemRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var array<string, SplObjectStorage<H, array<int, string>>> */
                        private array $r = [];

                        public function f(H $h, string $e): void {
                            $w = new SplObjectStorage();
                            $this->r[$e] = $w;
                            $w[$h] = 5;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:38 - Type 5 should be a subtype of array",
            ],
            'constructionAssignedToPropertyShapeItemRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var array{a?: SplObjectStorage<H, array<int, string>>} */
                        private array $s = [];

                        public function f(H $h): void {
                            $w = new SplObjectStorage();
                            $this->s["a"] = $w;
                            $w[$h] = 5;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:38 - Type 5 should be a subtype of array",
            ],
            'constructionTakesTheTypeOfAListArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param list<T> $xs */
                        public function addAll(array $xs): void {}

                        /** @return list<T> */
                        public function all(): array {
                            return [];
                        }
                    }

                    /** @param list<string> $s */
                    function takesStrings(array $s): void {}

                    function f(): void {
                        $b = new Box();
                        $b->addAll([1, 2]);
                        takesStrings($b->all());
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:19:38 - Type 1 should be a subtype of string",
            ],
            'constructionPassedInAListArgumentRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    /** @param list<SplObjectStorage<H, int>> $l */
                    function takesList(array $l): void {}

                    function f(H $h): void {
                        $w = new SplObjectStorage();
                        takesList([$w]);
                        $w[$h] = "bad";
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:10:34 - Type 'bad' should be a subtype of int",
            ],
            'constructionAppendedToListPropertyRejectsOtherValues' => [
                'code' => '<?php
                    final class H {}

                    final class D {
                        /** @var list<SplObjectStorage<H, array<int, string>>> */
                        private array $l = [];

                        public function f(H $h): void {
                            $w = new SplObjectStorage();
                            $this->l[] = $w;
                            $w[$h] = 5;
                        }
                    }',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . "somefile.php:11:38 - Type 5 should be a subtype of array",
            ],
            'itemOfAWidenedConstructionReadByForeachIsWhatFlowedIn' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param iterable<T> $items */
                        public function __construct(iterable $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /** @return list<T> */
                        public function all(): array { return []; }
                    }

                    /** @param array<string, int> $counts */
                    function f(array $counts): void {
                        $names = new Bag(array_keys($counts));
                        $names->add(42);
                        foreach ($names->all() as $name) {
                            echo $counts[$name];
                        }
                    }',
                'error_message' => 'PossiblyInvalidArrayOffset - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:19:34 - Cannot access value on variable $counts using a 42|string offset $name, '
                    . 'expecting string',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringParamOfAnObjectWhoseTypeVariableAClassStringPinnedIsChecked' => [
                'code' => '<?php
                    /** @template T of object */
                    final class Ref {
                        /** @param class-string<T> $class */
                        public function __construct(public string $class) {}
                        /** @param class-string<T> $class */
                        public function set(string $class): void {}
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $o */
                        public function __construct(public object $o) {}
                        /** @param class-string<T> $class */
                        public function setClass(string $class): void {}
                    }

                    class Foo {}
                    final class Sub extends Foo {}

                    $r = new Ref(Sub::class);
                    $r->set(Foo::class);',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:29 - Argument 1 of Ref::set expects class-string<Sub>, but parent type Foo::class provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemReadInALoopSeesWhatALaterIterationAdds' => [
                'code' => '<?php
                    /** @template T */
                    final class Bag {
                        /** @param iterable<T> $items */
                        public function __construct(iterable $items) {}

                        /** @param T $item */
                        public function add(mixed $item): void {}

                        /** @return list<T> */
                        public function all(): array { return []; }
                    }

                    function takesString(string $s): void {}

                    /** @param list<string> $names */
                    function f(array $names): void {
                        $bag = new Bag($names);
                        for ($i = 0; $i < 2; $i++) {
                            takesString($bag->all()[0]);
                            $bag->add(42);
                        }
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:20:41 - Argument 1 of takesString expects string, but 42|string provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}

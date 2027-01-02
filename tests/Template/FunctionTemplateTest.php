<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function str_repeat;

use const DIRECTORY_SEPARATOR;

final class FunctionTemplateTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testLiteralOutsideTheDocblockBoundOfATemplateIsADocblockContradiction(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template T of "x"|"y"
                 * @param T $a
                 */
                function run(string $a): void {
                    if ($a === "z") {}
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ['DocblockTypeContradiction', 'DocblockTypeContradiction'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    public function testListIterableCountableAndTraversableChecksNarrowTheBoundOfATemplate(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template T of array
                 * @param T $a
                 */
                function isList(array $a): void {
                    if (array_is_list($a)) {
                        /** @psalm-trace $a */;
                    }
                }

                /**
                 * @template T of iterable|int
                 * @param T $a
                 */
                function isIterable($a): void {
                    if (is_iterable($a)) {
                        /** @psalm-trace $a */;
                    }
                }

                /**
                 * @template T of array|int
                 * @param T $a
                 */
                function isCountable($a): void {
                    if (is_countable($a)) {
                        /** @psalm-trace $a */;
                    }
                }

                /**
                 * @template T
                 * @param T $t
                 */
                function isCountableUnbounded($t): void {
                    if (is_countable($t)) {
                        /** @psalm-trace $t */;
                    }
                }

                /**
                 * @template T
                 * @param T $t
                 */
                function isTraversable($t): void {
                    if ($t instanceof Traversable) {
                        /** @psalm-trace $t */;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                '$a: T:fn-islist as list<mixed>',
                '$a: T:fn-isiterable as iterable<mixed, mixed>',
                '$a: T:fn-iscountable as array<array-key, mixed>',
                '$t: T:fn-iscountableunbounded as Countable|array<array-key, mixed>',
                '$t: T:fn-istraversable as Traversable',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testTemplateOfAStringBoundTakesTheClassesOfTheGetClassOfAUnionApart(): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {}
                final class B {}

                /**
                 * @template T of string
                 * @param T $x
                 * @return T
                 */
                function id(string $x): string {
                    return $x;
                }

                /** @var A|B $o */
                $o = new A();
                $s = id(get_class($o));',
        );

        $context = new Context();
        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, $context));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
        self::assertSame('class-string<A>|class-string<B>', $context->vars_in_scope['$s']->getId());
    }

    public function testUnconstrainedTemplateKeepsTheGetClassOfAUnionForTheNarrowingOfItsObject(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class A {}
                final class B {}

                function takesA(A $a): A {
                    return $a;
                }

                /**
                 * @template T
                 * @param T $x
                 * @return T
                 */
                function identity(mixed $x): mixed {
                    return $x;
                }

                function f(A|B $o): ?A {
                    $k = identity(get_class($o));

                    switch ($k) {
                        case A::class:
                            return takesA($o);
                    }

                    return null;
                }',
        );

        $this->withErrorsThrown(fn() => $this->analyzeFile($file_path, new Context()));

        self::assertSame([], IssueBuffer::getIssuesDataForFile($file_path));
    }

    public function testUnionOfGenericObjectsWithValuesOutsideTheBoundReportsOnlyTheValues(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                interface Foo {}
                interface Bar {}

                /**
                 * @template TKey
                 * @template TValue
                 */
                interface Arrayable {}

                /**
                 * @template TKey
                 * @template TValue
                 * @extends Arrayable<TKey, TValue>
                 * @extends IteratorAggregate<TKey, TValue>
                 */
                interface Coll extends Arrayable, IteratorAggregate {}

                /**
                 * @template TKey
                 * @template TValue of object
                 * @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items
                 */
                function objects($items): void {}

                /**
                 * @template TKey
                 * @template TValue of Foo
                 * @param Arrayable<TKey, class-string<TValue>>|iterable<TKey, class-string<TValue>> $items
                 */
                function classes($items): void {}

                /**
                 * @param Coll<int, string>|Coll<array-key, string> $strings
                 * @param Coll<int, class-string<Bar>>|Coll<array-key, class-string<Bar>> $classes
                 */
                function test(Coll $strings, Coll $classes): void {
                    objects($strings);
                    classes($classes);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Argument 1 of objects expects Arrayable<mixed, object>|iterable<mixed, object>, but '
                    . 'Coll<array-key, string>|Coll<int, string> provided',
                'Argument 1 of classes expects Arrayable<mixed, class-string<Foo>>|iterable<mixed, class-string<Foo>>, '
                    . 'but Coll<array-key, class-string<Bar>>|Coll<int, class-string<Bar>> provided',
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testChainedOffsetAccessReportsTheOffsetTheTypeHasNothingAt(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @return array{a: array{b: int}}["zzz"]["b"] */
                function f() {
                    return 1;
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            ["array{a: array{b: int}} has no offset 'zzz'"],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'listIterableCountableAndTraversableChecksNarrowTheBoundOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T
                     */
                    function f(array $a): array {
                        if (array_is_list($a)) {
                            return $a;
                        }

                        return $a;
                    }

                    /**
                     * @template T of iterable|int
                     * @param T $a
                     * @return T
                     */
                    function g($a) {
                        if (is_iterable($a)) {
                            return $a;
                        }

                        return $a;
                    }

                    /**
                     * @template T of array|int
                     * @param T $a
                     * @return T
                     */
                    function h($a) {
                        if (is_countable($a)) {
                            return $a;
                        }

                        return $a;
                    }

                    /**
                     * @template U of array
                     * @template T of U
                     * @param T $a
                     * @return U
                     */
                    function ofATemplate(array $a): array {
                        if (array_is_list($a)) {
                            return $a;
                        }

                        return $a;
                    }

                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function countable($t) {
                        if (is_countable($t)) {
                            echo count($t);
                            return $t;
                        }

                        return $t;
                    }

                    /**
                     * @template T
                     * @param T $a
                     * @param T|string $u
                     * @return T
                     */
                    function k($a, $u) {
                        if ($a instanceof Traversable) {
                            return $a;
                        }

                        if (is_iterable($u)) {
                            return $u;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'iteratorCheckInsideACountableCheckOfAnIterableOfATemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param iterable<T> $iterable
                     * @return ($iterable is non-empty-array ? false : bool)
                     */
                    function is_empty(iterable $iterable): bool {
                        if (is_array($iterable)) {
                            return [] === $iterable;
                        }

                        if (is_countable($iterable)) {
                            if ($iterable instanceof Iterator) {
                                return !$iterable->valid();
                            }

                            return 0 === count($iterable);
                        }

                        return true;
                    }

                    /**
                     * @template V
                     * @template T of iterable<V>
                     * @param T $iterable
                     * @return T|null
                     */
                    function countableIterator(iterable $iterable): ?iterable {
                        if (is_countable($iterable) && $iterable instanceof Iterator) {
                            return $iterable;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedChecksOfATemplateLeaveTheOtherBranchNarrowedThroughItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array|int
                     * @param T $a
                     */
                    function countable($a): int {
                        if (!is_countable($a)) {
                            return 0;
                        }

                        return count($a);
                    }

                    /**
                     * @template T of list<int>|int
                     * @param T $a
                     * @return list<int>
                     */
                    function aList($a): array {
                        if (is_int($a)) {
                            return [$a];
                        }

                        if (!array_is_list($a)) {
                            return [];
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'isFloatKeepsTheTemplateOfAUnionBound' => [
                'code' => '<?php
                    function takesFloat(float $_f): void {}

                    /**
                     * @template T of int|float
                     * @param T $i
                     * @return T
                     */
                    function ofIntOrFloat($i) {
                        if (is_float($i)) {
                            takesFloat($i);

                            return $i;
                        }

                        return $i;
                    }

                    /**
                     * @template T of scalar
                     * @param T $i
                     * @return T
                     */
                    function ofScalar($i) {
                        if (is_float($i)) {
                            takesFloat($i);

                            return $i;
                        }

                        return $i;
                    }

                    /**
                     * @template T of numeric
                     * @param T $i
                     * @return T
                     */
                    function ofNumeric($i) {
                        if (is_float($i)) {
                            takesFloat($i);

                            return $i;
                        }

                        return $i;
                    }

                    /**
                     * @template T of 1.5|string
                     * @param T $i
                     * @return T
                     */
                    function ofALiteralFloat($i) {
                        if (is_float($i)) {
                            takesFloat($i);

                            return $i;
                        }

                        return $i;
                    }

                    /**
                     * @template U of float
                     * @template T of U|string
                     * @param T $i
                     * @return T
                     */
                    function ofATemplate($i) {
                        if (is_float($i)) {
                            takesFloat($i);

                            return $i;
                        }

                        throw new Exception();
                    }',
            ],
            'genericObjectForAUnionOfAGenericAndItsBareTemplateBindsTheGeneric' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $val */
                        public function __construct(public $val) {}
                    }

                    /** @template T */
                    class Holder {
                        /** @param T $val */
                        public function __construct(public $val) {}
                    }

                    /** @extends Holder<string> */
                    final class StringHolder extends Holder {}

                    /**
                     * @template TFinal
                     * @param Box<TFinal>|TFinal $v
                     * @return TFinal
                     */
                    function unbox($v) {
                        throw new Exception();
                    }

                    /**
                     * @template TFinal
                     * @param Holder<TFinal>|TFinal $v
                     * @return TFinal
                     */
                    function unhold($v) {
                        throw new Exception();
                    }

                    /** @template T */
                    interface Wrap {}

                    /**
                     * @template T
                     * @implements Wrap<T>
                     */
                    final class IntWrap implements Wrap {}

                    /**
                     * @template TFinal
                     * @param Wrap<TFinal>|TFinal $v
                     * @return TFinal
                     */
                    function unwrap($v) {
                        throw new Exception();
                    }

                    /**
                     * @param Box<int> $box
                     * @param Box<int>|int $boxOrInt
                     * @param IntWrap<int> $wrapped
                     */
                    function f(Box $box, StringHolder $holder, float $plain, Box|int $boxOrInt, IntWrap $wrapped): void {
                        $boxed = unbox($box);
                        $held = unhold($holder);
                        $bare = unbox($plain);
                        $other = unhold($box);
                        $either = unbox($boxOrInt);
                        $unwrapped = unwrap($wrapped);
                        /** @psalm-check-type-exact $boxed = int */;
                        /** @psalm-check-type-exact $held = string */;
                        /** @psalm-check-type-exact $bare = float */;
                        /** @psalm-check-type-exact $other = Box<int> */;
                        /** @psalm-check-type-exact $either = int */;
                        /** @psalm-check-type-exact $unwrapped = int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetOfATemplateBoundedByIntIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T|string $s
                     */
                    function boundInt($s): string {
                        $c = $s[0] ?? "x";
                        /** @psalm-check-type-exact $c = string */;

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByIntOrFloatIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|array<string, string> $s
                     */
                    function boundNumber($s): string {
                        $c = $s["k"] ?? "x";
                        /** @psalm-check-type-exact $c = string */;

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByIntOrStringIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param T $s
                     */
                    function boundIntOrString($s): string {
                        $c = $s[0] ?? "x";
                        /** @psalm-check-type-exact $c = string */;

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByArrayKeyInIssetIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param T $s
                     */
                    function boundArrayKeyInIsset($s): string {
                        if (isset($s[0])) {
                            $c = $s[0];
                            /** @psalm-check-type-exact $c = string */;

                            return $c;
                        }

                        return "x";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByIntOrFloatInIssetIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|string $s
                     */
                    function boundNumberInIsset($s): string {
                        if (isset($s[0])) {
                            $c = $s[0];
                            /** @psalm-check-type-exact $c = string */;

                            return $c;
                        }

                        return "x";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByAnArrayIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, bool>
                     * @param T|string $s
                     */
                    function boundArray($s): void {
                        $c = $s[0] ?? "x";
                        /** @psalm-check-type-exact $c = bool|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByArrayAccessInIssetIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayAccess<int, float>
                     * @param T|string $s
                     */
                    function boundArrayAccess($s): void {
                        if (isset($s[0])) {
                            $c = $s[0];
                            /** @psalm-check-type-exact $c = float|null|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByScalarIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of scalar
                     * @param T $s
                     */
                    function boundScalar($s): string {
                        $c = $s[0] ?? "x";
                        /** @psalm-check-type-exact $c = string */;

                        return $c;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByAnotherTemplateIsTypedLikeItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @template U of T
                     * @param U|array<int, bool> $s
                     */
                    function boundTemplate($s): void {
                        $c = $s[0] ?? null;
                        /** @psalm-check-type-exact $c = bool|null|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericObjectAGenericAtomOfTheUnionDoesNotTakeBindsTheBareTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $val */
                        public function __construct(public $val) {}
                    }

                    /**
                     * @template TFinal
                     * @param Box<array<TFinal>>|TFinal $v
                     * @return TFinal
                     */
                    function unboxArr($v) {
                        throw new Exception();
                    }

                    /** @param Box<int> $boxInt */
                    function f(Box $boxInt): Box {
                        return unboxArr($boxInt);
                    }

                    /** @var Box<int> $box_int */
                    $box_int = new Box(1);
                    $a = unboxArr($box_int);',
                'assertions' => [
                    '$a===' => 'Box<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericObjectForAClassTemplateBoundByAGenericAndItsBareTemplateBindsTheGeneric' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $val */
                        public function __construct(private $val) {}

                        /** @return T */
                        public function unbox() {
                            return $this->val;
                        }
                    }

                    /**
                     * @template TFinal
                     * @template T as Box<TFinal>|TFinal
                     */
                    final class Unboxer {
                        /** @param T $boxOrVal */
                        public function __construct(public $boxOrVal) {}

                        /** @return TFinal */
                        public function unboxed() {
                            throw new Exception();
                        }
                    }

                    $boxed = (new Unboxer(new Box(0)))->unboxed();
                    $plain = (new Unboxer(0))->unboxed();',
                'assertions' => [
                    '$boxed===' => '0',
                    '$plain===' => '0',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateIntersectedWithAClassIsNotNullAfterANullCheck' => [
                'code' => '<?php
                    final class C {
                        public function c(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template V of C|null
                     * @param V&C $value
                     */
                    function f(mixed $value): int {
                        if ($value === null) {
                            echo "never";
                        }

                        return $value->c();
                    }',
                'assertions' => [],
                'ignored_issues' => ['DocblockTypeContradiction'],
                'php_version' => '8.0',
            ],
            'templateIntersectedWithAClassIsNotNullOrFalse' => [
                'code' => '<?php
                    final class C {
                        public function c(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template V of C|null
                     * @param V&C $value
                     */
                    function ofNullable(mixed $value): int {
                        return $value->c();
                    }

                    /**
                     * @template V of C|false
                     * @param V&C $value
                     */
                    function ofFalsable(mixed $value): int {
                        return $value->c();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundByNullableClassAndIntersectedWithItIsNotNullInANullsafeChain' => [
                'code' => '<?php
                    final class C {
                        public function c(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template V of C|null
                     */
                    final class Box {
                        /**
                         * @param V&C $v
                         */
                        public function __construct(private mixed $v) {}

                        /**
                         * @return V&C
                         */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    /**
                     * @template V of C|null
                     * @param Box<V>|null $box
                     */
                    function chain(?Box $box): ?int {
                        return $box?->get()->c();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesIntersectedWithEachOtherCanStillBeNull' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T of I|null
                     * @template U of I|null
                     * @param T&U $value
                     */
                    function f(mixed $value): mixed {
                        if ($value === null) {
                            echo "null";
                        }

                        if (!isset($value)) {
                            echo "unset";
                        }

                        return $value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateWithANullableBoundIntersectedWithAnUnboundedOneCanStillBeNull' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T of I|null
                     * @template U
                     * @param T&U $value
                     */
                    function f(mixed $value): mixed {
                        if ($value === null) {
                            echo "null";
                        }

                        return $value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateWithAFalsableBoundIntersectedWithAnUnboundedOneCanStillBeFalse' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T of I|false
                     * @template U
                     * @param T&U $value
                     */
                    function f(mixed $value): mixed {
                        if ($value === false) {
                            echo "false";
                        }

                        return $value ?: "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplatesIntersectedWithEachOtherCanStillBeNullOrFalse' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T
                     * @template U
                     * @param T&U $value
                     */
                    function f(mixed $value): mixed {
                        if ($value === null) {
                            echo "null";
                        }

                        if ($value === false) {
                            echo "false";
                        }

                        return $value ?? "default";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatesIntersectedWithEachOtherCanStillBeFalse' => [
                'code' => '<?php
                    interface I {}

                    /**
                     * @template T of I|false
                     * @template U of I|false
                     * @param T&U $value
                     */
                    function f(mixed $value): void {
                        if ($value === false) {
                            echo "false";
                        }

                        if (!$value) {
                            echo "falsy";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfATruthyMixedKeepsTheOtherTypesOfItsUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T|null
                     */
                    function orNull(mixed $value): mixed {
                        return rand(0, 1) ? $value : null;
                    }

                    /**
                     * @template T
                     * @param array{v: T} $values
                     * @return T|false
                     */
                    function orFalse(array $values): mixed {
                        return rand(0, 1) ? $values["v"] : false;
                    }

                    /**
                     * @template T of array
                     * @param T $values
                     * @return T["v"]|null
                     */
                    function offsetOrNull(array $values): mixed {
                        return rand(0, 1) ? $values["v"] : null;
                    }

                    /** @param array{v: non-empty-mixed} $values */
                    function f(mixed $mixed, array $values): void {
                        if (!$mixed) {
                            return;
                        }

                        $_null = orNull($mixed);
                        /** @psalm-check-type-exact $_null = non-empty-mixed|null */

                        $_false = orFalse(["v" => $mixed]);
                        /** @psalm-check-type-exact $_false = false|non-empty-mixed */

                        $_offset = offsetOrNull($values);
                        /** @psalm-check-type-exact $_offset = non-empty-mixed|null */

                        if ($_null === null) {
                            echo "null";
                        }
                    }

                    function g(mixed $mixed): void {
                        $_mixed = orNull($mixed);
                        /** @psalm-check-type-exact $_mixed = mixed */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'closureGivenToAConstructorAfterTheArgumentBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Events {
                        /**
                         * @param T $value
                         * @param Closure(T): void $listener
                         */
                        public function __construct(public mixed $value, Closure $listener) {
                            $listener($value);
                        }
                    }

                    new Events("a", function ($value): void {
                        /** @psalm-check-type-exact $value = "a" */;
                        echo strlen($value);
                    });',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'closureGivenToAConstructorAfterAListBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /**
                         * @param list<T> $values
                         * @param Closure(T): void $map
                         */
                        public function __construct(public array $values, Closure $map) {
                            foreach ($values as $value) {
                                $map($value);
                            }
                        }
                    }

                    new Coll([1, 2], function ($v): void {
                        /** @psalm-check-type-exact $v = 1|2 */;
                    });

                    /** @param list<int> $list */
                    function f(array $list): void {
                        new Coll($list, function ($v): void {
                            /** @psalm-check-type-exact $v = int */;
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'closureGivenToAnInheritedConstructorAfterTheArgumentBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Events {
                        /**
                         * @param T $value
                         * @param Closure(T): void $listener
                         */
                        public function __construct(public mixed $value, Closure $listener) {
                            $listener($value);
                        }
                    }

                    /**
                     * @template T
                     * @extends Events<T>
                     */
                    final class SubEvents extends Events {}

                    /** @extends Events<int> */
                    final class IntEvents extends Events {}

                    new SubEvents("a", function ($value): void {
                        /** @psalm-check-type-exact $value = "a" */;
                    });

                    new IntEvents(1, function ($value): void {
                        /** @psalm-check-type-exact $value = int */;
                    });',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'closureGivenToAnInheritedConstructorWhoseClassTemplateIsFixedByATemplateOfTheSubclass' => [
                'code' => '<?php
                    /** @template T */
                    class Events {
                        /**
                         * @param T $value
                         * @param Closure(T): void $listener
                         */
                        public function __construct(public mixed $value, Closure $listener) {
                            $listener($value);
                        }
                    }

                    /**
                     * @template X
                     * @extends Events<list<X>>
                     */
                    final class ListEvents extends Events {}

                    /**
                     * @template X
                     * @extends Events<array<string, X>>
                     */
                    final class MapEvents extends Events {}

                    new ListEvents([1, 2], function ($value): void {
                        /** @psalm-check-type-exact $value = mixed */;
                    });

                    new ListEvents([1, 2], function (array $value): void {});

                    /** @param list<int> $list */
                    function f(array $list): void {
                        new ListEvents($list, function ($value): void {
                            /** @psalm-check-type-exact $value = mixed */;
                        });
                    }

                    new MapEvents(["a" => 1], function ($value): void {
                        /** @psalm-check-type-exact $value = mixed */;
                    });',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'closureGivenToAConstructorAfterTwoArgumentsBindingTheirClassTemplates' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    final class Pair {
                        /**
                         * @param TKey $key
                         * @param TValue $value
                         * @param Closure(TKey, TValue): void $listener
                         */
                        public function __construct(
                            public mixed $key,
                            public mixed $value,
                            Closure $listener,
                        ) {
                            $listener($key, $value);
                        }
                    }

                    new Pair("a", 1, function ($key, $value): void {
                        /** @psalm-check-type-exact $key = "a" */;
                        /** @psalm-check-type-exact $value = 1 */;
                        echo strlen($key) + $value;
                    });',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'closureBeforeTheArgumentBindingItsParamTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $c
                     * @param list<T> $a
                     * @return list<U>
                     */
                    function map(callable $c, array $a): array {
                        return array_map($c, $a);
                    }

                    /** @var list<array{a: string, b: int}> $input */
                    $input = [];

                    $names = map(fn($in) => $in["a"], $input);
                    $named = map(a: $input, c: fn($in) => $in["b"]);',
                'assertions' => [
                    '$names===' => 'list<string>',
                    '$named===' => 'list<int>',
                ],
            ],
            'closuresBeforeTheArgumentsBindingTheirParamTemplatesInAChain' => [
                'code' => '<?php
                    /**
                     * @template T1
                     * @template T2
                     * @template T3
                     * @param Closure(T2):T3 $c2
                     * @param Closure(T1):T2 $c1
                     * @param list<T1> $a
                     * @return list<T3>
                     */
                    function maptwice(Closure $c2, Closure $c1, array $a): array {
                        $res = [];
                        foreach ($a as $v) {
                            $res[] = $c2($c1($v));
                        }
                        return $res;
                    }

                    /** @var list<array{a: string, b: int}> $input */
                    $input = [];

                    $result = maptwice(
                        fn($in) => $in + 3,
                        fn($in) => $in["b"],
                        $input,
                    );',
                'assertions' => [
                    '$result===' => 'list<int>',
                ],
            ],
            'closureBeforeTheArgumentBindingTheMethodTemplateOfItsParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Example {
                        /**
                         * @template TOther
                         * @param callable(T|TOther, T|TOther):int $comparator
                         * @param Example<TOther> $other
                         * @return Example<T>
                         */
                        function intersectUsing(callable $comparator, Example $other): Example;
                    }

                    /**
                     * @param Example<array{name: string, value: int}> $first
                     * @param Example<array{name: string, value: int}> $second
                     */
                    function foo(Example $first, Example $second): void {
                        $first->intersectUsing(
                            function (array $a, array $b): int {
                                /** @psalm-check-type-exact $a = array{name: string, value: int} */
                                return strcmp($a["name"], $b["name"]);
                            },
                            $second,
                        );
                    }',
            ],
            'closureGivenToAConstructorBeforeTheArgumentBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param list<T> $items
                         */
                        public function __construct(callable $callback, array $items) {
                            foreach ($items as $item) {
                                $callback($item);
                            }
                        }
                    }

                    new Each(function ($x): void { echo strlen($x); }, ["a"]);
                    new Each(callback: function ($x): void { echo strlen($x); }, items: ["a"]);
                    new Each(items: ["a"], callback: function ($x): void { echo strlen($x); });
                    new Each(fn($x) => print(strlen($x)), ["a"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAnInheritedConstructorBeforeTheArgumentBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param list<T> $items
                         */
                        public function __construct(callable $callback, array $items) {
                            foreach ($items as $item) {
                                $callback($item);
                            }
                        }
                    }

                    /**
                     * @template U
                     * @extends Each<U>
                     */
                    final class Child extends Each {}

                    /** @extends Each<int> */
                    final class OfInts extends Each {
                        /** @param list<int> $ints */
                        public function __construct(array $ints) {
                            parent::__construct(function ($x): void { echo $x + 1; }, $ints);
                        }
                    }

                    /**
                     * @template V
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Root {
                        /**
                         * @param callable(V): void $callback
                         * @param V $item
                         */
                        public function __construct(callable $callback, $item) {
                            $callback($item);
                        }

                        public static function make(): static {
                            return new static(function ($x): void { echo strlen($x); }, "a");
                        }
                    }

                    new Child(function ($x): void { echo strlen($x); }, ["a"]);
                    new /** @extends Each<string> */ class(function ($x): void { echo strlen($x); }, ["a"])
                        extends Each {};',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureGivenToAConstructorBeforeAnArgumentOfATypeTheClassFixes' => [
                'code' => '<?php
                    /** @template T */
                    class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param list<T> $items
                         */
                        public function __construct(callable $callback, array $items) {
                            foreach ($items as $item) {
                                $callback($item);
                            }
                        }
                    }

                    /** @extends Each<int|string> */
                    final class OfKeys extends Each {}

                    new OfKeys(
                        function ($x): void {
                            /** @psalm-check-type-exact $x = int|string */
                            echo $x;
                        },
                        ["a"],
                    );',
            ],
            'closureGivenToAConstructorBeforeAnArgumentThatBindsNothing' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param list<T> $items
                         */
                        public function __construct(callable $callback, array $items) {
                            foreach ($items as $item) {
                                $callback($item);
                            }
                        }
                    }

                    new Each(
                        function ($x): void {
                            /** @psalm-check-type-exact $x = int|string */
                            echo $x;
                        },
                        [],
                    );',
            ],
            'closureGivenToAConstructorBeforeAnAssigningArgumentIsAnalysedFirst' => [
                'code' => '<?php
                    /** @template T */
                    final class Lazy {
                        /**
                         * @param callable(T): void $callback
                         * @param T $item
                         */
                        public function __construct(callable $callback, $item) {
                            $callback($item);
                        }
                    }

                    $x = "a";
                    new Lazy(
                        function (int $i) use ($x): void {
                            /** @psalm-check-type-exact $x = "a" */
                            echo $x . $i;
                        },
                        $x = 1,
                    );',
            ],
            'closureGivenToAConstructorTakesTheOtherValuesTheObjectGivesIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Handler {
                        /**
                         * @param Closure(T, T): void $callback
                         * @param T $last
                         */
                        public function __construct(private Closure $callback, private mixed $last) {}

                        /** @param T $item */
                        public function handle(mixed $item): void {
                            ($this->callback)($item, $this->last);
                            $this->last = $item;
                        }
                    }

                    $typed = new Handler(function (int $i, int $_): void { echo $i; }, 1);
                    $typed->handle(2);

                    $variadic = new Handler(function (int ...$i): void { echo count($i); }, 1);
                    $variadic->handle(2);

                    $half_typed = new Handler(function (int $i, $_): void { echo $i; }, 1);
                    $half_typed->handle(2);

                    $untyped = new Handler(
                        function ($i, $_): void {
                            /** @psalm-check-type-exact $i = mixed */
                            echo 1;
                        },
                        1,
                    );
                    $untyped->handle(2);',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.1',
            ],
            'closureGivenToAConstructorWithATemplateTheObjectWidensAndAnotherItKeeps' => [
                'code' => '<?php
                    /**
                     * @template TOpen
                     * @template TSettled
                     */
                    class Handler {
                        /**
                         * @param Closure(TOpen, TSettled): void $callback
                         * @param TOpen $open
                         * @param TSettled $settled
                         */
                        public function __construct(
                            private Closure $callback,
                            private mixed $open,
                            private mixed $settled,
                        ) {}

                        /** @param TOpen $open */
                        public function set(mixed $open): void {
                            ($this->callback)($open, $this->settled);
                            $this->open = $open;
                        }
                    }

                    /**
                     * @template T
                     * @extends Handler<T, string>
                     */
                    final class StringHandler extends Handler {}

                    $handler = new Handler(function ($_open, $_settled): void { echo 1; }, 1, "a");
                    $handler->set(2);

                    $string_handler = new StringHandler(function ($_open, $_settled): void { echo 1; }, 1, "a");
                    $string_handler->set(2);',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.1',
            ],
            'closureGivenToAStaticMethodOfAGenericClassBeforeTheArgumentBindingItsParamTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @template U
                         * @param callable(U): void $callback
                         * @param U $value
                         */
                        public static function with(callable $callback, $value): void {
                            $callback($value);
                        }
                    }

                    Collection::with(function ($x): void { echo strlen($x); }, "a");',
            ],
            'closureBeforeSeveralArgumentsBindingItsParamTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $callback
                     * @param T $first
                     * @param T $second
                     */
                    function both(callable $callback, $first, $second): void {
                        $callback($first);
                        $callback($second);
                    }

                    both(function ($x): void { echo $x; }, 1, "a");',
            ],
            'closureReturningTheTemplateOfItsParamGivenToAConstructorIsNotTypedByTheLaterArgument' => [
                'code' => '<?php
                    /**
                     * @template TCarry
                     * @template TItem
                     */
                    final class Fold {
                        /**
                         * @param callable(TCarry, TItem): TCarry $f
                         * @param TCarry $init
                         * @param list<TItem> $items
                         */
                        public function __construct(callable $f, $init, array $items) {
                            foreach ($items as $item) {
                                $init = $f($init, $item);
                            }
                        }
                    }

                    new Fold(fn($carry, int $i) => $carry === null ? $i : $i + 1, null, [1, 2]);',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureGivenToAConstructorOfATrait' => [
                'code' => '<?php
                    /** @template T */
                    trait Init {
                        /**
                         * @param callable(T): void $callback
                         * @param T $item
                         */
                        public function __construct(callable $callback, $item) {
                            $callback($item);
                        }
                    }

                    /** @template U */
                    final class Task {
                        /** @use Init<U> */
                        use Init;
                    }

                    new Task(function ($x): void { echo strlen($x); }, "a");',
            ],
            'closureReturningTheTemplateOfItsParamKeepsItWidenedByTheLaterArgument' => [
                'code' => '<?php
                    /**
                     * @template TItem
                     * @template TCarry
                     * @param list<TItem> $items
                     * @param Closure(TCarry, TItem): TCarry $f
                     * @param TCarry $init
                     * @return TCarry
                     */
                    function reduce(array $items, Closure $f, $init) {
                        return $init;
                    }

                    $last = reduce([1, 2], fn($carry, $i) => $i, null);',
                'assertions' => [
                    '$last===' => '1|2|null',
                ],
            ],
            'closureWithACarryOfTheInitialValueOrItsReturnIsNotTypedByTheInitialValue' => [
                'code' => '<?php
                    /**
                     * @template TItem
                     * @template TInitial
                     * @template TReturn
                     * @param list<TItem> $items
                     * @param Closure(TInitial|TReturn, TItem): TReturn $f
                     * @param TInitial $init
                     * @return TReturn
                     */
                    function reduce(array $items, Closure $f, $init) {
                        throw new RuntimeException();
                    }

                    $last = reduce([1, 2], fn($carry, $i) => [$carry], []);',
                'assertions' => [
                    '$last===' => 'list{mixed}',
                ],
            ],
            'carryStartingAtALiteralIsWidenedForATypedClosure' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $int = iterate(0, fn(int $x): int => $x + 1);
                    $bool = iterate(false, fn(bool $x): bool => !$x);
                    $null = iterate(null, fn(?int $x): int => ($x ?? 0) + 1);
                    $shape = iterate(["n" => 0], fn(array $x): array => ["n" => $x["n"] + 1]);
                    $pair = iterate([0, 1], fn(array $x): array => [$x[1], $x[0] + $x[1]]);
                    $named = iterate(f: fn(int $x): int => $x + 1, init: 0);',
                'assertions' => [
                    '$int===' => 'int',
                    '$bool===' => 'bool',
                    '$null===' => 'int|null',
                    '$shape===' => 'array{n: int}',
                    '$pair===' => 'list{int, int}',
                    '$named===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtALiteralIsWidenedForAnUntypedClosure' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $int = iterate(0, fn($x) => $x + 1);
                    $returned = iterate(0, fn($x): string => "a" . (string) $x);',
                'assertions' => [
                    '$int===' => 'int',
                    '$returned===' => '0|non-falsy-string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtALiteralIsWidenedInMethods' => [
                'code' => '<?php
                    final class Fold {
                        /**
                         * @template T
                         * @param T $init
                         * @param Closure(T): T $f
                         * @return T
                         */
                        public function run(mixed $init, Closure $f): mixed {
                            return $f($init);
                        }

                        /**
                         * @template T
                         * @param T $init
                         * @param Closure(T): T $f
                         * @return T
                         */
                        public static function make(mixed $init, Closure $f): mixed {
                            return $f($init);
                        }
                    }

                    $method = (new Fold())->run(0, fn(int $x): int => $x + 1);
                    $static = Fold::make(0, fn(int $x): int => $x + 1);',
                'assertions' => [
                    '$method===' => 'int',
                    '$static===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtALiteralIsWidenedInAConstructor' => [
                'code' => '<?php
                    /** @template T */
                    final class Fold {
                        /**
                         * @param T $value
                         * @param callable(T): T $f
                         */
                        public function __construct(public mixed $value, callable $f) {
                            $this->value = $f($value);
                        }
                    }

                    $value = (new Fold(1, fn(int $x): int => $x + 1))->value;',
                'assertions' => [
                    '$value===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryOfATypedClosureBeforeTheLiteralItStartsAt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): T $f
                     * @param T $init
                     * @return T
                     */
                    function iterate(callable $f, mixed $init): mixed {
                        return $f($init);
                    }

                    $int = iterate(fn(int $x): int => $x + 1, 0);',
                'assertions' => [
                    '$int===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtAnEmptyArrayHoldsWhatTheClosureAdds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $array = iterate([], fn(array $x): array => [...$x, 1]);
                    $grouped = iterate(["ok" => [], "n" => 0], function (array $x): array {
                        $x["ok"][] = "a";
                        $x["n"]++;

                        return $x;
                    });',
                'assertions' => [
                    '$array===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryOfAReduceStartingAtAnEmptyStringIsWidened' => [
                'code' => '<?php
                    /**
                     * @template TItem
                     * @template TCarry
                     * @param array<TItem> $items
                     * @param TCarry $init
                     * @param callable(TCarry, TItem): TCarry $f
                     * @return TCarry
                     */
                    function reduce(array $items, mixed $init, callable $f): mixed {
                        foreach ($items as $item) {
                            $init = $f($init, $item);
                        }

                        return $init;
                    }

                    $typed = reduce(["a"], "", fn(string $carry, string $item): string => $carry . strtoupper($item));
                    $untyped = reduce(["a"], "", fn($carry, $item) => $carry . strtoupper($item));',
                'assertions' => [
                    '$typed===' => 'string',
                    '$untyped===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryIsWidenedNoFurtherThanTheBoundOfItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of positive-int
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function grow(int $init, callable $f): int {
                        return $f($init);
                    }

                    /**
                     * @template T of "asc"|"desc"
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function turn(string $init, callable $f): string {
                        return $f($init);
                    }

                    $grown = grow(1, fn($x) => $x + 1);
                    $turned = turn("asc", fn($x) => $x === "asc" ? "desc" : "asc");',
                'assertions' => [
                    '$turned===' => "'asc'|'desc'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryTakesTheParentClassTheClosureReturns' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $animal = iterate(new Dog(), fn(Animal $x): Animal => $x instanceof Dog ? new Animal() : $x);',
                'assertions' => [
                    '$animal===' => 'Animal',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtNullHoldsWhatAnUntypedClosureReturns' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $last = iterate(null, fn($x) => $x === null ? 1 : 2);',
                'assertions' => [
                    '$last===' => '1|2|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryKeepsTheTypeArgumentsOfAnObjectForAClosureReturningItsClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    /** @param ArrayObject<int, string> $strings */
                    function same(ArrayObject $strings): string {
                        return iterate($strings, fn(ArrayObject $x): ArrayObject => $x)[0] ?? "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryBoundByAnotherTemplateKeepsItsInitialValue' => [
                'code' => '<?php
                    /**
                     * @template U
                     * @template T of U
                     * @param U $_values
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function pick(mixed $_values, mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $picked = pick(1, 1, fn(int $x): int => $x);',
                'assertions' => [
                    '$picked===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryOfTheClassTemplateOfTheReceiverIsWhatTheReceiverHolds' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @param callable(T): T $f */
                        public function transform(callable $f): void {
                            $this->value = $f($this->value);
                        }
                    }

                    /**
                     * @param "a"|"b" $x
                     * @return "a"|"b"
                     */
                    function turn(string $x): string {
                        return $x === "a" ? "b" : "a";
                    }

                    /** @param Box<"a"|"b"> $box */
                    function turnBox(Box $box): void {
                        $box->transform(fn(string $x): string => turn($x));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryAClosureGivesBackKeepsItsLiterals' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    /**
                     * @param "asc"|"desc" $x
                     * @return "asc"|"desc"
                     */
                    function turn(string $x): string {
                        return $x === "asc" ? "desc" : "asc";
                    }

                    /** @param "asc"|"desc" $direction */
                    function untyped(string $direction): string {
                        return iterate($direction, fn($x) => turn($x));
                    }

                    /** @param "asc"|"desc" $direction */
                    function typed(string $direction): string {
                        return iterate($direction, fn(string $x): string => turn($x));
                    }

                    $turned = iterate("asc", fn(string $x): string => turn($x));',
                'assertions' => [
                    '$turned===' => "'asc'|'desc'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryIsWhatTheClosureReturnsRatherThanWhatItDeclares' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {
                        public function bark(): self {
                            return $this;
                        }
                    }

                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    /**
                     * @param positive-int $x
                     * @return positive-int
                     */
                    function increment(int $x): int {
                        return $x + 1;
                    }

                    /** @param positive-int $int */
                    function incrementOnce(int $int): int {
                        return iterate($int, fn(int $x): int => increment($x));
                    }

                    $dog = iterate(new Dog(), fn($x): Animal => $x->bark());',
                'assertions' => [
                    '$dog===' => 'Dog',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'elementsAClosureMapsKeepTheirLiterals' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $items
                     * @param callable(T): T $f
                     * @return list<T>
                     */
                    function map(array $items, callable $f): array {
                        return array_map($f, $items);
                    }

                    /**
                     * @param "asc"|"desc" $x
                     * @return "asc"|"desc"
                     */
                    function turn(string $x): string {
                        return $x === "asc" ? "desc" : "asc";
                    }

                    $turned = map(["asc", "desc"], fn($x) => turn($x));
                    $rows = map([["id" => 1, "parent" => null]], fn($row) => $row);',
                'assertions' => [
                    '$turned===' => "list<'asc'|'desc'>",
                    '$rows===' => 'list<array{id: 1, parent: null}>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryStartingAtAnArrayMayGetMoreItems' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    $grown = iterate(["a" => 0], fn(array $x): array => $x + ["b" => 1]);
                    $longer = iterate([1], fn(array $x): array => [...$x, 2]);
                    iterate(["a" => null], fn(array $x): array => ["a" => $x]);',
                'assertions' => [
                    '$grown===' => 'array{a: 0, b?: 1}',
                    '$longer===' => 'non-empty-list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'carryKeepsTheItemsOfAnArrayForAClosureReturningANativeArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    $list = iterate($ints, fn(array $x): array => [...$x, 1]);',
                'assertions' => [
                    '$list===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureBeforeAnAssigningArgumentIsAnalysedFirst' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $c
                     * @param list<T> $a
                     * @return list<U>
                     */
                    function map(callable $c, array $a): array {
                        return array_map($c, $a);
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    $x = "a";

                    $result = map(fn($i) => $x, array_slice($ints, $x = 1));',
                'assertions' => [
                    '$result===' => "list<'a'>",
                ],
            ],
            'closureCapturingByReferenceBeforeTheArgumentBindingItsParamKeepsItsPlace' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $c
                     * @param list<T> $a
                     * @return list<U>
                     */
                    function map(callable $c, array $a): array {
                        return array_map($c, $a);
                    }

                    /** @return list<int> */
                    function ints(?int $n): array {
                        return $n === null ? [] : [$n];
                    }

                    $r = map(function ($i) use (&$n) { $n = 1; return $i; }, ints($n));',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType', 'MissingClosureReturnType', 'MixedArgument'],
            ],
            'methodTemplateBoundedByAClassTemplateGivenMixedIsWhatTheClassTemplateIs' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @template U of T
                         * @param U $u
                         * @return U
                         */
                        public function same(mixed $u): mixed { return $u; }

                        /**
                         * @template U of list<T>
                         * @param U $u
                         * @return U
                         */
                        public function sameList(mixed $u): mixed { return $u; }
                    }

                    /** @var Box<int> $box */
                    $box = new Box();

                    /** @var mixed $mixed */
                    $mixed = $_GET["x"];

                    $same = $box->same($mixed);
                    $list = $box->sameList($mixed);',
                'assertions' => [
                    '$same===' => 'int',
                    '$list===' => 'list<int>',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.1',
            ],
            'templateBoundedByATemplateGivenMixedIsWhatItsBoundWasInferredAs' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param T $a
                     * @param U $b
                     * @return U
                     */
                    function second(mixed $a, mixed $b): mixed { return $b; }

                    /**
                     * @template T
                     * @template U of list<T>
                     * @param T $a
                     * @param U $b
                     * @return U
                     */
                    function secondList(mixed $a, mixed $b): mixed { return $b; }

                    /**
                     * @template T
                     * @template U of T
                     * @template V of U
                     * @param T $a
                     * @param V $b
                     * @return V
                     */
                    function chained(mixed $a, mixed $b): mixed { return $b; }

                    function f(mixed $m, int $i): void {
                        $both_mixed = second($m, $m);
                        /** @psalm-check-type-exact $both_mixed = mixed */
                        $list = secondList($i, $m);
                        /** @psalm-check-type-exact $list = list<int> */
                        $chained = chained($m, $m);
                        /** @psalm-check-type-exact $chained = mixed */
                        $ints = second($i, $i);
                        /** @psalm-check-type-exact $ints = int */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument', 'UnusedVariable'],
                'php_version' => '8.0',
            ],
            'templateWithABoundNamingItselfOrAnIntersectionGivenMixed' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @return T
                     */
                    function pick(mixed $a): mixed { return $a; }

                    /**
                     * @template T
                     * @template U of T&Countable
                     * @param T $a
                     * @param U $b
                     * @return U
                     */
                    function countableSecond(mixed $a, mixed $b): mixed { return $b; }

                    function m(): mixed { return 1; }

                    $picked = pick(m());
                    $countable = countableSecond(m(), m());',
                'assertions' => [
                    '$picked===' => 'Comparable<mixed>',
                    '$countable===' => 'Countable',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.0',
            ],
            'concatenatingATemplateBoundByStringable' => [
                'code' => '<?php
                    /**
                     * @template T as Stringable
                     * @param T $n
                     */
                    function ofBound($n): string {
                        return $n . "x";
                    }

                    /**
                     * @template T as object
                     * @param T&Stringable $n
                     */
                    function ofIntersection($n): string {
                        return "x" . $n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'resourceIsAValidTemplateDefaultOfAFunction' => [
                'code' => '<?php
                    /**
                     * @template T = resource
                     * @param T $t
                     * @return T
                     */
                    function f($t) {
                        return $t;
                    }',
            ],
            'resourceIsAValidTemplateBoundOfAFunctionAndAMethod' => [
                'code' => '<?php
                    /**
                     * @template T of resource
                     * @param T $t
                     * @return T
                     */
                    function f($t) {
                        return $t;
                    }

                    final class A {
                        /**
                         * @template T of resource|null
                         * @param T $t
                         * @return T
                         */
                        public function m($t) {
                            return $t;
                        }
                    }

                    /**
                     * @template T of array<TK, resource>
                     * @template TK of array-key
                     * @param T $t
                     * @return T
                     */
                    function g($t) {
                        return $t;
                    }',
            ],
            'isResourceKeepsTheTemplateOfAResourceBound' => [
                'code' => '<?php
                    /**
                     * @template T of resource
                     * @param T $t
                     * @return T
                     */
                    function ofResource($t) {
                        if (is_resource($t)) {
                            /** @psalm-check-type $t = resource */;
                            return $t;
                        }

                        throw new RuntimeException();
                    }

                    /**
                     * @template T of resource|string
                     * @param T $t
                     * @return T
                     */
                    function ofResourceOrString($t) {
                        if (is_resource($t)) {
                            /** @psalm-check-type $t = resource */;
                            return $t;
                        }

                        /** @psalm-check-type $t = string */;
                        return $t;
                    }

                    /**
                     * @template T
                     * @param T $t
                     * @return T|null
                     */
                    function ofMixed($t) {
                        if (is_resource($t)) {
                            /** @psalm-check-type $t = resource */;
                            return $t;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
            ],
            'closureParamWithTemplatesNamingKeyOfAnotherTemplateNotInItsType' => [
                'code' => '<?php
                    /**
                     * @template TKey of key-of<TArr>
                     * @template TArr of TInput
                     * @template TInput of array
                     * @template TDict of array<TKey, mixed>
                     * @param callable(string): void $c
                     * @param TArr $arr
                     * @param TDict $dict
                     */
                    function unrelated(callable $c, array $arr, array $dict): void {}

                    unrelated(function ($s): void {
                        /** @psalm-check-type-exact $s = string */
                    }, ["a" => 1], ["a" => 2]);',
            ],
            'keyOfTemplateBoundByAnotherTemplateWithoutLowerBound' => [
                'code' => '<?php
                    /**
                     * @template TKey of key-of<TArr>
                     * @template TArr of TInput
                     * @template TInput of array<string, int>
                     * @param callable(TKey, TArr): void $c
                     */
                    function codex2(callable $c): void {}

                    codex2(function ($k, $a): void {
                        /** @psalm-check-type-exact $k = string */
                        /** @psalm-check-type-exact $a = array<string, int> */
                        $_ = 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'offsetOfATemplateBoundByAUnionReadsEachTypeOfTheBound' => [
                'code' => '<?php
                    /**
                     * @template T of "ab"|"cd"
                     * @param T $s
                     */
                    function firstChar(string $s): string {
                        /** @psalm-check-type $c = non-empty-string */
                        $c = $s[0];

                        return $c;
                    }

                    /**
                     * @template T of array<int>|string
                     * @param T $a
                     */
                    function first($a): int|string {
                        /** @psalm-check-type $f = int|non-empty-string */
                        $f = $a[0];

                        return $f;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'destructuringATemplateBoundedByAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array{int, string}
                     * @param T $m
                     */
                    function fromList(array $m): void {
                        [$a, $b] = $m;
                        /** @psalm-check-type-exact $a = int */;
                        /** @psalm-check-type-exact $b = string */;
                    }

                    /**
                     * @template T of array<string, int>
                     * @param T $m
                     */
                    function fromKeys(array $m): void {
                        ["x" => $a] = $m;
                        /** @psalm-check-type-exact $a = int */;
                    }

                    /**
                     * @template T of array{0: int}|array{0: string}
                     * @param T $m
                     */
                    function fromUnion(array $m): void {
                        [$a] = $m;
                        /** @psalm-check-type-exact $a = int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfATemplateShapeByAUnionOfKeys' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of key-of<T>
                     * @param T $a
                     * @param K $k
                     * @return T[K]
                     */
                    function get(array $a, $k) {
                        return $a[$k];
                    }

                    $a = get(["a" => 1, "b" => "str"], rand(0, 1) ? "a" : "b");
                    $b = get(["a" => 1, "b" => "str"], "b");
                ',
                'assertions' => [
                    '$a===' => "'str'|1",
                    '$b===' => "'str'",
                ],
            ],
            'classStringOrTemplateIsBoundToTheClassOfAClassString' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template T
                     * @param class-string<T>|T $m
                     * @return list<T>
                     */
                    function g(mixed $m): array { return []; }

                    /** @var Foo|class-string<Foo> $u */
                    $u = new Foo();

                    $literal = g(Foo::class);
                    $union = g($u);
                    $object = g(new Foo());',
                'assertions' => [
                    '$literal===' => 'list<Foo>',
                    '$union===' => 'list<Foo>',
                    '$object===' => 'list<Foo>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringAndTemplateParamsAreBoundByBothArguments' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /**
                     * @template T
                     * @param class-string<T> $c
                     * @param T $o
                     * @return list<T>
                     */
                    function g(string $c, mixed $o): array { return []; }

                    /**
                     * @template T
                     * @param class-string<T>|T $a
                     * @param class-string<T>|T $b
                     * @return list<T>
                     */
                    function h(mixed $a, mixed $b): array { return []; }

                    $r = g(Foo::class, new Bar());
                    $s = h(Foo::class, new Bar());',
                'assertions' => [
                    '$r===' => 'list<Bar|Foo>',
                    '$s===' => 'list<Bar|Foo>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringOfAnotherTemplateLeavesTheClassStringToTheTemplate' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @template T
                     * @template U of object
                     * @param class-string<U>|T $x
                     * @return T
                     */
                    function two(mixed $x): mixed { throw new Exception(); }

                    /**
                     * @template T of string
                     * @template U of object
                     * @param class-string<U>|T $x
                     * @return array{T, U}
                     */
                    function twos(string $x): array { throw new Exception(); }

                    $t = two(Foo::class);
                    $tu = twos(Foo::class);',
                'assertions' => [
                    '$t===' => 'Foo::class',
                    '$tu===' => 'list{Foo::class, Foo}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrListOfTemplateIsBoundByEachArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|list<T> $a
                     * @param T|list<T> $b
                     * @return list<T>
                     */
                    function h($a, $b): array { return []; }

                    $listFirst = h([1], "x");
                    $listSecond = h("x", [1]);
                    $bothLists = h([1], ["x"]);
                    $noList = h(1, "x");',
                'assertions' => [
                    '$listFirst===' => 'list<\'x\'|1>',
                    '$listSecond===' => 'list<\'x\'|1>',
                    '$bothLists===' => 'list<\'x\'|1>',
                    '$noList===' => 'list<\'x\'|1>',
                ],
            ],
            'classStringOrObjectTemplateKeepsTheObjectOfTheArgument' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    /**
                     * @template T as object
                     * @param class-string<T>|T $m
                     * @return T
                     */
                    function o(mixed $m): object { throw new Exception(); }

                    /** @var class-string<Foo>|Bar $classOrObject */
                    $classOrObject = new Bar();

                    $r = o($classOrObject);',
                'assertions' => [
                    '$r===' => 'Bar|Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'paramOutOfATemplateIsTheTypeOfTheArgumentBindingIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param-out T $var
                     */
                    function set_value(mixed &$var, mixed $value): void {
                        $var = $value;
                    }

                    function example(): int {
                        set_value($a, 100);
                        set_value($b, 123);

                        return $a + $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateIsBoundByAnUnpackedArgumentBesideAnother' => [
                'code' => '<?php
                    final class Num {
                        /**
                         * @template T
                         * @param T $first
                         * @param T ...$rest
                         * @return T
                         */
                        public function last(mixed $first, mixed ...$rest): mixed {
                            return $rest === [] ? $first : end($rest);
                        }

                        /**
                         * @template T
                         * @param T $first
                         * @param T ...$rest
                         * @return T
                         */
                        public static function max(mixed $first, mixed ...$rest): mixed {
                            return max($first, ...$rest);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var array{string, bool} $shape */
                    $shape = ["a", true];

                    $instance = (new Num())->last(0, ...$ints);
                    $static = Num::max(0, ...$ints);
                    $of_a_shape = Num::max(0, ...$shape);
                    $several = Num::max(0, ...$ints, ...$shape);
                    $compared = Num::max(0, ...$ints);
                    if ($compared > 0) {
                        echo "positive";
                    }',
                'assertions' => [
                    '$instance===' => 'int',
                    '$static===' => 'int',
                    '$of_a_shape===' => '0|bool|string',
                    '$several===' => 'bool|int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateIsBoundByAByReferenceArgumentBesideAnother' => [
                'code' => '<?php
                    final class Lists {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param T $value
                         * @return T
                         */
                        public static function push(array &$list, mixed $value): mixed {
                            $list[] = $value;
                            return $list[0];
                        }

                        /**
                         * @template T
                         * @param T $default
                         * @param T $value
                         * @return T
                         */
                        public function orDefault(mixed $default, mixed &$value): mixed {
                            return $value ?? $default;
                        }
                    }

                    /** @var list<string> $strings */
                    $strings = [];
                    $pushed = Lists::push($strings, 5);
                    $string = "a";
                    $either = (new Lists())->orDefault(5, $string);
                    $of_undefined = (new Lists())->orDefault(5, $undefined);',
                'assertions' => [
                    '$pushed===' => '5|string',
                    '$strings===' => 'list<5|string>',
                    '$either===' => "'a'|5",
                    '$of_undefined===' => '5|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateIsBoundByAByReferenceAndAnUnpackedArgumentBesideAnother' => [
                'code' => '<?php
                    final class Lists {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param T $value
                         * @param T ...$values
                         * @return T
                         */
                        public static function push(array &$list, mixed $value, mixed ...$values): mixed {
                            $list = [...$list, $value, ...array_values($values)];
                            return $list[0];
                        }

                        /**
                         * @template T
                         * @param T $value
                         * @param T ...$values
                         */
                        public static function count(int &$count, mixed $value, mixed ...$values): void {
                            $count = $value === null ? 0 : count($values);
                        }
                    }

                    /** @var list<string> $strings */
                    $strings = [];
                    /** @var list<int> $ints */
                    $ints = [];
                    $pushed = Lists::push($strings, 1.5, ...$ints);

                    /** @var list<string> $others */
                    $others = [];
                    $args = [$others, 1.5];
                    Lists::push(...$args, ...$ints);
                    $count_args = [0, "a"];
                    Lists::count(...$count_args, ...$ints);',
                'assertions' => [
                    '$pushed===' => 'float(1.5)|int|string',
                    '$strings===' => 'list<float(1.5)|int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureParamTakesWhatAnUnpackedArgumentBindsTheTemplateTo' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $callback
                     * @param T $first
                     * @param T ...$rest
                     */
                    function each(callable $callback, mixed $first, mixed ...$rest): void {
                        array_map($callback, [$first, ...array_values($rest)]);
                    }

                    final class Each {
                        /**
                         * @template T
                         * @param callable(T): void $callback
                         * @param T $first
                         * @param T ...$rest
                         */
                        public static function run(callable $callback, mixed $first, mixed ...$rest): void {
                            array_map($callback, [$first, ...array_values($rest)]);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    each(function (int $i): void { echo $i > 0 ? "positive" : ""; }, 0, ...$ints);
                    Each::run(function (int $i): void { echo $i > 0 ? "positive" : ""; }, 0, ...$ints);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureParamTakesWhatAByReferenceArgumentBindsTheTemplateTo' => [
                'code' => '<?php
                    final class Lists {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param T $value
                         * @param callable(T): void $callback
                         */
                        public static function push(array &$list, mixed $value, callable $callback): void {
                            $list[] = $value;
                            array_map($callback, $list);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    Lists::push($ints, 0, function ($i): void { echo $i > 0 ? "positive" : ""; });

                    /** @var list<int> $others */
                    $others = [];
                    Lists::push($others, "a", function (int|string $i): void { echo $i; });',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureTakesTheDefaultAnUnpackedArgumentMayLeave' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $callback
                     * @param T $value
                     */
                    function with_value(callable $callback, mixed $value = null): void {
                        $callback($value);
                    }

                    final class Values {
                        /**
                         * @template T
                         * @param callable(T): void $callback
                         * @param T $value
                         */
                        public static function with(callable $callback, mixed $value = null): void {
                            $callback($value);
                        }

                        /**
                         * @template T
                         * @param callable(T): void $callback
                         * @param T|null $value
                         */
                        public static function withOrNull(callable $callback, mixed $value = null): void {
                            if ($value !== null) {
                                $callback($value);
                            }
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    with_value(function (?int $x): void { echo $x ?? 0; }, ...$ints);
                    Values::with(function (?int $x): void { echo $x ?? 0; }, ...$ints);
                    with_value(function (int $x): void { echo $x; }, ...[1]);
                    Values::with(function (int $x): void { echo $x; }, ...[1]);
                    Values::with(...["callback" => function (int $x): void { echo $x; }, "value" => 1]);

                    /** @var non-empty-list<int> $some */
                    $some = [1];
                    with_value(function (int $x): void { echo $x; }, ...$some);
                    Values::with(function (int $x): void { echo $x; }, ...$some);
                    Values::withOrNull(function (int $x): void { echo $x; }, ...$ints);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureWaitsForTheSecondUnpackedArgumentAsTheFirstMayBeEmpty' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): void $callback
                     * @param T $first
                     * @param U $second
                     */
                    function each_of(callable $callback, mixed $first = 1, mixed $second = 2): void {
                        $callback($first);
                        echo $second ? "a" : "b";
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var list<string> $strings */
                    $strings = [];
                    each_of(function (int|string $x): void { echo $x; }, ...$ints, ...$strings);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullAnOutputParamHoldsBeforeTheCallDoesNotBindTheTemplate' => [
                'code' => '<?php
                    final class Slot {
                        /**
                         * @template T
                         * @param T|null $slot
                         * @param T $value
                         * @param callable(T): void $callback
                         */
                        public static function fill(mixed &$slot, mixed $value, callable $callback): void {
                            $slot = $value;
                            $callback($value);
                        }

                        /**
                         * @template T
                         * @param T $value
                         * @param T $other
                         * @return T
                         */
                        public static function either(mixed &$value, mixed $other): mixed {
                            return $value ?? $other;
                        }
                    }

                    final class User {
                        public int $id = 1;
                    }

                    Slot::fill($undefined, new User, function ($user): void { echo $user->id; });
                    Slot::fill($other, new User, function (User $user): void { echo $user->id; });
                    /** @var User|null $nullable */
                    $nullable = null;
                    Slot::fill($nullable, new User, function (User $user): void { echo $user->id; });

                    $null = null;
                    $either = Slot::either($null, 5);',
                'assertions' => [
                    '$either===' => '5|null',
                ],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureAfterAByReferenceArgumentWaitsForTheLaterOneBindingTheSameTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $list
                     * @param callable(T): void $callback
                     * @param T $value
                     */
                    function push(array &$list, callable $callback, mixed $value): void {
                        $list[] = $value;
                        $callback($value);
                    }

                    final class Lists {
                        /**
                         * @template T
                         * @param list<T> $list
                         * @param callable(T): void $callback
                         * @param T $value
                         */
                        public static function push(array &$list, callable $callback, mixed $value): void {
                            $list[] = $value;
                            $callback($value);
                        }
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    push($ints, function (int|string $x): void { echo $x; }, "a");

                    /** @var list<int> $others */
                    $others = [];
                    Lists::push($others, function (int|string $x): void { echo $x; }, "a");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureBetweenByReferenceArgumentsDoesNotKeepAnotherOneFromWaiting' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param array<T> $list
                     * @param callable(T): void $on_old
                     * @param callable(U): void $on_new
                     * @param U $new
                     * @param array<T> $rest
                     */
                    function split(
                        array &$list,
                        callable $on_old,
                        callable $on_new,
                        mixed $new,
                        array &$rest,
                    ): void {
                        foreach ($list as $old) {
                            $on_old($old);
                        }
                        $on_new($new);
                        $rest = $list;
                    }

                    final class User {
                        public int $id = 1;
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var list<int> $rest */
                    $rest = [];
                    split(
                        $ints,
                        function (int $old): void { echo $old; },
                        function ($user): void { echo $user->id; },
                        new User,
                        $rest,
                    );',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'closureWaitsForTheLaterParamAnUnpackedArgumentGoesOnTo' => [
                'code' => '<?php
                    final class Call {
                        /**
                         * @template T
                         * @param callable(T): void $callback
                         * @param T $value
                         */
                        public static function times(callable $callback, int $times, mixed $value): void {
                            for ($i = 0; $i < $times; $i++) {
                                $callback($value);
                            }
                        }
                    }

                    Call::times(function ($value): void { echo strlen($value); }, ...[2, "a"]);',
                'assertions' => [],
                'ignored_issues' => ['MissingClosureParamType'],
                'php_version' => '8.0',
            ],
            'unpackedArgumentThatMayBeEmptyLeavesTheDefaultOfTheParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(mixed $value = null): mixed {
                        return $value;
                    }

                    /** @return ($seed is null ? string : int) */
                    function seed(?int $seed = null): int|string {
                        return $seed ?? "none";
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var array{seed?: int} $shape */
                    $shape = [];
                    $id = id(...$ints);
                    $of_a_list = seed(...$ints);
                    $of_a_shape = seed(...$shape);',
                'assertions' => [
                    '$id===' => 'int|null',
                    '$of_a_list===' => 'int|string',
                    '$of_a_shape===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundNamingATemplateDeclaredAfterIt' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    /** @implements Box<int> */
                    final class IntBox implements Box {
                        public function get(): int {
                            return 1;
                        }
                    }

                    final class Store {
                        /**
                         * @template TBox of Box<TValue>
                         * @template TValue
                         * @param class-string<TBox> $type
                         * @return list<TValue>
                         */
                        public function get(string $type): array {
                            return [];
                        }
                    }

                    /**
                     * @template TBox of Box<TValue>
                     * @template TValue of int
                     * @param TBox $box
                     * @return TValue
                     */
                    function valueOf(Box $box) {
                        return $box->get();
                    }

                    $list = (new Store())->get(IntBox::class);
                    $value = valueOf(new IntBox());',
                'assertions' => [
                    '$list===' => 'list<int>',
                    '$value===' => 'int',
                ],
            ],
            'templateBoundNamingATemplateDeclaredBeforeAndAfterIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(private mixed $v) {}

                        /** @return T */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    function takesInt(int $i): void {}

                    /**
                     * @template TB of Box<TC>
                     * @template TC of int
                     * @template TD of Box<TB>
                     * @param TD $d
                     */
                    function dep(Box $d): void {
                        takesInt($d->get()->get());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'templateBoundNamingALaterTemplateWithABoundOfItsOwn' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    function takesInt(int $i): void {}

                    /**
                     * @template TBox of Box<TValue>
                     * @template TValue of int
                     * @param TBox $box
                     */
                    function forwardOrder(Box $box): void {
                        takesInt($box->get());
                    }

                    /**
                     * @template TValue of int
                     * @template TBox of Box<TValue>
                     * @param TBox $box
                     */
                    function declaredOrder(Box $box): void {
                        takesInt($box->get());
                    }

                    /**
                     * @template TA of Box<TB>
                     * @template TB of Box<TC>
                     * @template TC of int
                     * @param TA $a
                     */
                    function chain(Box $a): void {
                        takesInt($a->get()->get());
                    }

                    /**
                     * @template TA of Box<TB>
                     * @template TB of Box<TA>
                     * @param TA $a
                     */
                    function cycle(Box $a): void {
                        $a->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateBoundNamingAnEarlierTemplateWithAForwardBound' => [
                'code' => '<?php
                    /** @template-covariant TValue */
                    interface Box {
                        /** @return TValue */
                        public function get();
                    }

                    function takesInt(int $i): void {}

                    /**
                     * @template TB of Box<TC>
                     * @template TC of int
                     * @template TD of Box<TB>
                     * @param TD $d
                     */
                    function dep(Box $d): void {
                        takesInt($d->get()->get());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateBoundedByItselfTakesAnArgumentOfItsBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function latest(Comparable $a, Comparable $b): Comparable
                    {
                        return $a;
                    }

                    $latest = latest(new Version(), new Version());',
                'assertions' => [
                    '$latest===' => 'Version',
                ],
            ],
            'templateBoundedByItselfIsTheParentThatIsOfItsBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    final class SubVersion extends Version {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function latest(Comparable $a, Comparable $b): Comparable
                    {
                        return $a;
                    }

                    $one = latest(new SubVersion(), new SubVersion());
                    $both = latest(new SubVersion(), new Version());',
                'assertions' => [
                    '$one===' => 'Version',
                    '$both===' => 'Version',
                ],
            ],
            'templateBoundedByItselfInListClosureAndNullableParams' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param list<T> $list
                     * @param Closure(): T $closure
                     * @param ?T $nullable
                     * @return T
                     */
                    function pick(array $list, Closure $closure, ?Comparable $nullable): Comparable
                    {
                        return $closure();
                    }

                    $picked = pick([new Version()], fn() => new Version(), new Version());',
                'assertions' => [
                    '$picked===' => 'Version',
                ],
            ],
            'classStringOfATemplateBoundedByItself' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param class-string<T> $class
                     * @return T
                     */
                    function make(string $class): Comparable
                    {
                        throw new Exception($class);
                    }

                    $made = make(Version::class);',
                'assertions' => [
                    '$made===' => 'Version',
                ],
            ],
            'classStringOfATemplateBoundedByItselfOrAClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    final class Any {}

                    /**
                     * @template T of Any|Comparable<T>
                     * @param class-string<T> $class
                     * @return T
                     */
                    function make(string $class): object
                    {
                        throw new Exception($class);
                    }

                    $any = make(Any::class);
                    $version = make(Version::class);',
                'assertions' => [
                    '$any===' => 'Any',
                    '$version===' => 'Version',
                ],
            ],
            'templateBoundedByItselfPassedToAnother' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @return T
                     */
                    function one(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    /**
                     * @template U of Comparable<U>
                     * @param U $a
                     * @return U
                     */
                    function other(Comparable $a): Comparable
                    {
                        return one($a);
                    }

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @return T
                     */
                    function recursive(Comparable $a, bool $again): Comparable
                    {
                        return $again ? recursive($a, false) : $a;
                    }',
            ],
            'selfBoundedTemplateTakesAnObjectWhoseClassTemplateHasABound' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    interface Currency {}
                    final class Eur implements Currency {}

                    /**
                     * @template C of Currency
                     * @implements Comparable<Money<C>>
                     */
                    final class Money implements Comparable {}

                    /**
                     * @template U of Comparable<U>
                     * @param U $a
                     * @return U
                     */
                    function f(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    /** @param Money<Eur> $money */
                    function g(Money $money): void
                    {
                        f($money);
                    }',
            ],
            'selfBoundedTemplateTakesAnObjectWhoseClassTemplateHasABoundFromAGenericFunction' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    interface Currency {}
                    final class Eur implements Currency {}

                    /**
                     * @template C of Currency
                     * @implements Comparable<Money<C>>
                     */
                    final class Money implements Comparable {}

                    /**
                     * @template U of Comparable<U>
                     * @param U $a
                     * @return U
                     */
                    function f(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    /**
                     * @template X of Eur
                     * @param Money<X> $money
                     */
                    function h(Money $money): void
                    {
                        f($money);
                    }',
            ],
            'functionTemplateBoundedByAClassWhoseTemplateHasTheSameSelfBound' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /**
                     * @template Q of Model<Q>
                     * @param Q $model
                     * @return Q
                     */
                    function same(Model $model): Model
                    {
                        return $model;
                    }',
            ],
            'classStringOfAFunctionTemplateBoundedByAClassWhoseTemplateHasTheSameSelfBound' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /**
                     * @template Q of Model<Q>
                     * @param class-string<Q> $class
                     */
                    function same(string $class): void {}',
            ],
            'classStringOfAMethodTemplateBoundedByAContravariantTemplateOfTheClass' => [
                'code' => '<?php
                    /** @template-covariant V */
                    interface Source {}

                    /** @template-contravariant T */
                    interface Registry {
                        /**
                         * @template U of Source<T>
                         * @param class-string<U> $class
                         * @return class-string<U>
                         */
                        public function pick(string $class): string;
                    }',
            ],
            'methodTemplateBoundedByAClassWhoseTemplateHasTheSameSelfBound' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /** @extends Model<User> */
                    final class User extends Model {}

                    final class Repository
                    {
                        /**
                         * @template Q of Model<Q>
                         * @param Q $model
                         * @return Q
                         */
                        public function same(Model $model): Model
                        {
                            return $model;
                        }
                    }

                    $user = (new Repository())->same(new User());',
                'assertions' => [
                    '$user===' => 'User',
                ],
            ],
            'invariantListArgumentWithoutATemplateGivenANewObjectOfAShape' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param Box<list<int>> $a
                     * @param T $b
                     */
                    function take(Box $a, $b): void {}

                    take(new Box([1, 2]), 1);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intOffsetOfATemplateBoundToAListShapeReadsTheItemAtThatOffset' => [
                'code' => '<?php
                    /**
                     * @template S of array{string, int}
                     * @param S $s
                     */
                    function tpl(array $s, int $i): void {
                        echo strlen($s[0]);
                        echo $s[1] + 1;
                        /** @psalm-check-type-exact $any = int|string */
                        $any = $s[$i];
                    }',
            ],
            'covariantTemplateBoundedByItselfIsAUnion' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Node {}

                    /** @implements Node<Leaf> */
                    final class Leaf implements Node {}

                    /** @implements Node<Leaf> */
                    final class Branch implements Node {}

                    /**
                     * @template T of Node<T>
                     * @param T $node
                     * @return T
                     */
                    function walk(Node $node): Node
                    {
                        return $node;
                    }

                    $leaf = walk(new Leaf());
                    $branch = walk(new Branch());',
                'assertions' => [
                    '$leaf===' => 'Leaf',
                    '$branch===' => 'Branch|Leaf',
                ],
            ],
            'arrayTemplateBoundedByItselfTakesNestedArrays' => [
                'code' => '<?php
                    /**
                     * @template T of array<array-key, T>|string
                     * @param T $tree
                     */
                    function walk(array|string $tree): void {}

                    /** @param array<array<string>> $tree */
                    function f(array $tree): void
                    {
                        walk($tree);
                        walk(["a" => ["b" => "c"]]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByItselfIsEachOfTheNestedArrays' => [
                'code' => '<?php
                    /**
                     * @template T of int|list<T>
                     * @param T $tree
                     * @return T
                     */
                    function id(int|array $tree): int|array
                    {
                        return $tree;
                    }

                    /** @param list<list<int>> $tree */
                    function f(array $tree): int|array
                    {
                        $id = id($tree);
                        /** @psalm-check-type-exact $id = int|list<int>|list<list<int>> */;

                        return $id;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableTakingATemplateBoundedByItself' => [
                'code' => '<?php
                    /**
                     * @template T of int|array<T>
                     * @param T $tree
                     * @param callable(T): void $callback
                     */
                    function walk(int|array $tree, callable $callback): void {}

                    /** @param array<int> $tree */
                    function f(array $tree): void
                    {
                        walk($tree, function (int|array $node): void {});
                        walk($tree, function (mixed $node): void {});
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableAcceptingMoreThanATemplateBoundedByItself' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function only(callable $callback): Comparable
                    {
                        throw new Exception();
                    }

                    /**
                     * @template T of int|string|array<T>
                     * @param callable(T): void $callback
                     * @param T $tree
                     */
                    function walk(callable $callback, int|string|array $tree): void {}

                    $nullable = only(function (?Version $version): void {});
                    $union = only(function (Version|string $version): void {});
                    walk(function (int|array|null $node): void {}, [1, [2]]);',
                'assertions' => [
                    '$nullable===' => 'Version',
                    '$union===' => 'Version',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'covariantTemplateBoundedByItselfKeepsTheUnionACallableAccepts' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Comparable {}

                    /** @implements Comparable<Version|Build> */
                    final class Version implements Comparable {}

                    /** @implements Comparable<Version|Build> */
                    final class Build implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function only(callable $callback): Comparable
                    {
                        throw new Exception();
                    }

                    $only = only(function (Version|Build|null $version): void {});',
                'assertions' => ['$only===' => 'Build|Version'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByItselfPassedToAnotherWithACallable' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $value
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function visit(Comparable $value, callable $callback): Comparable
                    {
                        return $value;
                    }

                    /**
                     * @template U of Comparable<U>
                     * @param U $value
                     * @param callable(object): void $takes_object
                     * @param callable(Comparable): void $takes_comparable
                     * @return U
                     */
                    function forward(Comparable $value, callable $takes_object, callable $takes_comparable): Comparable
                    {
                        visit($value, $takes_object);

                        return visit($value, $takes_comparable);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTemplateParam'],
            ],
            'callableAcceptingSeveralTypesATemplateBoundedByItselfCanBe' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    /** @implements Comparable<Build> */
                    final class Build implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param callable(T): void $callback
                     */
                    function only(callable $callback): void {}

                    only(function (Version|Build $comparable): void {});
                    only(function (Version|Build|null $comparable): void {});',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableTakingATemplateBoundedByItselfAndAnother' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     */
                    interface Pair {}

                    /** @implements Pair<Entry, int> */
                    final class Entry implements Pair {}

                    /**
                     * @template T of Pair<T, U>
                     * @template U
                     * @param U $value
                     * @param callable(T): void $callback
                     */
                    function withValue(mixed $value, callable $callback): void {}

                    /**
                     * @template T of Pair<T, U>
                     * @template U
                     * @param callable(U): void $value_callback
                     * @param callable(T): void $callback
                     */
                    function withCallback(callable $value_callback, callable $callback): void {}

                    withValue(1, function (Entry $entry): void {});
                    withCallback(function (int|string $value): void {}, function (Entry $entry): void {});',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callablesTakingTemplatesBoundedByEachOther' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /** @implements Node<Road> */
                    final class City implements Node {}

                    /** @implements Edge<City> */
                    final class Road implements Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     * @param callable(N): void $callback
                     */
                    function nodes(callable $callback): void {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     * @param callable(N): void $node_callback
                     * @param callable(E): void $edge_callback
                     */
                    function graph(callable $node_callback, callable $edge_callback): void {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     * @param callable(N): void $callback
                     * @param N $node
                     */
                    function visit(callable $callback, Node $node): void {}

                    nodes(function (City $city): void {});
                    nodes(function (?City $city): void {});
                    graph(function (?City $city): void {}, function (Road $road): void {});
                    graph(function (object $city): void {}, function (?Road $road): void {});
                    visit(function (?City $city): void {}, new City());',
            ],
            'templatesBoundedByEachOther' => [
                'code' => '<?php
                    /** @template E */
                    interface Node {}

                    /** @template N */
                    interface Edge {}

                    /** @implements Node<Road> */
                    final class City implements Node {}

                    /** @implements Edge<City> */
                    final class Road implements Edge {}

                    /**
                     * @template N of Node<E>
                     * @template E of Edge<N>
                     * @param N $node
                     * @return E
                     */
                    function edge(Node $node): Edge
                    {
                        throw new Exception();
                    }

                    $edge = edge(new City());',
                'assertions' => [
                    '$edge===' => 'Road',
                ],
            ],
            'templateBoundedByItselfAndAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     */
                    interface Pair {}

                    /** @implements Pair<Both, int> */
                    final class Both implements Pair {}

                    /**
                     * @template U
                     * @template T of Pair<T, U>
                     * @param T $pair
                     * @return U
                     */
                    function second(Pair $pair): mixed
                    {
                        throw new Exception();
                    }

                    $second = second(new Both());',
                'assertions' => [
                    '$second===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplateIsBoundedByNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return (T is int ? string : int)
                     */
                    function format(int|string $value): int|string {
                        return is_int($value) ? (string) $value : strlen($value);
                    }

                    $a = format(5);
                    $b = format("x");',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplateIsBoundedByNullableNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(int $value = null): ?int {
                        return $value;
                    }

                    $a = id(null);
                    $b = id(5);',
                'assertions' => [
                    '$a===' => 'null',
                    '$b===' => '5',
                ],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'unboundedTemplateOfParamsWithDifferentNativeTypesStaysUnbounded' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function either(int $a, string $b): mixed {
                        return $a;
                    }

                    $a = either(1, "a");',
                'assertions' => [
                    '$a===' => '\'a\'|1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplateInsideParamTypeStaysUnbounded' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param array<T> $b
                     * @return T
                     */
                    function first(int $a, array $b): mixed {
                        return $a;
                    }

                    $a = first(1, ["a"]);',
                'assertions' => [
                    '$a===' => '\'a\'|1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplateWithDefaultIsNotBoundedByNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T = string
                     * @param T $value
                     * @return T
                     */
                    function id(int $value = 5): int {
                        return $value;
                    }',
            ],
            'classTemplateIsNotBoundedByNativeParamType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function set(int $value): void {}
                    }

                    /** @param Box<string> $box */
                    function takesStringBox(Box $box): void {}',
            ],
            'unboundedTemplateIsBoundedByNativeReturnType' => [
                'code' => '<?php
                    interface Shape {}
                    final class Circle implements Shape {}

                    /**
                     * @template T
                     * @param class-string<T> $class
                     * @return T
                     */
                    function create(string $class): Shape {
                        return new $class();
                    }

                    $circle = create(Circle::class);',
                'assertions' => [
                    '$circle===' => 'Circle',
                ],
            ],
            'voidReturnDoesNotBoundTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T> $values
                     * @return T
                     */
                    function first(array $values): void {}

                    first(["x"]);',
                'assertions' => [],
                'ignored_issues' => ['InvalidReturnType', 'MismatchingDocblockReturnType'],
            ],
            'staticReturnDoesNotBoundTemplate' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @template T
                         * @param list<T> $values
                         * @return T
                         */
                        public function pick(array $values): static {
                            return $values[0];
                        }
                    }
                    final class Child extends Base {}

                    $child = (new Base())->pick([new Child()]);',
                'assertions' => [
                    '$child===' => 'Child',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByNumericGivenAnArrayKeyIsItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of numeric
                     * @param T $x
                     * @return T
                     */
                    function ofNumeric($x) {
                        return $x;
                    }

                    /**
                     * @param array-key $key
                     * @return numeric
                     */
                    function f($key) {
                        $r = ofNumeric($key);
                        /** @psalm-check-type-exact $r = numeric */
                        return $r;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScalarArgument'],
            ],
            'isStringOfATemplateBoundedByNumericNarrowsItToANumericString' => [
                'code' => '<?php
                    /**
                     * @template T of numeric
                     * @param T $n
                     * @return T
                     */
                    function keepString($n) {
                        if (is_string($n)) {
                            /** @var numeric-string */
                            $s = $n;
                            echo $s;
                        }
                        return $n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeCheckOfATemplateBoundedByScalarTypesCanHold' => [
                'code' => '<?php
                    /**
                     * @template T of bool|int|float|string
                     * @param T $i
                     */
                    function isBool(bool|int|float|string $i): bool {
                        return is_bool($i);
                    }

                    /**
                     * @template T of bool|int|float|string
                     * @param T $i
                     */
                    function isInt(bool|int|float|string $i): bool {
                        return is_int($i);
                    }

                    /**
                     * @template T of numeric
                     * @param T $i
                     */
                    function isIntOfNumeric(int|float|string $i): bool {
                        return is_int($i);
                    }

                    /**
                     * @template T of array-key
                     * @param T $i
                     */
                    function isNumericOfArrayKey(int|string $i): bool {
                        return is_numeric($i);
                    }

                    /**
                     * @template T of array-key
                     * @param T $i
                     */
                    function isScalarOfArrayKey(int|string $i): bool {
                        return is_scalar($i);
                    }

                    /**
                     * @template T of int<0, 10>
                     * @param T $i
                     */
                    function isNumericOfIntRange(int $i): bool {
                        return is_numeric($i);
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
                'php_version' => '8.0',
            ],
            'isCallableLeavesOutATemplateOfAClassWithoutInvoke' => [
                'code' => '<?php
                    /**
                     * @template E of Exception
                     * @param E|(callable():E)|null $exception
                     */
                    function fail(callable|Exception|null $exception = null): never {
                        if (is_callable($exception)) {
                            $exception = $exception();
                        }

                        throw $exception ?? new RuntimeException("No value");
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'isCallableKeepsATemplateOfANonFinalClassWithoutInvoke' => [
                'code' => '<?php
                    /**
                     * @template E of Exception
                     * @param E $exception
                     */
                    function check($exception): bool {
                        if (is_callable($exception)) {
                            return (bool) $exception();
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureOfATemplateWithANullDefaultOfTheSameTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @param Closure(T,mixed):bool|null $callback
                         * @param T|null $default
                         * @return T|null
                         */
                        public function last(?Closure $callback = null, $default = null) {
                            return $default;
                        }
                    }

                    /** @var Collection<array> $collection */
                    $collection = new Collection();
                    $collection->last(function (array $_item): bool {
                        return true;
                    });',
            ],
            'argumentThatIsAnAtomOfAUnionWithATemplateStillBindsIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|string $x
                     * @return T
                     */
                    function withString($x) { throw new Exception(); }

                    /**
                     * @template T
                     * @param T|array<int, string> $x
                     * @return T
                     */
                    function withArray($x) { throw new Exception(); }

                    /**
                     * @template T
                     * @param T|1 $x
                     * @return T
                     */
                    function withLiteral($x) { throw new Exception(); }

                    /** @param array<int, string> $arr */
                    function check(string $s, array $arr): void {
                        $a = withString($s);
                        $b = withArray($arr);
                        $c = withLiteral(1);

                        /** @psalm-check-type-exact $a = string */
                        /** @psalm-check-type-exact $b = array<int, string> */
                        /** @psalm-check-type-exact $c = 1 */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'literalAtomsBesideATemplateBindTheOtherLiterals' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|1|2|"a" $x
                     * @return T
                     */
                    function withLiterals($x) { throw new Exception(); }

                    /**
                     * @template T
                     * @param callable(): (T|1|2) $c
                     * @return T
                     */
                    function fromCallable(callable $c) { throw new Exception(); }

                    /**
                     * @template T
                     * @param callable(): T $c
                     * @return T
                     */
                    function call(callable $c) { return $c(); }

                    /**
                     * @param 1|2|3|"a"|"b" $v
                     * @param int-mask<1, 2, 4> $mask
                     */
                    function check($v, int $mask): void {
                        $a = withLiterals($v);
                        $b = fromCallable(fn() => $v);
                        $c = call(fn() => $mask);
                        $d = withLiterals(1.0);

                        /** @psalm-check-type-exact $a = 3|"b" */
                        /** @psalm-check-type-exact $b = 3|"a"|"b" */
                        /** @psalm-check-type-exact $c = 0|1|2|3|4|5|6|7 */
                        /** @psalm-check-type-exact $d = 1.0 */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateOfACallableObjectSignatureIsInferred' => [
                'code' => '<?php
                    final class MakesInt {
                        public function __invoke(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @param object&callable(): T $c
                     * @return T
                     */
                    function callObject(object $c): mixed {
                        return $c();
                    }

                    /**
                     * @template T
                     * @param callable(): T $c
                     * @return T
                     */
                    function callIt(callable $c): mixed {
                        return $c();
                    }

                    /**
                     * @template T
                     * @param Countable&callable(): T $c
                     * @return T
                     */
                    function callCountable(Countable $c): mixed {
                        return $c();
                    }

                    /**
                     * @template T
                     * @param T $x
                     * @return object&callable(): T
                     */
                    function constantOf(mixed $x): object {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param object&callable(list<int>): T $c
                     * @return T
                     */
                    function callList(object $c): mixed {
                        return $c([1]);
                    }

                    /**
                     * @param object&callable(): string $s
                     * @param object&callable(list<int>): string $ls
                     * @param Countable&callable(): string $cs
                     */
                    function check(object $s, Countable $cs, object $ls): void {
                        $a = callObject(new MakesInt());
                        $b = callObject($s);
                        $c = callIt($s);
                        $d = callCountable($cs);
                        $e = constantOf(1)();
                        $f = callList($ls);

                        /** @psalm-check-type-exact $a = int */
                        /** @psalm-check-type-exact $b = string */
                        /** @psalm-check-type-exact $c = string */
                        /** @psalm-check-type-exact $d = string */
                        /** @psalm-check-type-exact $e = 1 */
                        /** @psalm-check-type-exact $f = string */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'defaultNullOfATemplateOrNullParamDoesNotBoundTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param Closure(T):void $callback
                     * @param T|null $default
                     */
                    function withDefault(Closure $callback, $default = null): void {}

                    /**
                     * @template T
                     * @param T|null $value
                     * @return T
                     */
                    function identity($value) {
                        return $value;
                    }

                    withDefault(function (array $_item): void {});
                    $null = identity(null);
                    $one = identity(1);',
                'assertions' => [
                    '$null===' => 'null',
                    '$one===' => '1',
                ],
            ],
            'classStringOfAFinalClassKeepsItsTypeWhereTheValueIsNotItsClassConstant' => [
                'code' => '<?php
                    final class Foo {}

                    /** @var class-string<Foo> $class */
                    $class = (string) getenv("CLASS");

                    // class names are case-insensitive: `foo` is a class-string<Foo>
                    $inner = $class !== Foo::class ? $class : null;',
                'assertions' => [
                    '$inner===' => 'class-string<Foo>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOfIntKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $a
                     * @return T
                     */
                    function run(int $a): int {
                        if ($a === 5) {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateOfFloatKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of float
                     * @param T $a
                     * @return T
                     */
                    function run(float $a): float {
                        if ($a === 1.5) {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateOfStringKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $a
                     * @return T
                     */
                    function run(string $a): string {
                        if ($a === "a") {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateOfFloatOrStringKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of float|string
                     * @param T $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === "a") {
                            return $a;
                        }

                        if ($a === 1.5) {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateOfLiteralStringsKeptWhenIdenticalToOne' => [
                'code' => '<?php
                    /**
                     * @template T of "a"|"b"
                     * @param T $a
                     * @return T
                     */
                    function run(string $a): string {
                        if ($a === "a") {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'unboundedTemplateKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === 5) {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateKeptWhenLooselyEqualToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of float
                     * @param T $a
                     * @return T
                     */
                    function runFloat(float $a): float {
                        if ($a == 1.5) {
                            return $a;
                        }

                        return $a;
                    }

                    /**
                     * @template T of string
                     * @param T $a
                     * @return T
                     */
                    function runString(string $a): string {
                        if ($a == "a") {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateKeptWhenNotIdenticalToALiteralIsExcluded' => [
                'code' => '<?php
                    /**
                     * @template T of float
                     * @param T $a
                     * @return T
                     */
                    function run(float $a): float {
                        if ($a !== 1.5) {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'nullKeptNextToAMixedTemplateLooselyEqualToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $a
                     */
                    function run($a): void {
                        if ($a == 0) {
                            if ($a === null) {}
                        }
                    }',
            ],
            'everyTemplateOfAUnionKeptWhenIdenticalToALiteral' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @template U of string
                     * @param T|U $a
                     * @return T|U
                     */
                    function run($a) {
                        if ($a === "a") {
                            return $a;
                        }

                        return $a;
                    }',
            ],
            'templateOfEnumKeptWhenIdenticalToACase' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /**
                     * @template T of Suit
                     * @param T $a
                     * @return T
                     */
                    function run(Suit $a): Suit {
                        if ($a === Suit::Hearts) {
                            return $a;
                        }

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typePredicatesOnATemplateBoundedByATemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param U $v
                     */
                    function f($v): int {
                        $count = 0;

                        if (is_string($v)) {
                            $count++;
                        }

                        if (is_int($v)) {
                            $count++;
                        }

                        if (is_float($v)) {
                            $count++;
                        }

                        if (is_numeric($v)) {
                            $count++;
                        }

                        if (is_scalar($v)) {
                            $count++;
                        }

                        if (is_bool($v)) {
                            $count++;
                        }

                        if ($v === true) {
                            $count++;
                        }

                        if ($v === false) {
                            $count++;
                        }

                        if (is_object($v)) {
                            $count++;
                        }

                        if (is_array($v)) {
                            $count++;
                        }

                        if (is_callable($v)) {
                            $count++;
                        }

                        return $count;
                    }',
            ],
            'classStringTemplateOfAParamUsedInAConditionalReturnType' => [
                'code' => '<?php
                    class Container {
                        /**
                         * @template T of object
                         * @param null|class-string<T> $type
                         * @return ($type is class-string ? T : null)
                         */
                        public function get(string|null $type = null): object|null {
                            if ($type === null) {
                                return null;
                            }

                            return $this->make($type);
                        }

                        /**
                         * @template T of object
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class): object {
                            return new $class();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'negatedInstanceofNarrowsTheBoundOfATemplateParam' => [
                'code' => '<?php
                    class File {
                        public ?string $filePath = null;
                    }

                    class SubFile extends File {}

                    /**
                     * @template T as string|File
                     * @param T $file
                     */
                    function makeFileUrl(string|File $file): string {
                        if ($file instanceof File) {
                            return $file->filePath ?? "";
                        }

                        return "//file/" . $file;
                    }

                    /**
                     * @template T as File|null
                     * @param T $file
                     * @return null
                     */
                    function nothingButNull(?File $file) {
                        if ($file instanceof File) {
                            throw new Exception();
                        }

                        return $file;
                    }

                    /**
                     * @template T as File|null
                     * @param T $file
                     * @return T
                     */
                    function unchangedWhenNothingIsRemoved(?File $file) {
                        if ($file instanceof SubFile) {
                            throw new Exception();
                        }

                        return $file;
                    }

                    /**
                     * @template T as File
                     * @param T $file
                     * @return T
                     */
                    function boundStaysWhenItWouldBecomeEmpty(File $file) {
                        if ($file instanceof File) {
                            return $file;
                        }

                        return $file;
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType', 'NoValue', 'UnevaluatedCode'],
                'php_version' => '8.0',
            ],
            'extractTypeParameterValue' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Type {}

                    /**
                     * @implements Type<int>
                     */
                    final readonly class IntType implements Type {}

                    /**
                     * @template T
                     * @implements Type<list<T>>
                     */
                    final readonly class ListType implements Type
                    {
                        /**
                         * @param Type<T> $type
                         */
                        public function __construct(
                            public Type $type,
                        ) {
                        }
                    }

                    /**
                     * @template T
                     * @param Type<T> $type
                     * @return T
                     */
                    function extractType(Type $type): mixed
                    {
                        throw new \RuntimeException("Should never be called at runtime");
                    }

                    /**
                     * @template T
                     * @param Type<T> $t
                     * @return ListType<T>
                     */
                    function listType(Type $t): ListType
                    {
                        return new ListType($t);
                    }

                    function intType(): IntType
                    {
                        return new IntType();
                    }

                    $listType = listType(intType());
                    $list = extractType($listType);
                ',
                'assertions' => [
                    '$listType===' => 'ListType<int>',
                    '$list' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'validTemplatedType' => [
                'code' => '<?php
                    namespace FooFoo;

                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function foo($x) {
                        return $x;
                    }

                    function bar(string $a): void { }

                    bar(foo("string"));',
            ],
            'validPsalmTemplatedFunctionType' => [
                'code' => '<?php
                    namespace FooFoo;

                    /**
                     * @psalm-template T
                     * @psalm-param T $x
                     * @psalm-return T
                     */
                    function foo($x) {
                        return $x;
                    }

                    function bar(string $a): void { }

                    bar(foo("string"));',
            ],
            'validTemplatedStaticMethodType' => [
                'code' => '<?php
                    namespace FooFoo;

                    class A {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public static function foo($x) {
                            return $x;
                        }
                    }

                    function bar(string $a): void { }

                    bar(A::foo("string"));',
            ],
            'staticCallOnTheMethodsOwnTemplateBindsItOnce' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @return list<T>
                         */
                        public static function first(array $e): array {
                            $x = self::first([$e]);
                            /** @psalm-check-type-exact $x = list<list<T>> */
                            return $x[0] ?? $e;
                        }
                    }',
            ],
            'instanceCallOnTheMethodsOwnTemplateBindsItOnce' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @return list<T>
                         */
                        public function first(array $e): array {
                            $x = $this->first([$e]);
                            /** @psalm-check-type-exact $x = list<list<T>> */
                            return $x[0] ?? $e;
                        }
                    }',
            ],
            'closureOfARecursiveCallTakesTheTemplateBound' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @param callable(T):void $f
                         */
                        public static function each(array $e, callable $f): void {
                            self::each([$e], function (array $_x): void {});
                            self::each([$e, 1], function (int|array $_x): void {});
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invariantArgumentOfARecursiveCallHoldingTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Inv {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }

                    final class Wrap {
                        /**
                         * @template T
                         * @param Inv<T> $b
                         * @return Inv<T>
                         */
                        public static function wrap(Inv $b): Inv {
                            /** @var Inv<list<T>> $c */
                            $c = new Inv([$b->v]);
                            $x = self::wrap($c);
                            /** @psalm-check-type-exact $x = Inv<list<T>> */
                            return $b;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'recursiveCallGivenAUnionOfATemplateAndAnObjectHoldingIt' => [
                'code' => '<?php
                    /**
                     * @template TV
                     * @template TR
                     */
                    interface P {}

                    final class Utils {
                        /**
                         * @template TV
                         * @template TR
                         * @param TV|P<TV, TR> $p
                         * @return P<TV, TR>
                         */
                        public static function all($p) {
                            $all = self::all($p);
                            /** @psalm-check-type-exact $all = P<TV, TR> */
                            return $all;
                        }

                        /**
                         * @template TK
                         * @template TV
                         * @template TR
                         * @param iterable<TK, TV|P<TV, TR>> $p
                         */
                        public static function each($p): void {
                            self::each($p);
                        }

                        /**
                         * @template TV
                         * @template TR
                         * @param TV|P<TV, TR> $p
                         */
                        public function instance($p): void {
                            $this->instance($p);
                        }
                    }',
            ],
            'recursiveCallSwappingItsTemplates' => [
                'code' => '<?php
                    /**
                     * @template TV
                     * @template TR
                     */
                    interface P {}

                    final class Utils {
                        /**
                         * @template TV
                         * @template TR
                         * @param TV|P<TV, TR> $p
                         * @return P<TV, TR>
                         */
                        public static function swap($p) {
                            /** @var TR|P<TR, TV> $q */
                            $q = $p;
                            $swapped = self::swap($q);
                            /** @psalm-check-type-exact $swapped = P<TR, TV> */
                            return self::swap($p);
                        }
                    }',
            ],
            'recursiveCallGivenAnInvariantArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    final class Utils {
                        /**
                         * @template T of string
                         * @param Inv<T> $i
                         * @return Inv<T>
                         */
                        public static function wrap(Inv $i): Inv {
                            return self::wrap($i);
                        }

                        /**
                         * @template T
                         * @param Inv<T> $i
                         * @return Inv<T>
                         */
                        public static function wrapAny(Inv $i): Inv {
                            return self::wrapAny($i);
                        }
                    }',
            ],
            'recursiveCallGivenACallableOfABoundedTemplate' => [
                'code' => '<?php
                    final class Utils {
                        /**
                         * @template T of string
                         * @param list<T> $e
                         * @param callable(T):void $f
                         */
                        public static function each(array $e, callable $f): void {
                            self::each($e, $f);
                        }
                    }',
            ],
            'receiverBindingAClassTemplateToAListOfItself' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }

                        /** @param Box<list<T>> $b */
                        public function wrapInto(Box $b): void {
                            $b->set([$this->v]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'validTemplatedInstanceMethodType' => [
                'code' => '<?php
                    namespace FooFoo;

                    class A {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public function foo($x) {
                            return $x;
                        }
                    }

                    function bar(string $a): void { }

                    bar((new A())->foo("string"));',
            ],
            'genericArrayKeys' => [
                'code' => '<?php
                    /**
                     * @template T as array-key
                     *
                     * @param array<T, mixed> $arr
                     * @return list<T>
                     */
                    function my_array_keys($arr) {
                        return array_keys($arr);
                    }

                    $a = my_array_keys(["hello" => 5, "goodbye" => new \Exception()]);',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'genericNonEmptyArrayKeys' => [
                'code' => '<?php
                    /**
                     * @template T as array-key
                     *
                     * @param non-empty-array<T, mixed> $arr
                     * @return non-empty-list<T>
                     */
                    function my_array_keys($arr) {
                        return array_keys($arr);
                    }

                    $a = my_array_keys(["hello" => 5, "goodbye" => new \Exception()]);',
                'assertions' => [
                    '$a' => 'non-empty-list<string>',
                ],
            ],
            'genericArrayFlip' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue as array-key
                     *
                     * @param array<TKey, TValue> $arr
                     * @return array<TValue, TKey>
                     */
                    function my_array_flip($arr) {
                        return array_flip($arr);
                    }

                    $b = my_array_flip(["hello" => 5, "goodbye" => 6]);',
                'assertions' => [
                    '$b' => 'array<int, string>',
                ],
            ],
            'byRefKeyValueArray' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TKey as array-key
                     *
                     * @param array<TKey, TValue> $arr
                     */
                    function byRef(array &$arr) : void {}

                    $b = ["a" => 5, "c" => 6];
                    byRef($b);',
                'assertions' => [
                    '$b' => 'array<string, int>',
                ],
            ],
            'byRefMixedKeyArray' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     *
                     * @param array<TValue> $arr
                     */
                    function byRef(array &$arr) : void {}

                    $b = ["a" => 5, "c" => 6];
                    byRef($b);',
                'assertions' => [
                    '$b' => 'array<array-key, int>',
                ],
            ],
            'mixedArrayPop' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     *
                     * @param array<array-key, TValue> $arr
                     * @return TValue|null
                     */
                    function my_array_pop(array &$arr) {
                        return array_pop($arr);
                    }

                    /** @var mixed */
                    $b = ["a" => 5, "c" => 6];
                    $a = my_array_pop($b);',
                'assertions' => [
                    '$a' => 'mixed',
                    '$b' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedArgument'],
            ],
            'genericArrayPop' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TKey as array-key
                     *
                     * @param array<TKey, TValue> $arr
                     * @return TValue|null
                     */
                    function my_array_pop(array &$arr) {
                        return array_pop($arr);
                    }

                    $b = ["a" => 5, "c" => 6];
                    $a = my_array_pop($b);',
                'assertions' => [
                    '$a' => 'int|null',
                    '$b' => 'array<string, int>',
                ],
            ],
            'templateCallableReturnType' => [
                'code' => '<?php
                    namespace NS;

                    /**
                     * @template T
                     * @psalm-param callable():T $action
                     * @psalm-return T
                     */
                    function retry(int $maxRetries, callable $action) {
                        return $action();
                    }

                    function takesInt(int $p): void{};

                    takesInt(retry(1, function(): int { return 1; }));',
            ],
            'templateClosureReturnType' => [
                'code' => '<?php
                    namespace NS;

                    /**
                     * @template T
                     * @psalm-param \Closure():T $action
                     * @psalm-return T
                     */
                    function retry(int $maxRetries, callable $action) {
                        return $action();
                    }

                    function takesInt(int $p): void{};

                    takesInt(retry(1, function(): int { return 1; }));',
            ],
            'replaceChildTypeWithGenerator' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @param Traversable<TKey, TValue> $t
                     * @return array<TKey, TValue>
                     */
                    function f(Traversable $t): array {
                        $ret = [];
                        foreach ($t as $k => $v) $ret[$k] = $v;
                        return $ret;
                    }

                    /** @return Generator<int, stdClass> */
                    function g():Generator { yield new stdClass; }

                    takesArrayOfStdClass(f(g()));

                    /** @param array<stdClass> $p */
                    function takesArrayOfStdClass(array $p): void {}',
            ],

            'splatTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     *
                     * @param array<TKey, TValue> $arr
                     * @param array $arr2
                     * @return array<TKey, TValue>
                     */
                    function splat_proof(array $arr, array $arr2) {
                        return $arr;
                    }

                    $foo = [
                        [1, 2, 3],
                        [1, 2],
                    ];

                    $a = splat_proof(...$foo);',
                'assertions' => [
                    '$a' => 'array<int<0, 2>, int>',
                ],
            ],
            'passArrayByRef' => [
                'code' => '<?php
                    function acceptsStdClass(stdClass $_p): void {}

                    $q = [new stdClass];
                    acceptsStdClass(fNoRef($q));
                    acceptsStdClass(fRef($q));
                    acceptsStdClass(fNoRef($q));

                    /**
                     * @template TKey as array-key
                     * @template TValue
                     *
                     * @param array<TKey, TValue> $_arr
                     * @return null|TValue
                     * @psalm-ignore-nullable-return
                     */
                    function fRef(array &$_arr) {
                        return array_shift($_arr);
                    }

                    /**
                     * @template TKey as array-key
                     * @template TValue
                     *
                     * @param array<TKey, TValue> $_arr
                     * @return null|TValue
                     * @psalm-ignore-nullable-return
                     */
                    function fNoRef(array $_arr) {
                        return array_shift($_arr);
                    }',
            ],

            'classTemplateAsCorrect' => [
                'code' => '<?php
                    class Foo {}
                    class FooChild extends Foo {}

                    /**
                     * @template T as Foo
                     * @param T $x
                     * @return T
                     */
                    function bar($x) {
                        return $x;
                    }

                    bar(new Foo());
                    bar(new FooChild());',
            ],
            'classTemplateOfCorrect' => [
                'code' => '<?php
                    class Foo {}
                    class FooChild extends Foo {}

                    /**
                     * @template T of Foo
                     * @param T $x
                     * @return T
                     */
                    function bar($x) {
                        return $x;
                    }

                    bar(new Foo());
                    bar(new FooChild());',
            ],
            'classTemplateAsInterface' => [
                'code' => '<?php
                    interface Foo {}
                    interface FooChild extends Foo {}
                    class FooImplementer implements Foo {}

                    /**
                     * @template T as Foo
                     * @param T $x
                     * @return T
                     */
                    function bar($x) {
                        return $x;
                    }

                    function takesFoo(Foo $f) : void {
                        bar($f);
                    }

                    function takesFooChild(FooChild $f) : void {
                        bar($f);
                    }

                    function takesFooImplementer(FooImplementer $f) : void {
                        bar($f);
                    }',
            ],
            'templateFunctionVar' => [
                'code' => '<?php
                    namespace A\B;

                    class C {
                        public function bar() : void {}
                    }

                    interface D {}

                    /**
                     * @template T as C
                     * @return T
                     */
                    function foo($some_t) : C {
                        /** @var T */
                        $a = $some_t;
                        $a->bar();

                        /** @var T&D */
                        $b = $some_t;
                        $b->bar();

                        /** @var D&T */
                        $b = $some_t;
                        $b->bar();

                        return $a;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MissingParamType'],
            ],
            'bindFirstTemplatedClosureParameterValid' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param Closure(T):void $t1
                     * @param T $t2
                     */
                    function apply(Closure $t1, $t2) : void {}

                    apply(function(int $_i) : void {}, 5);
                    apply(function(string $_i) : void {}, "hello");
                    apply(function(stdClass $_i) : void {}, new stdClass);

                    class A {}
                    class AChild extends A {}

                    apply(function(A $_i) : void {}, new AChild());',
            ],
            'callableReturnsItself' => [
                'code' => '<?php
                    $a =
                      /**
                       * @param callable():string $s
                       * @return string
                       */
                      function(callable $s) {
                        return $s();
                      };

                    /**
                     * @template T1
                     * @param callable(callable():T1):T1 $s
                     * @return void
                     */
                    function takesReturnTCallable(callable $s) {}

                    takesReturnTCallable($a);',
            ],
            'nonBindingParamReturn' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param Closure():T $t1
                     * @param T $t2
                     */
                    function foo(Closure $t1, $t2) : void {}
                    foo(
                        function () : int {
                            return 5;
                        },
                        "hello"
                    );',
            ],
            'templatedInterfaceMethodInheritReturnType' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @psalm-suppress MissingTemplateParam
                     */
                    class SomeIterator implements IteratorAggregate
                    {
                        public function getIterator() {
                            yield new Foo;
                        }
                    }

                    $i = (new SomeIterator())->getIterator();',
                'assertions' => [
                    '$i' => 'Traversable[impure]<mixed, mixed>',
                ],
            ],
            'upcastArrayToIterable' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     * @param iterable<K,V> $collection
                     * @return V
                     * @psalm-suppress InvalidReturnType
                     */
                    function first($collection) {}

                    $one = first([1,2,3]);',
                'assertions' => [
                    '$one' => 'int',
                ],
            ],
            'unionOfGenericObjectsForGenericObjectOrIterable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements IteratorAggregate<int, T>
                     */
                    final class Bag implements IteratorAggregate
                    {
                        /** @var list<T> */
                        private array $items;

                        /** @param list<T> $items */
                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        /** @return Iterator<int, T> */
                        public function getIterator(): Iterator
                        {
                            return new ArrayIterator($this->items);
                        }
                    }

                    /**
                     * @template T
                     * @param Bag<T>|iterable<T> $values
                     * @return list<T>
                     */
                    function fromBagOrIterable(iterable $values): array
                    {
                        return is_array($values) ? array_values($values) : iterator_to_array($values, false);
                    }

                    /**
                     * @param Bag<int|string> $mixed
                     * @param Bag<string> $strings
                     * @return list<int|string>
                     */
                    function choose(Bag $mixed, Bag $strings, bool $all): array
                    {
                        $bag = $all ? $mixed : $strings;
                        return fromBagOrIterable($bag);
                    }',
            ],
            'unionOfIterableGenericObjectsForInterfaceOrIterable' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    interface Arrayable { /** @return array<TKey, TValue> */ public function toArray(): array; }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements Arrayable<TKey, TValue>
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    final class Coll implements Arrayable, IteratorAggregate {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(private array $items) {}
                        public function toArray(): array { return $this->items; }
                        /** @return Iterator<TKey, TValue> */
                        public function getIterator(): Iterator { return new ArrayIterator($this->items); }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $values
                     * @return list<TValue>
                     */
                    function fromArrayableOrIterable(Arrayable|iterable $values): array { return []; }

                    /**
                     * @param Coll<int, int|string> $mixed
                     * @param Coll<int, string> $strings
                     * @return list<int|string>
                     */
                    function chooseColl(Coll $mixed, Coll $strings, bool $all): array {
                        $c = $all ? $mixed : $strings;
                        return fromArrayableOrIterable($c);
                    }',
                'php_version' => '8.0',
            ],
            'unionOfIterableGenericObjectsForAMethodTakingAnInterfaceOrIterable' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    interface Adder {
                        /**
                         * @template TKey
                         * @template TValue
                         * @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items
                         */
                        public function add(Arrayable|iterable $items): void;

                        /**
                         * @template TKey
                         * @template TValue
                         * @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items
                         */
                        public static function addStatic(Arrayable|iterable $items): void;
                    }

                    /**
                     * @param Coll<int, bool>|Coll<int, string> $items
                     * @param Coll<int, string>|Coll<int, bool> $reversed
                     */
                    function test(Adder $adder, Coll $items, Coll $reversed): void {
                        $adder->add($items);
                        $adder->add($reversed);
                        $adder::addStatic($items);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionOfGenericObjectsWithMixedValuesForBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     * @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items
                     */
                    function own($items): void {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     * @param iterable<TKey, TValue>|Arrayable<TKey, TValue> $items
                     */
                    function swapped($items): void {}

                    /**
                     * @param Coll<int, mixed>|Coll<array-key, mixed> $mixed
                     * @param Coll<int, mixed>|Coll<array-key, object> $partly_mixed
                     */
                    function test(Coll $mixed, Coll $partly_mixed): void {
                        own($mixed);
                        swapped($mixed);
                        own($partly_mixed);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
            ],
            'unionOfGenericObjectsWithMixedValuesInGenericObjectForBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /** @template T */
                    interface Box {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     * @param Arrayable<TKey, Box<TValue>>|iterable<TKey, Box<TValue>> $items
                     */
                    function boxes($items): void {}

                    /** @param Coll<int, Box<mixed>>|Coll<array-key, Box<mixed>> $items */
                    function test(Coll $items): void {
                        boxes($items);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion'],
            ],
            'unionOfGenericObjectsWithValuesOutsideTheBoundOnlyIterableTakes' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     * @param Arrayable<TKey, TValue>|iterable<TKey, string> $items
                     */
                    function own($items): void {}

                    /** @param Coll<int, string>|Coll<array-key, string> $items */
                    function test(Coll $items): void {
                        own($items);
                    }',
            ],
            'templateIntersectionLeft' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    /**
                     * @template T as I1&I2
                     * @param T $a
                     */
                    function templatedBar(I1 $a) : void {}',
            ],
            'templateIntersectionRight' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    /**
                     * @template T as I1&I2
                     * @param T $b
                     */
                    function templatedBar(I2 $b) : void {}',
            ],
            'inferTemplateFromObjectPassedToIntersectionParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $x
                     * @return T&Countable
                     */
                    function keep(mixed $x): mixed {
                        return $x;
                    }

                    final class C implements Countable {
                        public function count(): int {
                            return 0;
                        }
                    }

                    $c = keep(new C());',
                'assertions' => [
                    '$c' => 'C&Countable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boolGivenToATemplateOrFalseBindsTrue' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T|false $value
                     * @return T
                     */
                    function notFalse(mixed $value): mixed {
                        if ($value === false) {
                            throw new InvalidArgumentException('false');
                        }

                        return $value;
                    }

                    /**
                     * @template T
                     * @param T|true $value
                     * @return T
                     */
                    function notTrue(mixed $value): mixed {
                        /** @var T */
                        return $value;
                    }

                    function bool(): bool {
                        return (bool) rand(0, 1);
                    }

                    function nullableBool(): ?bool {
                        return rand(0, 1) ? null : bool();
                    }

                    function boolOrString(): bool|string {
                        return rand(0, 1) ? 'a' : bool();
                    }

                    $notFalse = notFalse(bool());
                    $nullableNotFalse = notFalse(nullableBool());
                    $eitherNotFalse = notFalse(boolOrString());
                    $notTrue = notTrue(bool());
                    PHP,
                'assertions' => [
                    '$notFalse===' => 'true',
                    '$nullableNotFalse===' => 'null|true',
                    '$eitherNotFalse===' => 'string|true',
                    '$notTrue===' => 'false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boolGivenToATemplateOrBoolStaysBool' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @template T
                     * @param T|bool $value
                     * @return T|null
                     */
                    function orBool(mixed $value): mixed {
                        return is_bool($value) ? null : $value;
                    }

                    /**
                     * @template T
                     * @param T|bool $value
                     * @return T|true
                     */
                    function other(mixed $value): mixed {
                        return $value === false ? true : $value;
                    }

                    function mk(): bool {
                        return (bool) rand(0, 1);
                    }

                    $a = orBool(mk());
                    $b = other(mk());
                    PHP,
                'assertions' => [
                    '$a===' => 'bool|null',
                    '$b===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullDoesNotBindATemplateIntersectedWithAnInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param (T&Countable)|null $x
                     * @param T $fallback
                     * @return T
                     */
                    function pick($x, $fallback) {
                        return $fallback;
                    }

                    $r = pick(null, "ok");',
                'assertions' => [
                    '$r===' => "'ok'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intDoesNotBindATemplateIntersectedWithCountable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $x
                     * @return T&Countable
                     */
                    function keep(mixed $x): mixed {
                        return $x;
                    }

                    /**
                     * @param ArrayObject<int, int>|int $a
                     * @return ArrayObject<int, int>|int
                     */
                    function value($a) {
                        return $a;
                    }

                    $r = keep(value(1));',
                'assertions' => [
                    '$r===' => 'ArrayObject<int, int>&Countable',
                ],
                'ignored_issues' => ['PossiblyInvalidArgument'],
                'php_version' => '8.0',
            ],
            'argumentOfTemplateIntersectedWithAnInterfaceOrIterable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $x
                     * @return T&Countable
                     */
                    function countable(mixed $x): mixed {
                        return $x;
                    }

                    /**
                     * @template T
                     * @param T&iterable<int> $x
                     * @return T
                     */
                    function iterable(mixed $x): mixed {
                        return $x;
                    }

                    $countable = countable(new ArrayObject([]));
                    $_iterable = iterable([1, 2]);',
                'assertions' => [
                    '$countable' => 'ArrayObject[pure]<never, never>&Countable',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'callableObjectIntersectedThroughATemplateIsStillCallable' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $value
                     * @return T&Countable
                     */
                    function countable(object $value): object {
                        throw new Exception();
                    }

                    /** @param callable-object $callable */
                    function f(object $callable): void {
                        $countable = countable($callable);
                        echo count($countable);
                        $countable();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'matchMostSpecificTemplate' => [
                'code' => '<?php
                    /**
                     * @template TReturn
                     * @param callable():(\Generator<mixed, mixed, mixed, TReturn>|TReturn) $gen
                     * @return array<int, TReturn>
                     */
                    function call(callable $gen) : array {
                        $return = $gen();
                        if ($return instanceof Generator) {
                            return [$return->getReturn()];
                        }
                        /** @var array<int, TReturn> */
                        $wrapped_gen = [$gen];
                        return $wrapped_gen;
                    }

                    $arr = call(
                        function() {
                            yield 1;
                            return "hello";
                        }
                    );',
                'assertions' => [
                    '$arr' => 'array<int, string>',
                ],
            ],
            'templateOfWithSpace' => [
                'code' => '<?php
                    /**
                     * @template T of array<int, mixed>
                     */
                    class Foo
                    {
                    }

                    /**
                     * @param Foo<array<int, DateTime>> $a
                     */
                    function bar(Foo $a) : void {}',
            ],
            'allowUnionTypeParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T) $x
                     * @param array<T> $y
                     */
                    function example($x, $y): void {}

                    example(
                        /**
                         * @param int|false $x
                         */
                        function($x): void {},
                        [rand(0, 1) ? 5 : false]
                    );',
            ],
            'functionTemplateUnionType' => [
                'code' => '<?php
                    /**
                     * @template T0 as int|string
                     * @param T0 $t
                     * @return T0
                     */
                    function foo($t) {
                        return $t;
                    }

                    $s = foo("hello");
                    $i = foo(5);',
                'assertions' => [
                    '$s' => 'string',
                    '$i' => 'int',
                ],
            ],
            'reconcileTraversableTemplatedAndNormal' => [
                'code' => '<?php
                    function foo(Traversable $t): void {
                        if ($t instanceof IteratorAggregate) {
                            $a = $t->getIterator();
                            $t = $a;
                        }

                        if (!$t instanceof Iterator) {
                            return;
                        }

                        if (rand(0, 1) && rand(0, 1)) {
                            $t->next();
                        }
                    }',
            ],
            'reconcileInstanceofIteratorOfTemplateBoundedByGenericTraversable' => [
                'code' => '<?php
                    /**
                     * @template T of Traversable<mixed, int>
                     * @param T $t
                     * @return T&Iterator<mixed, int>
                     */
                    function genericBound($t): Iterator
                    {
                        if ($t instanceof Iterator) {
                            return $t;
                        }
                        throw new \\RuntimeException();
                    }',
            ],
            'reconcileInstanceofIteratorOfTemplateBoundedByGenericTraversableWithExtraBoundPart' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @template T of Traversable<mixed, V>&Countable
                     * @param T $t
                     * @return T&Iterator<mixed, V>&Countable
                     */
                    function traversableFirst($t): Iterator
                    {
                        if ($t instanceof Iterator) {
                            return $t;
                        }
                        throw new \\RuntimeException();
                    }

                    /**
                     * @template V
                     * @template T of Countable&Traversable<mixed, V>
                     * @param T $t
                     * @return T&Iterator<mixed, V>&Countable
                     */
                    function traversableLast($t): Iterator
                    {
                        if ($t instanceof Iterator) {
                            return $t;
                        }
                        throw new \\RuntimeException();
                    }',
            ],
            'reconcileInstanceofIteratorOfTemplateBoundedByIterable' => [
                'code' => '<?php
                    /**
                     * @template T of iterable<int, string>
                     * @param T $t
                     * @return T&Iterator<int, string>
                     */
                    function iterableBound($t): Iterator
                    {
                        if ($t instanceof Iterator) {
                            return $t;
                        }
                        throw new \\RuntimeException();
                    }',
            ],
            'reconcileInstanceofIteratorOfGenericTraversable' => [
                'code' => '<?php
                    /**
                     * @param Traversable<mixed, int> $t
                     * @return Iterator<mixed, int>
                     */
                    function traversable($t): Iterator
                    {
                        if ($t instanceof Iterator) {
                            return $t;
                        }
                        throw new \\RuntimeException();
                    }',
            ],
            'reconcileInstanceofChildOfTemplateBoundedByGenericInterface' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /**
                     * @template V
                     * @extends Box<V>
                     */
                    interface ChildBox extends Box {}

                    /**
                     * @template T of Box<int>
                     * @param T $box
                     * @return T&ChildBox<int>
                     */
                    function childInterface($box): ChildBox
                    {
                        if ($box instanceof ChildBox) {
                            return $box;
                        }
                        throw new \\RuntimeException();
                    }

                    /**
                     * @template U of Box<int>
                     * @template T of U
                     * @param T $box
                     * @return T&ChildBox<int>
                     */
                    function nestedTemplate($box): ChildBox
                    {
                        if ($box instanceof ChildBox) {
                            return $box;
                        }
                        throw new \\RuntimeException();
                    }

                    /**
                     * @template T of Box<int>|null
                     * @param T $box
                     * @return T&ChildBox<int>
                     */
                    function nullable($box): ChildBox
                    {
                        if ($box instanceof ChildBox) {
                            return $box;
                        }
                        throw new \\RuntimeException();
                    }',
            ],
            'narrowNestedContravariantTypeArgumentToADisjointOne' => [
                'code' => '<?php
                    /** @template-contravariant V */
                    interface Consumer {}

                    /** @psalm-assert-if-true array{c: Consumer<string>} $x */
                    function isOther(array $x): bool
                    {
                        return isset($x["c"]);
                    }

                    /** @param array{c: Consumer<int>} $x */
                    function narrow(array $x): void
                    {
                        if (isOther($x)) {
                            echo 1;
                        }
                    }',
            ],
            'narrowNestedCovariantTypeArgumentToADisjointOne' => [
                'code' => '<?php
                    /** @template-covariant V */
                    interface Collection {}

                    /** @psalm-assert-if-true array{c: Collection<string>} $x */
                    function isOther(array $x): bool
                    {
                        return isset($x["c"]);
                    }

                    /** @param array{c: Collection<int>} $x */
                    function narrow(array $x): void
                    {
                        if (isOther($x)) {
                            echo 1;
                        }
                    }',
            ],
            'reconcileNarrowerTypeArgumentsOfTemplateBoundedByGenericInterface' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /**
                     * @template U
                     * @implements Box<U>
                     */
                    class ChildBox implements Box {}

                    /** @psalm-assert-if-true ChildBox<positive-int> $x */
                    function isPositive(mixed $x): bool
                    {
                        return $x instanceof ChildBox;
                    }

                    /**
                     * @template T of Box<int>
                     * @param T $box
                     * @return ChildBox<positive-int>
                     */
                    function positive($box): ChildBox
                    {
                        if (isPositive($box)) {
                            return $box;
                        }
                        throw new \\RuntimeException();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfTemplate' => [
                'code' => '<?php
                    /**
                     * @template T as array
                     * @template K as key-of<T>
                     *
                     * @param T $o
                     * @param K $name
                     *
                     * @return T[K]
                     */
                    function getOffset(array $o, $name) {
                        return $o[$name];
                    }

                    $a = ["foo" => "hello", "bar" => 2];

                    $b = getOffset($a, "foo");
                    $c = getOffset($a, "bar");',
                'assertions' => [
                    '$b' => 'string',
                    '$c' => 'int',
                ],
            ],
            'indexedAccessOfATemplateByALiteralKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["a"]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{a: int, b: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'int',
                ],
            ],
            'indexedAccessOfATemplateWhereTheArrayHasNothingIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["id"]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{id?: int} $optional */
                    $optional = [];
                    $empty = get([]);
                    $missing = get(["name" => "x"]);
                    $id = get($optional);',
                'assertions' => [
                    '$empty===' => 'mixed',
                    '$missing===' => 'mixed',
                    '$id===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'indexedAccessOfATemplateParamWhereTheArrayHasNothingIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $row
                     * @param T["id"] $id
                     */
                    function put(array $row, $id): void {}

                    put(["name" => "hi"], 42);',
            ],
            'indexedAccessOfATemplateAtANeverValueIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["id"]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{id?: never, a: int} $s */
                    $s = ["a" => 1];
                    $x = get($s);
                    $after = 1;',
                'assertions' => [
                    '$x===' => 'mixed',
                    '$after===' => '1',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'indexedAccessOfATemplateByAnIntOnAList' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[int]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var list<string> $list */
                    $list = [];
                    $x = get($list);',
                'assertions' => [
                    '$x===' => 'string',
                ],
            ],
            'indexedAccessOfATemplateByAStringOnAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[string]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array<string, int> $map */
                    $map = [];
                    $x = get($map);',
                'assertions' => [
                    '$x===' => 'int',
                ],
            ],
            'indexedAccessOfATemplateByAClassConstant' => [
                'code' => '<?php
                    final class Foo {
                        public const A = "a";
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[Foo::A]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{a: int, b: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'int',
                ],
            ],
            'indexedAccessOfATemplateByAUnionOfTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of key-of<T>
                     * @template L of key-of<T>
                     * @param T $a
                     * @param K $k
                     * @param L $l
                     * @return T[K|L]
                     */
                    function get(array $a, $k, $l) {
                        throw new Exception();
                    }

                    /** @var array{a: int, b: string, c: float} $shape */
                    $shape = [];
                    $x = get($shape, "a", "b");',
                'assertions' => [
                    '$x===' => 'int|string',
                ],
            ],
            'indexedAccessOfATemplateByANullableTemplateReadsNullAsTheEmptyKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of string|null
                     * @param T $a
                     * @param K $k
                     * @return T[?K]
                     */
                    function get(array $a, $k) {
                        throw new Exception();
                    }

                    /** @var array{"": int, a: string} $shape */
                    $shape = [];
                    $x = get($shape, null);
                    $y = get($shape, "a");',
                'assertions' => [
                    '$x===' => 'int',
                    '$y===' => 'int|string',
                ],
            ],
            'indexedAccessOfAClassTemplateByAMethodTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     */
                    final class Box {
                        /** @var T */
                        private array $v;

                        /** @param T $v */
                        public function __construct(array $v) {
                            $this->v = $v;
                        }

                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         * @return T[K]
                         */
                        public function get($k) {
                            return $this->v[$k];
                        }

                        /**
                         * @template K of string
                         * @param K $k
                         * @return T[K]
                         */
                        public function at(string $k) {
                            throw new Exception();
                        }

                        /** @return T["b"] */
                        public function b() {
                            throw new Exception();
                        }
                    }

                    $box = new Box(["a" => 1, "b" => "x"]);
                    $x = $box->get("b");
                    $y = $box->at("a");
                    $z = $box->b();',
                'assertions' => [
                    '$x===' => '\'x\'',
                    '$y===' => '1',
                    '$z===' => '\'x\'',
                ],
            ],
            'indexedAccessOfAClassTemplateByATypeVariableKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of key-of<T>
                     */
                    final class Row {
                        /** @var T */
                        private array $v;

                        /** @var K */
                        private $k;

                        /**
                         * @param T $v
                         * @param K $k
                         */
                        public function __construct(array $v, $k) {
                            $this->v = $v;
                            $this->k = $k;
                        }

                        /** @param K $k */
                        public function add($k): void {}

                        /** @return T[K] */
                        public function at() {
                            throw new Exception();
                        }
                    }

                    $row = new Row(["a" => 1, "b" => 2], "a");
                    $x = $row->at();
                    $row->add("b");
                    $y = $row->at();',
                'assertions' => [
                    '$x===' => '1',
                    '$y===' => '1|2',
                ],
            ],
            'offsetAccessOfANullableClassTemplate' => [
                'code' => '<?php
                    /**
                     * @template TRow of array{id: int, name: string}
                     */
                    class Table {
                        /** @var (TRow|null)["id"] */
                        public $id;

                        /** @param TRow $row */
                        public function __construct(private array $row) {
                            $this->id = $row["id"];
                        }

                        /**
                         * @template K of "id"|"name"
                         * @param K $k
                         * @return (TRow|null)[K]
                         */
                        public function get(string $k) {
                            throw new Exception();
                        }

                        /** @return TRow */
                        public function row(): array {
                            return $this->row;
                        }
                    }

                    $table = new Table(["id" => 5, "name" => "n"]);
                    $id = $table->get("id");
                    $property = $table->id;',
                'assertions' => [
                    '$id===' => '5|null',
                    '$property===' => '5|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessOfAClassTemplateIsReadAtTheBoundInItsClass' => [
                'code' => '<?php
                    /** @template T of array{id: int} */
                    final class Counter {
                        /** @var (T|null)["id"] */
                        public $id;

                        /** @param T $row */
                        public function __construct(array $row) {
                            $this->id = null;

                            if ($row["id"] > 0) {
                                $this->id = $row["id"];
                            }
                        }

                        public function next(): int {
                            return ($this->id ?? 0) + 1;
                        }
                    }',
            ],
            'offsetAccessesInAListPropertyOfAClassTemplateTakeAppends' => [
                'code' => '<?php
                    /** @template T of array{id: int} */
                    final class Box {
                        /** @var list<(T|null)["id"]> */
                        public array $ids = [];

                        /** @var array<string, (T|null)["id"]> */
                        public array $by_name = [];

                        /** @param T $row */
                        public function __construct(array $row) {
                            $this->ids[] = 5;
                            $this->ids[] = $row["id"];
                            $this->by_name["x"] = null;
                        }

                        public function add(int $i): void {
                            $this->ids[] = $i;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'indexedAccessOfAShapeWithAnUnsealedListByAnInt' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[int]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var list{int, ...<string>} $list */
                    $list = [1];
                    $x = get($list);',
                'assertions' => [
                    '$x===' => 'int|string',
                ],
            ],
            'indexedAccessOfAnUnsealedListByAnIntRangeInItsPrefix' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[int<0, 1>]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var list{int, int, ...<string>} $list */
                    $list = [1, 2];
                    $x = get($list);',
                'assertions' => [
                    '$x===' => 'int',
                ],
            ],
            'indexedAccessOfAShapeByARefinedString' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[non-empty-string]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{"": int, a: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'string',
                ],
            ],
            'indexedAccessOfAShapeByANonFalsyStringSkipsTheZeroKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[non-falsy-string]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{0: int, 5: float, a: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'float|string',
                ],
            ],
            'indexedAccessOfATemplateByClassConstantsOfTheClass' => [
                'code' => '<?php
                    class P {
                        public const A = "a";
                    }

                    class C extends P {
                        public const B = "b";

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[self::B]
                         */
                        public function viaSelf(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[static::B]
                         */
                        public function viaStatic(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[parent::A]
                         */
                        public function viaParent(array $a) {
                            throw new Exception();
                        }
                    }

                    /** @var array{a: int, b: string} $shape */
                    $shape = [];
                    $c = new C();
                    $self = $c->viaSelf($shape);
                    $static = $c->viaStatic($shape);
                    $parent = $c->viaParent($shape);',
                'assertions' => [
                    '$self===' => 'string',
                    '$static===' => 'string',
                    '$parent===' => 'int',
                ],
            ],
            'indexedAccessOfAClassTemplateInPseudoMethods' => [
                'code' => '<?php
                    namespace NS;

                    final class Foo {
                        public const A = "a";
                    }

                    /**
                     * @template T of array
                     * @method void accept(T["a"] $entry)
                     * @method T["a"] get()
                     * @method T[Foo::A] getByConstant()
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int}> $box */
                    function f(Box $box): void {
                        $box->accept(1);
                        $get = $box->get();
                        $byConstant = $box->getByConstant();
                        /** @psalm-check-type $get = int */
                        /** @psalm-check-type $byConstant = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfAClassTemplateInAPseudoMethodReturnTypeKeepsEveryLiteralOfTheOffset' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @method pick(): T["a"|"b"|"c"|"d"]
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int, b: string, c: bool, d: float, e: null}> $box */
                    function f(Box $box): void {
                        $x = $box->pick();
                        /** @psalm-check-type-exact $x = bool|float|int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessInPseudoMethodsWithArrayDefaults' => [
                'code' => '<?php
                    /**
                     * @template T of array{id: int, name: string}
                     * @method array{id: int, name: string}["name"] lead(array $opts = ["a", "b"])
                     * @method trail(array $opts = [1, 2]): array{id: int, name: string}["id"]
                     * @method void set(array{id: int, name: string}["name"] $v, array $opts = ["x", "y"])
                     * @method trailOfTemplate(): (T|null)["id"]
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Magic<array{id: 5, name: "n"}> $m */
                    function f(Magic $m): void {
                        $lead = $m->lead();
                        /** @psalm-check-type-exact $lead = string */
                        $trail = $m->trail([3, 4]);
                        /** @psalm-check-type-exact $trail = int */
                        $m->set("ok", ["z"]);
                        $t = $m->trailOfTemplate();
                        /** @psalm-check-type-exact $t = 5|null */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessesOfAUnionDifferingByLongLiteralOffsets' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["' . str_repeat('a', 90) . '1"]|T["' . str_repeat('a', 90) . '2"]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{' . str_repeat('a', 90) . '1: int, ' . str_repeat('a', 90) . '2: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'int|string',
                ],
            ],
            'indexedAccessOfATemplateByStaticAndParentConstantsInStaticCalls' => [
                'code' => '<?php
                    class P {
                        public const A = "a";
                    }

                    class C extends P {
                        public const B = "b";

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[static::B]
                         */
                        public static function viaStatic(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[parent::A]
                         */
                        public static function viaParent(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[self::B]
                         */
                        public static function viaSelf(array $a) {
                            throw new Exception();
                        }
                    }

                    /** @var array{a: int, b: string} $shape */
                    $shape = [];
                    $static = C::viaStatic($shape);
                    $parent = C::viaParent($shape);
                    $self = C::viaSelf($shape);',
                'assertions' => [
                    '$static===' => 'string',
                    '$parent===' => 'int',
                    '$self===' => 'string',
                ],
            ],
            'indexedAccessOfATemplateByStaticAndParentConstantsInInheritedStaticCalls' => [
                'code' => '<?php
                    class P {
                        /** @var string */
                        public const K = "p";
                    }

                    class Reader extends P {
                        /** @var string */
                        public const K = "r";

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[static::K]
                         */
                        public static function viaStatic(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[parent::K]
                         */
                        public static function viaParent(array $a) {
                            throw new Exception();
                        }

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[self::K]
                         */
                        public static function viaSelf(array $a) {
                            throw new Exception();
                        }
                    }

                    final class Caller extends Reader {
                        public const K = "c";
                    }

                    /** @var array{p: int, r: string, c: float} $shape */
                    $shape = [];
                    $reader = Reader::viaStatic($shape);
                    $static = Caller::viaStatic($shape);
                    $parent = Caller::viaParent($shape);
                    $self = Caller::viaSelf($shape);',
                'assertions' => [
                    '$reader===' => 'string',
                    '$static===' => 'float',
                    '$parent===' => 'int',
                    '$self===' => 'string',
                ],
            ],
            'offsetAccessByStaticSelfAndParentConstantsInEitherOperand' => [
                'code' => '<?php
                    class Schema {
                        /** @var "id"|"name" */
                        public const KEY = "id";
                        /** @var array{id: int, name: string|bool} */
                        public const ROW = ["id" => 1, "name" => "a"];

                        /** @return array{id: int, name: string}[static::KEY] */
                        public static function byStaticOffset() {
                            throw new Exception();
                        }

                        /** @return static::ROW["name"] */
                        public static function byStaticBase() {
                            throw new Exception();
                        }

                        /** @return array{id: int, name: string}[self::KEY] */
                        public static function bySelfOffset() {
                            throw new Exception();
                        }
                    }

                    final class Child extends Schema {
                        public const KEY = "name";
                        public const ROW = ["id" => 2, "name" => true];

                        /** @return array{id: int, name: string}[parent::KEY] */
                        public static function byParentOffset() {
                            throw new Exception();
                        }
                    }

                    final class Reader {
                        public function read(): void {
                            $e = Child::byStaticBase();
                            /** @psalm-check-type-exact $e = true */
                        }
                    }

                    $a = Schema::byStaticOffset();
                    $b = Child::byStaticOffset();
                    $c = (new Child())->byStaticOffset();
                    $d = Schema::byStaticBase();
                    $e = Child::byStaticBase();
                    $f = Child::bySelfOffset();
                    $g = Child::byParentOffset();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'string',
                    '$d===' => "'a'",
                    '$e===' => 'true',
                    '$f===' => 'int',
                    '$g===' => 'int',
                ],
            ],
            'indexedAccessOfATemplateByAStaticConstantInAStaticCallFromAnotherClass' => [
                'code' => '<?php
                    final class Reader {
                        public const KEY = "r";

                        /**
                         * @template T of array
                         * @param T $a
                         * @return T[static::KEY]
                         */
                        public static function get(array $a) {
                            throw new Exception();
                        }
                    }

                    final class Caller {
                        public const KEY = "c";

                        /** @param array{r: int, c: string} $row */
                        public function run(array $row): void {
                            $x = Reader::get($row);
                            /** @psalm-check-type-exact $x = int */
                        }
                    }',
            ],
            'indexedAccessOfATemplateByAStaticConstantInAConditionalOffsetFromAnotherClass' => [
                'code' => '<?php
                    final class Reader {
                        public const KEY = "r";

                        /**
                         * @template T of array
                         * @template B of bool
                         * @param T $a
                         * @param B $b
                         * @return T[(B is true ? static::KEY : "z")]
                         */
                        public static function get(array $a, bool $b) {
                            throw new Exception();
                        }
                    }

                    final class Caller {
                        public const KEY = "c";

                        /** @param array{r: int, c: string, z: float} $row */
                        public function run(array $row): void {
                            $x = Reader::get($row, true);
                            /** @psalm-check-type-exact $x = int */
                        }
                    }',
            ],
            'indexedAccessOfAClassTemplateInANamespacedPseudoMethodReturnType' => [
                'code' => '<?php
                    namespace Review;

                    final class Column {
                        public const A = "a";
                    }

                    /**
                     * @template T of array
                     * @method entry(): T[Column::A]
                     * @method static entry2(): T[Column::A]
                     */
                    class Rows {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }

                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Rows<array{a: int}> $rows */
                    function f(Rows $rows): void {
                        $x = $rows->entry();
                        /** @psalm-check-type $x = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplatesInTheOffsetOfAPseudoMethodIndexedAccess' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of array-key
                     * @template M of array
                     * @method void pick(T[K|"b"] $v)
                     * @method entry(): T[key-of<M>]
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int, b: string, c: float}, "a", array{c: bool}> $box */
                    function f(Box $box): void {
                        $box->pick(1);
                        $box->pick("x");
                        $x = $box->entry();
                        /** @psalm-check-type-exact $x = float */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfAClassTemplateInAPseudoMethodOfAnObjectBuiltFromAnArray' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @method void set(T["a"] $v)
                     */
                    class Rows {
                        /** @param T $r */
                        public function __construct(array $r) {}

                        /** @param T $r */
                        public function replace(array $r): void {}

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $rows = new Rows(["a" => 1]);
                    $rows->replace(["a" => 2]);
                    $rows->set(2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticFactoryOfATemplateBoundByAGenericClassKeepsTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    class Collection {
                        /**
                         * @template U
                         * @param U $v
                         * @return static<U>
                         */
                        public static function make($v) {
                            return new static();
                        }
                    }

                    /**
                     * @template C of Collection<int>
                     * @param class-string<C> $c
                     * @return C
                     */
                    function build(string $c, int $i) {
                        return $c::make($i);
                    }',
            ],
            'indexedAccessOfAShapeByStringsPhpReadsAsIntKeys' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[string]
                     */
                    function byString(array $a) {
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["0"]
                     */
                    function byNumericLiteral(array $a) {
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["a"]
                     */
                    function byNameLiteral(array $a) {
                        throw new Exception();
                    }

                    /** @var array{0: int, a: string} $shape */
                    $shape = [];
                    $string = byString($shape);
                    $numeric = byNumericLiteral($shape);
                    $name = byNameLiteral($shape);',
                'assertions' => [
                    '$string===' => 'int|string',
                    '$numeric===' => 'int',
                    '$name===' => 'string',
                ],
            ],
            'indexedAccessOfATemplateCastsTheOffsetAsAKey' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["0"]
                     */
                    function byNumericLiteral(array $a) {
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[true]
                     */
                    function byTrue(array $a) {
                        throw new Exception();
                    }

                    /** @var array<int, string> $ints */
                    $ints = [];
                    /** @var array{0: int, 1: float, a: string} $shape */
                    $shape = [];
                    $numeric = byNumericLiteral($ints);
                    $true = byTrue($shape);',
                'assertions' => [
                    '$numeric===' => 'string',
                    '$true===' => 'float',
                ],
            ],
            'indexedAccessOfATemplateByAnOffsetThatCannotBeAKeyIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[stdClass]
                     */
                    function byObject(array $a) {
                        throw new Exception();
                    }

                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["a"|stdClass]
                     */
                    function byKeyOrObject(array $a) {
                        throw new Exception();
                    }

                    /** @var array{0: int, a: string} $shape */
                    $shape = [];
                    $object = byObject($shape);
                    $keyOrObject = byKeyOrObject($shape);',
                'assertions' => [
                    '$object===' => 'mixed',
                    '$keyOrObject===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'indexedAccessOfATemplateBoundByAUnionOfShapes' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T["a"]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{a: int}|array{a: string, b: float} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'int|string',
                ],
            ],
            'keyOfAndValueOfAnOffsetAccess' => [
                'code' => '<?php
                    /** @return key-of<array{row: array{id: int}}["row"]> */
                    function keyOf() {
                        return "id";
                    }

                    /** @return value-of<array{row: array{id: int}}["row"]> */
                    function valueOf() {
                        return 1;
                    }

                    $k = keyOf();
                    $v = valueOf();',
                'assertions' => [
                    '$k===' => "'id'",
                    '$v===' => 'int',
                ],
            ],
            'offsetAccessByAParentConstantOfAnInheritedStaticMethod' => [
                'code' => '<?php
                    class A {
                        /** @var "id"|"name" */
                        public const KEY = "id";
                    }

                    class B extends A {
                        public const KEY = "name";

                        /** @return array{id: int, name: string}[parent::KEY] */
                        public static function read() {
                            throw new Exception();
                        }
                    }

                    final class C extends B {}

                    $c = C::read();',
                'assertions' => [
                    '$c===' => 'int',
                ],
            ],
            'offsetAccessByAParentConstantInAPropertyAParamAndATrait' => [
                'code' => '<?php
                    class A {
                        /** @var "id"|"name" */
                        public const KEY = "id";
                    }

                    trait ReadsParentKey {
                        /** @return array{id: int, name: string}[parent::KEY] */
                        public function fromTrait() {
                            throw new Exception();
                        }
                    }

                    final class B extends A {
                        use ReadsParentKey;

                        public const KEY = "name";

                        /** @var array{id: int, name: string}[parent::KEY] */
                        public $id = 1;

                        /** @param array{id: int, name: string}[parent::KEY] $id */
                        public function set($id): int {
                            /** @var array{id: int, name: string}[parent::KEY] $copy */
                            $copy = $id;

                            return $copy + 1;
                        }
                    }

                    $t = (new B())->fromTrait();',
                'assertions' => [
                    '$t===' => 'int',
                ],
            ],
            'offsetAccessOfAShapeAndAList' => [
                'code' => '<?php
                    /** @return array{a: int, b: string}["a"] */
                    function fromShape(): int {
                        return 1;
                    }

                    /** @return list<string>[0] */
                    function fromList(): string {
                        return "s";
                    }

                    $a = fromShape();
                    $b = fromList();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
            ],
            'offsetAccessOfAUnionOfShapesByATemplate' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @return (array{a: int, b: string}|array{a: float, b: bool})[K]
                     */
                    function fromUnion(string $k): int|string|float|bool {
                        return $k === "a" ? 1 : "s";
                    }

                    $a = fromUnion("a");
                    $b = fromUnion("b");',
                'assertions' => [
                    '$a===' => 'float|int',
                    '$b===' => 'bool|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessOfANullableTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int}
                     * @param ?T $row
                     * @return (?T)["a"]
                     */
                    function fromNullable(?array $row): ?int {
                        return $row["a"] ?? null;
                    }

                    $a = fromNullable(["a" => 5]);
                    $b = fromNullable(null);',
                'assertions' => [
                    '$a===' => '5|null',
                    '$b===' => 'int|null',
                ],
            ],
            'offsetAccessOfATemplateBoundToANullableArray' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: string}|null
                     * @template K of "a"|"b"
                     * @param T $t
                     * @param K $k
                     * @return T[K]
                     */
                    function read(?array $t, string $k) {
                        throw new RuntimeException();
                    }

                    /** @return array{a: int, b: string}|null */
                    function row(): ?array {
                        return null;
                    }

                    $b = read(row(), "b");',
                'assertions' => [
                    '$b===' => 'null|string',
                ],
            ],
            'offsetAccessOfAParamIsReadAtTheBoundInTheFunction' => [
                'code' => '<?php
                    /**
                     * @template K of "id"|"name"
                     * @param K $k
                     * @param array{id: int, name: string}[K] $v
                     * @return array{id: int, name: string}[K]
                     */
                    function setGet(string $k, $v) {
                        /** @psalm-check-type-exact $v = int|string */
                        return $v;
                    }

                    /**
                     * @template K of "id"
                     * @param K $k
                     * @param array{id: int, name: string}[K] $v
                     */
                    function increment(string $k, $v): int {
                        return $v + 1;
                    }

                    /**
                     * @template K of "id"
                     * @param K $k
                     * @param list<array{id: int, name: string}[K]> $ids
                     */
                    function first(string $k, array $ids): int {
                        return $ids[0] + 1;
                    }

                    $a = setGet("id", 5);',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'offsetAccessByATemplateOffsetAccessOrKeyOfIsReadAtTheBoundInTheFunction' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: array{z: int}, b: array{z: int, y: string}}
                     * @template K of key-of<T>
                     * @param T $a
                     * @param K $k
                     * @param T[K]["z"] $v
                     */
                    function chained(array $a, string $k, $v): int {
                        return $v + 1;
                    }

                    /**
                     * @template T of array{a: array{x: int}, b: string}
                     * @param T $a
                     * @param T["a"]["x"] $v
                     */
                    function byLiteral(array $a, $v): int {
                        return $v + 1;
                    }

                    /**
                     * @template T of array{a: int, b: int}
                     * @param T $a
                     * @param array{a: int, b: int}[key-of<T>] $v
                     */
                    function byKeyOf(array $a, $v): int {
                        return $v + 1;
                    }',
            ],
            'offsetAccessOfAForwardedTemplate' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @return array{a: int, b: string}[K]
                     */
                    function get(string $k) {
                        throw new Exception();
                    }

                    /**
                     * @template K2 of "a"|"b"
                     * @param K2 $k
                     * @return array{a: int, b: string}[K2]
                     */
                    function wrap(string $k) {
                        $x = get($k);
                        return $x;
                    }

                    $a = wrap("a");',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'offsetAccessOfACallersTemplateIsReadAtItsBound' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @return array{a: int, b: string}[K]
                     */
                    function get(string $k) {
                        throw new Exception();
                    }

                    /**
                     * @template K2 of "a"|"b"
                     * @param K2 $k
                     */
                    function length(string $k): int {
                        $x = get($k);

                        if (is_int($x)) {
                            return $x;
                        }

                        return strlen($x);
                    }',
            ],
            'offsetAccessOfADocblockVariableIsReadAtTheBoundInTheFunction' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @param list<mixed> $rows
                     * @return list<array{a: int, b: string}[K]>
                     */
                    function column(string $k, array $rows): array {
                        /** @var array{a: int, b: string}[K] $first */
                        $first = $rows[0];

                        if (is_int($first)) {
                            $first++;
                        }

                        $out = [$first];

                        /** @var array{a: int, b: string}[K] $row */
                        foreach ($rows as $row) {
                            $out[] = is_string($row) ? $row : $row + 1;
                        }

                        /** @psalm-var array{a: int, b: string}[K] $last */
                        $last = $rows[1];
                        $out[] = $last;

                        return $out;
                    }

                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @param mixed $value
                     * @return array{a: int, b: string}[K]
                     */
                    function cast(string $k, $value) {
                        /** @var array{a: int, b: string}[K] */
                        return $value;
                    }

                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     */
                    function counter(string $k): int {
                        /** @var array{a: int, b: string}[K]|null $last */
                        static $last = null;

                        return is_int($last) ? $last : 0;
                    }',
            ],
            'chainedOffsetAccess' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of key-of<T>
                     * @param T $a
                     * @param K $k
                     * @return T[K]["z"]
                     */
                    function chain(array $a, $k) {
                        throw new Exception();
                    }

                    /** @return array{a: array{b: list<float>}}["a"]["b"][0] */
                    function deep() {
                        return 1.5;
                    }

                    $x = chain(["a" => ["z" => 1], "b" => ["z" => "s"]], "b");
                    $y = deep();',
                'assertions' => [
                    '$x===' => "'s'",
                    '$y===' => 'float',
                ],
            ],
            'offsetAccessByATemplateInAnIntersection' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @return array{a: array{x: int}, b: array{y: string}}[K]&array{z: bool}
                     */
                    function f(string $k): array {
                        return ["x" => 1, "z" => true];
                    }

                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @param array{a: array{x: int}, b: array{y: string}}[K]&array{z: bool} $v
                     */
                    function g(string $k, array $v): bool {
                        return $v["z"];
                    }

                    $r = f("a");',
                'assertions' => [
                    '$r===' => 'array{x: int, z: bool}',
                ],
            ],
            'offsetAccessInATypeArgumentAConditionalAndAnIntersection' => [
                'code' => '<?php
                    /**
                     * @template K of "id"|"name"
                     * @param K $k
                     * @return list<array{id: int, name: string}[K]>
                     */
                    function column(string $k): array {
                        return [];
                    }

                    /**
                     * @template K of "id"|"name"
                     * @param K $k
                     * @return (array{id: int, name: string}[K] is int ? "int" : "other")
                     */
                    function kind(string $k): string {
                        return $k === "id" ? "int" : "other";
                    }

                    /**
                     * @template K of "id"|"name"
                     * @param K $k
                     * @return (K is array{x: "id"}["x"] ? int : string)
                     */
                    function byTarget(string $k) {
                        throw new Exception();
                    }

                    /** @return array{a: array{x: int}}["a"]&array{y: string} */
                    function intersection(): array {
                        return ["x" => 1, "y" => "s"];
                    }

                    /** @return array<array{a: "k"}["a"], int> */
                    function keyed(): array {
                        return ["k" => 1];
                    }

                    $c = column("name");
                    $i = kind("id");
                    $o = kind("name");
                    $t = byTarget("id");
                    $u = intersection();
                    $k = keyed();',
                'assertions' => [
                    '$c===' => 'list<string>',
                    '$i===' => "'int'",
                    '$o===' => "'other'",
                    '$t===' => 'int',
                    '$u===' => 'array{x: int, y: string}',
                    '$k===' => "array<'k', int>",
                ],
            ],
            'offsetAccessOfAClassConstant' => [
                'code' => '<?php
                    final class Constants {
                        const ARR = ["x" => 1, "y" => "str"];

                        /**
                         * @template K of "x"|"y"
                         * @param K $k
                         * @return self::ARR[K]
                         */
                        public static function get(string $k) {
                            return self::ARR[$k];
                        }
                    }

                    /** @return Constants::ARR["x"] */
                    function x() {
                        return 1;
                    }

                    $x = x();
                    $y = Constants::get("y");',
                'assertions' => [
                    '$x===' => '1',
                    '$y===' => "'str'",
                ],
            ],
            'indexedAccessOfATemplateByANonLiteralOffsetOnAShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @return T[string]
                     */
                    function get(array $a) {
                        throw new Exception();
                    }

                    /** @var array{a: int, b: string} $shape */
                    $shape = [];
                    $x = get($shape);',
                'assertions' => [
                    '$x===' => 'int|string',
                ],
            ],
            'dontGeneraliseBoundParamWithWiderCallable' => [
                'code' => '<?php
                    class C {
                        public function foo() : void {}
                    }

                    /**
                     * @psalm-template T
                     * @psalm-param T $t
                     * @psalm-param callable(?T):void $callable
                     * @return T
                     */
                    function makeConcrete($t, callable $callable) {
                        $callable(rand(0, 1) ? $t : null);
                        return $t;
                    }

                    $c = makeConcrete(new C(), function (?C $c) : void {});',
                'assertions' => [
                    '$c' => 'C',
                ],
            ],
            'allowTemplateTypeBeingUsedInsideFunction' => [
                'code' => '<?php
                    /**
                     * @template T of DateTime
                     * @param callable(T) $callable
                     * @param T $value
                     */
                    function foo(callable $callable, DateTime $value) : void {
                        $callable($value);
                    }',
            ],
            'callFindAnother' => [
                'code' => '<?php
                    /**
                     * @template T as Foo
                     * @param T $foo
                     * @return T
                     */
                    function loader($foo) {
                        return $foo::getAnother();
                    }

                    /**
                     * @psalm-consistent-constructor
                     */
                    class Foo {
                        /** @return static */
                        public static function getAnother() {
                            return new static();
                        }
                    }',
            ],
            'templatedVarOnReturn' => [
                'code' => '<?php
                    namespace Ns;

                    class A {}
                    class B {}

                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function getAOrB($t) {
                        if ($t instanceof A) {
                            /** @var T */
                            return new A();
                        }

                        /** @var T */
                        return new B();
                    }',
            ],
            'assertOnTemplatedValue' => [
                'code' => '<?php
                    /**
                     * @template I
                     * @param I $foo
                     */
                    function bar($foo): void {
                        if (is_string($foo)) {}
                        if (!is_string($foo)) {}
                        if (is_int($foo)) {}
                        if (!is_int($foo)) {}
                        if (is_numeric($foo)) {}
                        if (!is_numeric($foo)) {}
                        if (is_scalar($foo)) {}
                        if (!is_scalar($foo)) {}
                        if (is_bool($foo)) {}
                        if (!is_bool($foo)) {}
                        if (is_object($foo)) {}
                        if (!is_object($foo)) {}
                        if (is_callable($foo)) {}
                        if (!is_callable($foo)) {}
                    }',
            ],
            'assertOnUnionTemplatedValue' => [
                'code' => '<?php
                    /**
                     * @template I of bool|string|int|stdClass
                     * @param I $foo
                     */
                    function bar($foo): void {
                        if (is_string($foo)) {}
                        if (!is_string($foo)) {}
                        if (is_int($foo)) {}
                        if (!is_int($foo)) {}
                        if (is_numeric($foo)) {}
                        if (!is_numeric($foo)) {}
                        if (is_scalar($foo)) {}
                        if (!is_scalar($foo)) {}
                        if (is_bool($foo)) {}
                        if (!is_bool($foo)) {}
                        if (is_object($foo)) {}
                        if (!is_object($foo)) {}
                        if (is_callable($foo)) {}
                        if (!is_callable($foo)) {}
                    }',
            ],
            'isNumericKeepsTheOtherTypesBesideATemplateWithNoNumericBound' => [
                'code' => '<?php
                    /**
                     * @template T of bool
                     * @param T|int $x
                     */
                    function f($x): void {
                        if (is_numeric($x)) {
                            echo "numeric";
                        }

                        if (is_int($x)) {
                            echo "int";
                        }
                    }',
            ],
            'notNullKeepsTheOtherTypesBesideATemplateBoundedByNull' => [
                'code' => '<?php
                    /**
                     * @template T of null
                     * @param T|int $x
                     */
                    function f($x): void {
                        if (!is_null($x)) {
                            echo "not null";
                        }

                        if (is_int($x)) {
                            echo "int";
                        }
                    }',
            ],
            'interpretFunctionCallableReturnValue' => [
                'code' => '<?php
                    final class Id
                    {
                        /**
                         * @var string
                         */
                        private $id;

                        private function __construct(string $id)
                        {
                            $this->id = $id;
                        }

                        public static function fromString(string $id): self
                        {
                            return new self($id);
                        }
                    }

                    /**
                     * @template T
                     * @psalm-param callable(string): T $generator
                     * @psalm-return callable(): T
                     */
                    function idGenerator(callable $generator)
                    {
                        return static function () use ($generator) {
                            return $generator("random id");
                        };
                    }

                    function client(Id $id): void
                    {
                    }

                    $staticIdGenerator = idGenerator([Id::class, "fromString"]);
                    client($staticIdGenerator());',
            ],
            'noCrashWhenTemplatedClassIsStatic' => [
                'code' => '<?php
                    /**
                     * @psalm-consistent-constructor
                     */
                    abstract class Model {
                        /** @return static */
                        public function newInstance() {
                            return new static();
                        }
                    }

                    /**
                     * @template T of Model
                     * @param T $m
                     * @return T
                     */
                    function foo(Model $m) : Model {
                        return $m->newInstance();
                    }',
            ],
            'unboundVariableIsEmpty' => [
                'code' => '<?php
                    /**
                     * @template TE
                     * @template TR
                     *
                     * @param TE $elt
                     * @param TR ...$elts
                     *
                     * @return TE|TR
                     */
                    function collect($elt, ...$elts) {
                        $ret = $elt;
                        foreach ($elts as $item) {
                            if (rand(0, 1)) {
                                $ret = $item;
                            }
                        }
                        return $ret;
                    }

                    echo collect("a");',
            ],
            'paramOutDontLeak' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     *
                     * @param array<TKey, TValue> $arr
                     * @param-out list<TValue> $arr
                     */
                    function example_sort_by_ref(array &$arr): bool {
                        $arr = array_values($arr);
                        return true;
                    }

                    /**
                     * @param array<int, array{0: int, 1: string}> $array
                     * @return list<array{0: int, 1: string}>
                     */
                    function example(array $array): array {
                        example_sort_by_ref($array);
                        return $array;
                    }',
            ],
            'narrowTemplateTypeWithIsObject' => [
                'code' => '<?php
                    function takesObject(object $object): void {}

                    /**
                     * @template T as mixed
                     * @param T $value
                     */
                    function example($value): void {
                        if (is_object($value)) {
                            takesObject($value);
                        }
                    }',
            ],
            'falseDefault' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return T
                     */
                    function exampleWithNullDefault($v = false) {
                       return $v;
                    }',
            ],
            'nullDefault' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return T
                     */
                    function exampleWithNullDefault($v = null) {
                       return $v;
                    }',
            ],
            'uasortCallable' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @psalm-param array<T> $collection
                     * @psalm-param callable(T, T): int $sorter
                     * @psalm-return array<T>
                     */
                    function order(array $collection, callable $sorter): array {
                        usort($collection, $sorter);

                        return $collection;
                    }',
            ],
            'callableInference' => [
                'code' => '<?php
                    class Foo {}
                    class FooChild extends Foo {}
                    class Bar {}

                    /**
                     * @psalm-template ThingType of Foo
                     * @psalm-param ThingType $t
                     * @return ThingType|Bar
                     */
                    function from_other(Foo $t) {
                        if  (rand(0, 1)) {
                            return new Bar();
                        }
                        return $t;
                    }

                    /**
                     * @param list<FooChild> $a
                     * @return list<Bar|FooChild>
                     */
                    function baz(array $a) {
                        return array_map("from_other", $a);
                    }',
            ],
            'templateFlipIntersection' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @template S as object
                     * @param S&T $item
                     * @return T&S
                     */
                    function filter(object $item) {
                        return $item;
                    }',
            ],
            'splatIntoTemplatedArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T> ...$iterators
                     * @return Generator<T>
                     */
                    function joinBySplat(array ...$iterators): iterable {
                        foreach ($iterators as $iter) {
                            foreach ($iter as $value) {
                                yield $value;
                            }
                        }
                    }

                    /**
                     * @return Generator<int, array<int>>
                     */
                    function genIters(): Generator {
                        yield [1,2,3];
                        yield [4,5,6];
                    }

                    $values = joinBySplat(...genIters());

                    foreach ($values as $value) {
                        echo $value;
                    }',
            ],
            'allowTemplatedCast' => [
                'code' => '<?php
                    /**
                     * @psalm-template Tk of array-key
                     * @psalm-param Tk $key
                     */
                    function at($key) : void {
                        echo (string) $key;
                    }',
            ],
            'uksortNoNamespace' => [
                'code' => '<?php
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     *
                     * @param array<Tk, Tv> $result
                     * @param (callable(Tk, Tk): int) $comparator
                     *
                     * @preturn array<Tk, Tv>
                     */
                    function sort_by_key(array $result, callable $comparator): array
                    {
                        \uksort($result, $comparator);
                        return $result;
                    }',
            ],
            'uksortNamespaced' => [
                'code' => '<?php
                    namespace Psl\Arr;

                    /**
                     * @template Tk of array-key
                     * @template Tv
                     *
                     * @param array<Tk, Tv> $result
                     * @param (callable(Tk, Tk): int) $comparator
                     *
                     * @preturn array<Tk, Tv>
                     */
                    function sort_by_key(array $result, callable $comparator): array
                    {
                        \uksort($result, $comparator);
                        return $result;
                    }',
            ],
            'mockObject' => [
                'code' => '<?php
                    class MockObject {}

                    /**
                     * @psalm-template T1 of object
                     * @psalm-param    class-string<T1> $originalClassName
                     * @psalm-return   MockObject&T1
                     */
                    function foo(string $originalClassName): MockObject {
                        return createMock($originalClassName);
                    }

                    /**
                     * @psalm-suppress InvalidReturnType
                     * @psalm-suppress InvalidReturnStatement
                     *
                     * @psalm-template T2 of object
                     * @psalm-param class-string<T2> $originalClassName
                     * @psalm-return MockObject&T2
                     */
                    function createMock(string $originalClassName): MockObject {
                        return new MockObject;
                    }',
            ],
            'testStringCallableInference' => [
                'code' => '<?php
                    class A {
                        public static function dup(string $a): string {
                            return $a . $a;
                        }
                    }

                    /**
                     * @template T
                     * @param iterable<T> $iter
                     * @return list<T>
                     */
                    function toArray(iterable $iter): array {
                        $data = [];
                        foreach ($iter as $val) {
                            $data[] = $val;
                        }
                        return $data;
                    }

                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return callable(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return
                        /** @param iterable<int, T> $iter */
                        function(iterable $iter) use ($predicate): iterable {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    /** @param list<string> $strings */
                    function _test(array $strings): void {}
                    $a =  map([A::class, "dup"])(["a", "b", "c"]);',
                'assertions' => [
                    '$a' => 'iterable<int, string>',
                ],
            ],
            'testClosureCallableInference' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param iterable<T> $iter
                     * @return list<T>
                     */
                    function toArray(iterable $iter): array {
                        $data = [];
                        foreach ($iter as $val) {
                            $data[] = $val;
                        }
                        return $data;
                    }

                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $predicate
                     * @return callable(iterable<int, T>): iterable<int, U>
                     */
                    function map(callable $predicate): callable {
                        return
                        /** @param iterable<int, T> $iter */
                        function(iterable $iter) use ($predicate): iterable {
                            foreach ($iter as $key => $value) {
                                yield $key => $predicate($value);
                            }
                        };
                    }

                    /** @param list<string> $strings */
                    function _test(array $strings): void {}

                    $a = map(
                        function (string $a) {
                            return $a . $a;
                        }
                    )(["a", "b", "c"]);',
                'assertions' => [
                    '$a' => 'iterable<int, string>',
                ],
            ],
            'possiblyNullMatchesTemplateType' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @param T $o
                     * @return T
                     */
                    function takesObject(object $o) : object {
                        return $o;
                    }

                    class A {}

                    /** @psalm-suppress PossiblyNullArgument */
                    $a = takesObject(rand(0, 1) ? new A() : null);',
                'assertions' => [
                    '$a' => 'A',
                ],
            ],
            'possiblyNullMatchesAnotherTemplateType' => [
                'code' => '<?php
                    /**
                     * @psalm-template RealObjectType of object
                     *
                     * @psalm-param class-string<RealObjectType> $className
                     * @psalm-param Closure(
                     *   RealObjectType|null
                     * ) : void $initializer
                     */
                    function createProxy(
                        string $className,
                        Closure $initializer
                    ) : void {}

                    class Foo {}

                    createProxy(Foo::class, function (?Foo $f) : void {});',
            ],
            'assertIntersectionsOnTemplatedTypes' => [
                'code' => '<?php
                    interface Input {}
                    interface HasFoo {}
                    interface HasBar {}

                    /**
                     * @psalm-template InputType of Input
                     * @psalm-param InputType $input
                     * @psalm-return InputType&HasFoo
                     */
                    function decorateWithFoo(Input $input): Input
                    {
                        assert($input instanceof HasFoo);
                        return $input;
                    }

                    /**
                     * @psalm-template InputType of Input
                     * @psalm-param InputType $input
                     * @psalm-return InputType&HasBar
                     */
                    function decorateWithBar(Input $input): Input
                    {
                        assert($input instanceof HasBar);
                        return $input;
                    }

                    /** @param HasFoo&HasBar $input */
                    function useFooAndBar(object $input): void {}

                    function consume(Input $input): void {
                        useFooAndBar(decorateWithFoo(decorateWithBar($input)));
                    }',
            ],
            'bottomTypeInClosureShouldNotBind' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param class-string<T> $className
                     * @param Closure(T):void $outmaker
                     * @return T
                     */
                    function createProxy(
                        string $className,
                        Closure $outmaker
                    ) : object {
                        /** @psalm-suppress MixedMethodCall */
                        $t = new $className();
                        $outmaker($t);
                        return $t;
                    }

                    class A {
                        public function bar() : void {}
                    }

                    createProxy(A::class, function(object $o):void {})->bar();',
            ],
            'bottomTypeInNamespacedCallableShouldMatch' => [
                'code' => '<?php
                    namespace Ns;

                    /**
                     * @template T
                     * @param class-string<T> $className
                     * @param callable(T):void $outmaker
                     * @return T
                     */
                    function createProxy(
                        string $className,
                        callable $outmaker
                    ) : object {
                        /** @psalm-suppress MixedMethodCall */
                        $t = new $className();
                        $outmaker($t);
                        return $t;
                    }

                    class A {
                        public function bar() : void {}
                    }

                    function foo(A $o):void {}

                    createProxy(A::class, \'Ns\foo\')->bar();',
            ],
            'compareToEmptyArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param T $a
                     * @return T
                     */
                    function ex($a) {
                        if($a === []) {}
                        return $a;
                    }',
            ],
            'compareToFalse' => [
                'code' => '<?php
                    /**
                     * @template T as int|false
                     * @param T $value
                     * @return int
                     */
                    function foo($value) {
                        if ($value === false) {
                           return -1;
                        }
                        return $value;
                    }',
            ],
            'refineTemplateTypeNotEmpty' => [
                'code' => '<?php
                    /**
                     * @template T of Iterator|null
                     * @param T $iterator
                     */
                    function toArray($iterator): array
                    {
                        if ($iterator) {
                            return iterator_to_array($iterator);
                        }

                        return [];
                    }',
            ],
            'manyGenericParams' => [
                'code' => '<?php
                    /**
                     * @template TArg1
                     * @template TArg2
                     * @template TRes
                     *
                     * @psalm-param Closure(TArg1, TArg2): TRes $func
                     * @psalm-param TArg1 $arg1
                     *
                     * @psalm-return Closure(TArg2): TRes
                     */
                    function partial(Closure $func, $arg1): Closure {
                        return fn($arg2) => $func($arg1, $arg2);
                    }

                    /**
                     * @template TArg1
                     * @template TArg2
                     * @template TRes
                     *
                     * @template T as (Closure(): TRes | Closure(TArg1): TRes | Closure(TArg1, TArg2): TRes)
                     *
                     * @psalm-param T $fn
                     * @psalm-param TArg1 $arg
                     */
                    function foo(Closure $fn, $arg): void {
                        $a = partial($fn, $arg);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'mixedDoesntSwallowNull' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @param E $e
                     * @param mixed $d
                     * @return ?E
                     */
                    function reduce_values($e, $d) {
                        if (rand(0, 1)) {
                            $c = $e;
                        } elseif (rand(0, 1)) {
                            /** @psalm-suppress MixedAssignment */
                            $c = $d;
                        } else {
                            $c = null;
                        }

                        /** @psalm-suppress MixedReturnStatement */
                        return $c;
                    }',
            ],
            'mixedDoesntSwallowNullProgressive' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @param E $e
                     * @param mixed $d
                     * @return ?E
                     */
                    function reduce_values($e, $d)
                    {
                        if (rand(0, 1)) {
                            $d = $e;
                        }

                        if (rand(0, 1)) {
                            /** @psalm-suppress MixedReturnStatement */
                            return $d;
                        }

                        return null;
                    }',
            ],
            'inferIterableArrayKeyAfterIsArrayCheck' => [
                'code' => '<?php
                    /**
                     * @template Key
                     * @template Element
                     * @psalm-param iterable<Key, Element> $input
                     * @psalm-return Iterator<Key, Element>
                     */
                    function to_iterator(iterable $input): Iterator
                    {
                        if (\is_array($input)) {
                            return new \ArrayIterator($input);
                        } elseif ($input instanceof Iterator) {
                            return $input;
                        } else {
                            return new \IteratorIterator($input);
                        }
                    }',
            ],
            'doublyNestedFunctionTemplates' => [
                'code' => '<?php
                    /**
                     * @psalm-template Tk
                     * @psalm-template Tv
                     *
                     * @psalm-param iterable<Tk, Tv>                $iterable
                     * @psalm-param (callable(Tk, Tv): bool)|null   $predicate
                     *
                     * @psalm-return iterable<Tk, Tv>
                     */
                    function filter_with_key(iterable $iterable, ?callable $predicate = null): iterable
                    {
                        return (static function () use ($iterable, $predicate): Generator {
                            $predicate = $predicate ??
                                /**
                                 * @psalm-param Tk $_k
                                 * @psalm-param Tv $v
                                 *
                                 * @return bool
                                 */
                                function($_k, $v) { return (bool) $v; };

                            foreach ($iterable as $k => $v) {
                                if ($predicate($k, $v)) {
                                    yield $k => $v;
                                }
                            }
                        })();
                    }',
            ],
            'anonymousClassInFunctionStillSeesFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template TF
                     * @param TF $x
                     */
                    function outer($x): object {
                        return new class {
                            /** @param TF $v */
                            public function n($v): void {}
                        };
                    }',
            ],
            'namedFunctionInsideAMethodResolvesSelf' => [
                'code' => '<?php
                    final class C {
                        public static function register(): void {
                            /** @return self */
                            function makeC() { return new C(); }
                        }

                        public function hello(): string { return "hi"; }
                    }

                    C::register();
                    $x = makeC();',
                'assertions' => [
                    '$x===' => 'C',
                ],
            ],
            'anonymousClassInsideATemplatedFunctionSeesItsTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $v
                     * @return T
                     */
                    function f($v) {
                        return (new class {
                            /**
                             * @param T $x
                             * @return T
                             */
                            public function id($x) { return $x; }
                        })->id($v);
                    }',
            ],
            'namedFunctionInsideATemplatedFunctionUsesItsOwnTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function outer($x): void {
                        /**
                         * @template T
                         * @param T $v
                         * @return T
                         */
                        function inner($v) {
                            $c =
                                /**
                                 * @param T $w
                                 * @return T
                                 */
                                fn($w) => $w;

                            return $c($v);
                        }
                    }

                    $a = inner(5);',
                'assertions' => [
                    '$a===' => '5',
                ],
            ],
            'allowClosureParamLowerBoundAndUpperBound' => [
                'code' => '<?php
                    class Foo {}

                    /**
                     * @template TParam as Foo
                     * @psalm-param Closure(TParam): void $func
                     * @psalm-return Closure(TParam): TParam
                     */
                    function takesClosure(callable $func): callable {
                        return
                            /**
                             * @psalm-param TParam $value
                             * @psalm-return TParam
                             */
                            function ($value) use ($func) {
                                $func($value);
                                return $value;
                            };
                    }

                    $value = takesClosure(function(Foo $foo) : void {})(new Foo());',
            ],
            'subtractTemplatedNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $var
                     * @return T
                     */
                    function notNull($var) {
                        if ($var === null) {
                            throw new \InvalidArgumentException("");
                        }

                        return $var;
                    }

                    function takesNullableString(?string $s) : string {
                        return notNull($s);
                    }',
            ],
            'subtractTemplatedInt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|int $var
                     * @return T
                     */
                    function notNull($var) {
                        if (\is_int($var)) {
                            throw new \InvalidArgumentException("");
                        }

                        return $var;
                    }

                    function takesNullableString(string|int $s) : string {
                        return notNull($s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromCallableReturningNullableList' => [
                'code' => '<?php
                    /**
                     * @template TNode
                     * @param callable(): (list<TNode>|null) $fetch
                     * @return list<TNode>
                     */
                    function nullable(callable $fetch): array {
                        return $fetch() ?? [];
                    }

                    /** @var list<int>|null $ints */
                    $ints = null;
                    $a = nullable(fn () => $ints);',
                'assertions' => [
                    '$a' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromNullableListParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T>|null $items
                     * @return list<T>
                     */
                    function fromNullable($items): array {
                        return $items ?? [];
                    }

                    /** @var list<int>|null $ints */
                    $ints = null;
                    $a = fromNullable($ints);',
                'assertions' => [
                    '$a' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromListOrFalseParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T>|false $items
                     * @return list<T>
                     */
                    function fromFalsable($items): array {
                        return $items === false ? [] : $items;
                    }

                    /** @var list<string>|false $strings */
                    $strings = false;
                    $a = fromFalsable($strings);',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromArrayOrFalseParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T>|false $items
                     * @return list<T>
                     */
                    function fromFalsableArray($items): array {
                        return $items === false ? [] : array_values($items);
                    }

                    /** @var array<string, int>|false $map */
                    $map = false;
                    $a = fromFalsableArray($map);',
                'assertions' => [
                    '$a' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromNullableListInConstructor' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Coll {
                        /**
                         * @param list<T>|null $items
                         */
                        public function __construct(public ?array $items = null) {}
                    }

                    /** @var list<int>|null $ints */
                    $ints = null;
                    $a = new Coll($ints);',
                'assertions' => [
                    '$a' => 'Coll<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'subtractArrayFromTemplateUnionWithArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|array $var
                     * @return T
                     */
                    function notArray($var) {
                        if (\is_array($var)) {
                            throw new \InvalidArgumentException("");
                        }

                        return $var;
                    }

                    /** @var array<string>|int $in */
                    $in = 1;
                    $a = notArray($in);',
                'assertions' => [
                    '$a' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inferTemplateFromTemplateOrListUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|list<T> $var
                     * @return list<T>
                     */
                    function toList($var): array {
                        return [];
                    }

                    /** @var int|list<int> $in */
                    $in = 1;
                    $a = toList($in);',
                'assertions' => [
                    '$a' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrListOfItBindsTheItemsOfAListArgumentBesideTheOtherAtoms' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|list<T> $m
                     * @return T
                     */
                    function h(mixed $m): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|array<string, T> $m
                     * @return T
                     */
                    function k(mixed $m): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|null $m
                     * @return T
                     */
                    function n(mixed $m): mixed {
                        throw new Exception();
                    }

                    /** @var list<int>|string $v */
                    $v = [];
                    $e = h($v);

                    /** @var array<string, int>|bool $w */
                    $w = [];
                    $f = k($w);

                    /** @var int|null $x */
                    $x = null;
                    $g = n($x);',
                'assertions' => [
                    '$e===' => 'int|string',
                    '$f===' => 'bool|int',
                    '$g===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrListOfItOrNullBindsTheItemsOfANullableList' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|list<T>|null $value
                     * @return T
                     */
                    function first($value) {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|list<T>|false|null $value
                     * @return list<T>
                     */
                    function wrap($value): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @param T|list<T>|null $value
                     * @return T
                     */
                    function forward($value) {
                        return first($value);
                    }

                    /**
                     * @template T
                     * @param T|null $value
                     * @return T
                     */
                    function notNull($value) {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|null $value
                     * @return T
                     */
                    function forwardNotNull($value) {
                        return notNull($value);
                    }

                    /** @param list<int>|null $ids */
                    function test(?array $ids): void {
                        $first = first($ids);
                        /** @psalm-check-type-exact $first = int */;

                        $wrapped = wrap($ids ?? false);
                        /** @psalm-check-type-exact $wrapped = list<int> */;
                    }',
            ],
            'templateOrListOfItOrNullGivenTheSameTemplateBindsItToo' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param T|list<T>|null $value */
                        public function __construct($value) {}

                        /** @param T|list<int>|null $value */
                        public function with($value): void {
                            $box = new self($value);
                            /** @psalm-check-type-exact $box = Box<T|int> */;
                        }
                    }',
            ],
            'eachTemplateOfAUnionGivenTheSameUnionBindsItself' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     * @param K|V|null $either
                     * @param array<K, V> $map
                     * @return array<K, V>
                     */
                    function fill($either, array $map): array {
                        return count($map) > 2 ? $map : fill($either, $map);
                    }

                    /**
                     * @template K
                     * @template V
                     * @param K|V $either
                     * @return array{K, V}
                     */
                    function split($either): array {
                        $both = split($either);
                        /** @psalm-check-type-exact $both = list{K, V} */;
                        return $both;
                    }',
            ],
            'templateOrContainerOfItBindsTheItemsOfAnUnparameterisedArrayAndTheOtherPart' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @param array<TKey, TValue>|TValue|null $value
                     * @return array<TKey, TValue>
                     */
                    function wrap($value): array {
                        if ($value === null) {
                            return [];
                        }

                        /** @var array<TKey, TValue> */
                        return is_array($value) ? $value : [$value];
                    }

                    /**
                     * @template T
                     * @param T|list<T> $value
                     * @return T
                     */
                    function first($value) {
                        /** @var T */
                        return is_array($value) ? $value[0] : $value;
                    }

                    /**
                     * @param array|string $class
                     * @param list<int>|null $ids
                     */
                    function test($class, $ids): void {
                        $wrapped = wrap($class);
                        /** @psalm-check-type-exact $wrapped = array<array-key, mixed|string> */;

                        $first = first($ids);
                        /** @psalm-check-type-exact $first = int|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedArrayAccess', 'MixedReturnStatement', 'PossiblyUndefinedIntArrayOffset'],
                'php_version' => '8.0',
            ],
            'templateOrContainerOfItBindsEachPartOfAUnionArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Box {
                        /** @param T|list<T> $v */
                        public function __construct(private mixed $v) {}

                        /** @return T|list<T> */
                        public function get(): mixed {
                            return $this->v;
                        }
                    }

                    /**
                     * @template T
                     * @param T|list<list<T>> $m
                     * @return T
                     */
                    function nested(mixed $m): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|list<T> $a
                     * @param T|list<T> $b
                     * @return T
                     */
                    function two(mixed $a, mixed $b): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @template U
                     * @param T|array<U, T> $m
                     * @return array{T, U}
                     */
                    function keyed(mixed $m): array {
                        throw new Exception();
                    }

                    /** @var list<int>|string $v */
                    $v = [];
                    $box = (new Box($v))->get();

                    /** @var list<list<int>>|string $w */
                    $w = [];
                    $n = nested($w);

                    /** @var list<int>|bool $x */
                    $x = [];
                    $t = two($v, $x);

                    /** @var array<string, int>|bool $y */
                    $y = [];
                    $k = keyed($y);',
                'assertions' => [
                    '$box===' => 'int|list<int|string>|string',
                    '$n===' => 'int|string',
                    '$t===' => 'bool|int|string',
                    '$k===' => 'list{bool|int, string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrGenericObjectOfItBindsEachPartOfAUnionArgument' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Task {}

                    /** @implements Task<string> */
                    final class StringTask implements Task {}

                    /**
                     * @template T
                     * @param list<Task<T>|T> $items
                     * @return list<T>
                     */
                    function run(array $items): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @param T|Task<T> $item
                     * @return T
                     */
                    function runOne(mixed $item): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param Task<Task<T>|T> $item
                     * @return T
                     */
                    function runNested(Task $item): mixed {
                        throw new Exception();
                    }

                    final class Runner {
                        /**
                         * @template T
                         * @param list<Task<T>|T> $items
                         * @return list<T>
                         */
                        public function run(array $items): array {
                            return [];
                        }

                        /**
                         * @template T
                         * @param Task<T>|T $item
                         * @return T
                         */
                        public static function runOne(mixed $item): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @param Task<string> $name
                     * @param Task<string>|int $either
                     * @param Task<Task<string>|int> $nested
                     * @param Task<never> $never
                     */
                    function test(Task $name, Task|int $either, Task $nested, Task $never): void {
                        $before = run([$name, 12]);
                        /** @psalm-check-type-exact $before = list<12|string> */;

                        $after = run([12, $name]);
                        /** @psalm-check-type-exact $after = list<12|string> */;

                        $subclass = run([12, new StringTask()]);
                        /** @psalm-check-type-exact $subclass = list<12|string> */;

                        $only_tasks = run([$name, new StringTask()]);
                        /** @psalm-check-type-exact $only_tasks = list<string> */;

                        $with_never = run([12, $never]);
                        /** @psalm-check-type-exact $with_never = list<12> */;

                        $one = runOne($either);
                        /** @psalm-check-type-exact $one = int|string */;

                        $deep = runNested($nested);
                        /** @psalm-check-type-exact $deep = int|string */;

                        $from_method = (new Runner())->run([12, $name]);
                        /** @psalm-check-type-exact $from_method = list<12|string> */;

                        $from_static_method = Runner::runOne($either);
                        /** @psalm-check-type-exact $from_static_method = int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrGenericObjectOfItDoesNotBindTheObjectsTheGenericOneTakes' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Task {}

                    /** @implements Task<int> */
                    final class IntTask implements Task {}

                    final class Runner {
                        /**
                         * @template T
                         * @param list<Task<T>|T> $items
                         * @return list<T>
                         */
                        public function run(array $items): array {
                            return [];
                        }

                        /**
                         * @template T
                         * @param Task<T>|T $item
                         * @return T
                         */
                        public static function runOne(mixed $item): mixed {
                            throw new Exception();
                        }
                    }

                    /** @return Task<int> */
                    function task(): Task {
                        return new IntTask();
                    }

                    /** @return Task<int>|IntTask|string */
                    function taskOrString(): Task|string {
                        return new IntTask();
                    }

                    $list = (new Runner())->run([task(), new IntTask()]);
                    $list_with_string = (new Runner())->run([task(), new IntTask(), "a"]);
                    $list_with_int = (new Runner())->run([task(), new IntTask(), 1]);
                    $one = Runner::runOne(taskOrString());',
                'assertions' => [
                    '$list===' => 'list<int>',
                    '$list_with_string===' => "list<'a'|int>",
                    '$list_with_int===' => 'list<int>',
                    '$one===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureCallableOrIterableAloneBesideTheBareTemplateOfAMethod' => [
                'code' => '<?php
                    final class Record {}

                    /** @template TValue */
                    final class Coll
                    {
                        /**
                         * @param (callable(TValue): bool)|TValue $key
                         * @return TValue
                         */
                        public function find(mixed $key): mixed {
                            throw new Exception();
                        }

                        /**
                         * @param iterable<TValue>|TValue $items
                         * @return static<TValue>
                         */
                        public function with(mixed $items): static {
                            throw new Exception();
                        }

                        /**
                         * @template T
                         * @param T|(Closure(): T) $v
                         * @return T
                         */
                        public function value(mixed $v): mixed {
                            throw new Exception();
                        }
                    }

                    final class Plain
                    {
                        /**
                         * @template T
                         * @param (Closure(): T)|T $v
                         * @return T
                         */
                        public function value(mixed $v): mixed {
                            throw new Exception();
                        }
                    }

                    /**
                     * @param Coll<Record> $records
                     * @param Closure(Record): bool $closure
                     * @param callable(Record): bool $callable
                     * @param list<Record> $list
                     * @param Closure(): int $lazy
                     */
                    function run(Coll $records, Closure $closure, callable $callable, array $list, Closure $lazy, Plain $plain): void {
                        $_byClosure = $records->find($closure);
                        /** @psalm-check-type-exact $_byClosure = Record */
                        $_byCallable = $records->find($callable);
                        /** @psalm-check-type-exact $_byCallable = Record */
                        $_withList = $records->with($list);
                        /** @psalm-check-type-exact $_withList = Coll<Record> */
                        $_generic = $records->value($lazy);
                        /** @psalm-check-type-exact $_generic = int */
                        $_plain = $plain->value($lazy);
                        /** @psalm-check-type-exact $_plain = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrGenericObjectOrAnotherContainerOfItBindsWhatEachHolds' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Task {}

                    /**
                     * @template T
                     * @param Task<T>|iterable<T>|T $item
                     * @return T
                     */
                    function orIterable(mixed $item): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param Task<T>|(Closure(): T)|T $item
                     * @return T
                     */
                    function orClosure(mixed $item): mixed {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param Task<T>|list<T>|T $item
                     * @return T
                     */
                    function orList(mixed $item): mixed {
                        throw new Exception();
                    }

                    /** @return Task<string>|list<int> */
                    function taskOrList(): Task|array {
                        return [];
                    }

                    /** @return Task<string>|(Closure(): float) */
                    function taskOrClosure(): Task|Closure {
                        return static fn(): float => 1.5;
                    }

                    /** @return Task<string>|list<int>|bool */
                    function taskOrListOrBool(): Task|array|bool {
                        return [];
                    }

                    $iterable = orIterable(taskOrList());
                    $closure = orClosure(taskOrClosure());
                    $list = orList(taskOrListOrBool());',
                'assertions' => [
                    '$iterable===' => 'int|string',
                    '$closure===' => 'float|string',
                    '$list===' => 'bool|int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'invariantGenericObjectPinsTheTemplateBesideASubtypeOfItsArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /**
                     * @template T
                     * @param list<Box<T>|T> $items
                     * @return T
                     */
                    function run(array $items): mixed {
                        throw new Exception();
                    }

                    /** @return Box<Countable> */
                    function box(): Box {
                        throw new Exception();
                    }

                    $value = run([box(), new ArrayObject([1])]);',
                'assertions' => [
                    '$value===' => 'Countable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrIterableOrClosureOfItKeepsWhatTheBareTemplateTakes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|iterable<T> $items
                     * @return list<T>
                     */
                    function toList(mixed $items): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @param list<(Closure(): T)|T> $items
                     * @return list<T>
                     */
                    function resolve(array $items): array {
                        return [];
                    }

                    final class Resolver {
                        /**
                         * @template T
                         * @param list<(Closure(): T)|T> $items
                         * @return list<T>
                         */
                        public static function statically(array $items): array {
                            return [];
                        }

                        /**
                         * @template T
                         * @param T|iterable<T> $items
                         * @return list<T>
                         */
                        public function toList(mixed $items): array {
                            return [];
                        }
                    }

                    /**
                     * @template T
                     * @param iterable<T>|T $items
                     * @return T
                     */
                    function first(mixed $items): mixed {
                        throw new Exception();
                    }

                    function empty_input(): void {
                        $empty = first([]);
                        /** @psalm-check-type-exact $empty = array<never, never> */;
                    }

                    /** @return list<string>|int */
                    function listOrInt(): array|int {
                        return 1;
                    }

                    /** @return Closure(): string */
                    function name(): Closure {
                        return static fn(): string => "a";
                    }

                    $iterable = toList(listOrInt());
                    $method = (new Resolver())->toList(listOrInt());
                    $closure = resolve([12, name()]);
                    $reversed = resolve([name(), 12]);
                    $static = Resolver::statically([12, name()]);
                    $only_closures = resolve([name()]);
                    $only_iterables = toList([1, 2]);
                    $required_param = resolve([12, static fn(int $i): int => $i]);',
                'assertions' => [
                    '$iterable===' => 'list<int|string>',
                    '$method===' => 'list<int|string>',
                    '$closure===' => 'list<12|string>',
                    '$reversed===' => 'list<12|string>',
                    '$static===' => 'list<12|string>',
                    '$only_closures===' => 'list<string>',
                    '$only_iterables===' => 'list<1|2>',
                    '$required_param===' => 'list<12|Closure[pure](int):int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrStringTakesTheObjectsThatHaveAToString' => [
                'code' => '<?php
                    /**
                     * @template T of Throwable
                     * @param T|string|Closure(): T $e
                     * @return T
                     */
                    function resolve($e): Throwable {
                        throw $e instanceof Throwable ? $e : new Exception();
                    }

                    /**
                     * @template T of Throwable
                     * @param T|string|iterable<T> $e
                     * @return T
                     */
                    function first($e): Throwable {
                        throw $e instanceof Throwable ? $e : new Exception();
                    }

                    /**
                     * @template T of object
                     * @param T|string $o
                     * @return T
                     */
                    function objectOf($o): object {
                        return is_object($o) ? $o : throw new Exception();
                    }

                    /**
                     * @template T of object
                     * @param class-string<T>|T|string $o
                     * @return T
                     */
                    function make($o): object {
                        return is_object($o) ? $o : throw new Exception();
                    }

                    /**
                     * @template T
                     * @param T|scalar $v
                     * @return T
                     */
                    function notScalar($v) {
                        throw new Exception();
                    }

                    /**
                     * @param RuntimeException|Closure(): RuntimeException $same
                     * @param RuntimeException|Closure(): LogicException $closure
                     * @param RuntimeException|list<LogicException> $list
                     * @param RuntimeException|ArrayObject<int, int> $object
                     * @param RuntimeException|class-string<LogicException> $class
                     */
                    function run($same, $closure, $list, $object, $class): void {
                        $a = resolve($same);
                        /** @psalm-check-type-exact $a = RuntimeException */;
                        $b = resolve($closure);
                        /** @psalm-check-type-exact $b = LogicException|RuntimeException */;
                        $c = first($list);
                        /** @psalm-check-type-exact $c = LogicException|RuntimeException */;
                        $d = objectOf($object);
                        /** @psalm-check-type-exact $d = ArrayObject<int, int>|RuntimeException */;
                        $e = make($class);
                        /** @psalm-check-type-exact $e = LogicException|RuntimeException */;
                        $f = notScalar($object);
                        /** @psalm-check-type-exact $f = ArrayObject<int, int>|RuntimeException */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrCallableOfItKeepsAStringThatIsNotKnownToBeCallable' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param (callable(): T)|T $item
                     * @return T
                     */
                    function resolve(mixed $item): mixed {
                        throw new Exception();
                    }

                    /** @param string|int $value */
                    function run(string|int $value): void {
                        $resolved = resolve($value);
                        /** @psalm-check-type-exact $resolved = int|string */;
                    }

                    $name = resolve("strlen");

                    /**
                     * @param callable-string|int $string
                     * @param callable-array|int $array
                     * @param callable-object|int $object
                     */
                    function keep($string, $array, $object): void {
                        $a = resolve($string);
                        /** @psalm-check-type-exact $a = callable-string|int */;
                        $b = resolve($array);
                        /** @psalm-check-type-exact $b = callable-array|int */;
                        $c = resolve($object);
                        /** @psalm-check-type-exact $c = callable-object|int */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateOrContainerOfItBindsEachPartOfAUnionArgumentAfterAnotherArgumentBoundIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $first
                     * @param T|list<T> $rest
                     * @return list<T>
                     */
                    function gather($first, $rest): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @param T|list<T> $rest
                     * @param T $last
                     * @return list<T>
                     */
                    function gatherLast($rest, $last): array {
                        return [];
                    }

                    /** @return list<int>|string */
                    function intsOrString() {
                        return "s";
                    }

                    $first = gather(1.5, intsOrString());
                    $last = gatherLast(intsOrString(), 1.5);',
                'assertions' => [
                    '$first===' => 'list<float(1.5)|int|string>',
                    '$last===' => 'list<float(1.5)|int|string>',
                ],
            ],
            'keepScalarBoundsForTemplateOrListUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|list<T> $var
                     * @return list<T>
                     */
                    function toList($var): array {
                        return [];
                    }

                    /** @var int|string|list<int> $in */
                    $in = 1;
                    $a = toList($in);',
                'assertions' => [
                    '$a' => 'list<int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keepScalarBoundsForTemplateOrKeyedArrayUnion' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|array<string, T> $var
                     * @return list<T>
                     */
                    function toList($var): array {
                        return [];
                    }

                    /** @var int|string|array<string, int> $in */
                    $in = 1;
                    $a = toList($in);',
                'assertions' => [
                    '$a' => 'list<int|string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateChildClass' => [
                'code' => '<?php
                    /** @template T */
                    class Collection {
                        /**
                         * @param T $t
                         */
                        private function add($t) : void {}

                        /**
                         * @template TChild as T
                         * @param TChild $default
                         *
                         * @return TChild
                         */
                        public function get($default)
                        {
                            $this->add($default);

                            return $default;
                        }
                    }',
            ],
            'isArrayCheckOnTemplated' => [
                'code' => '<?php
                    /**
                     * @template TIterable of iterable
                     */
                    function toList(iterable $iterable): void {
                        if (is_array($iterable)) {}
                    }',
            ],
            'transformNestedTemplateWherePossible' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @template TArray of non-empty-array<TValue>
                     * @param TArray $arr
                     * @return TValue
                     */
                    function toList(array $arr): array {
                        return reset($arr);
                    }',
            ],
            'callTemplatedFunctionWithTemplatedClassString' => [
                'code' => '<?php
                    /**
                     * @template Ta of object
                     * @psalm-param Ta $obj
                     * @return Ta
                     */
                    function a(string $str, object $obj) {
                        $class = get_class($obj);
                        return deserialize_object($str, $class);
                    }

                    /**
                     * @psalm-template Tb
                     * @psalm-param class-string<Tb> $type
                     * @psalm-return Tb
                     * @psalm-suppress InvalidReturnType
                     */
                    function deserialize_object(string $data, string $type) {}',
            ],
            'arrayKeyInTemplateOfArrayKey' => [
                'code' => '<?php

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @template TNewKey of array-key
                     * @template TNewValue
                     * @psalm-param iterable<TKey, TValue> $iterable
                     * @psalm-param callable(TKey): iterable<TNewKey, TNewValue> $mapper
                     * @psalm-return \Generator<TNewKey, TNewValue>
                     */
                    function map(iterable $iterable, callable $mapper): Generator
                    {
                        foreach ($iterable as $key => $_) {
                            yield from $mapper($key);
                        }
                    }

                    /**
                     * @psalm-return iterable<array-key, \stdClass>
                     */
                    function iter(): iterable
                    {
                        return [];
                    }

                    /**
                     * @template TKey of array-key
                     * @psalm-param TKey $key
                     * @psalm-return Generator<TKey, string>
                     */
                    function mapper($key): Generator
                    {
                        yield $key => "a";
                    }

                    map(iter(), "mapper");',
            ],
            'keysOfAnIterableOfATemplateNarrowedToAnArray' => [
                'code' => '<?php
                    /**
                     * @template Tk of array-key
                     * @template Tv
                     * @param iterable<Tk, Tv> $iterable
                     * @return list<Tk>
                     */
                    function keys(iterable $iterable): array
                    {
                        if (is_array($iterable)) {
                            return array_keys($iterable);
                        }

                        $result = [];
                        foreach ($iterable as $k => $_v) {
                            $result[] = $k;
                        }

                        return $result;
                    }',
            ],
            'dontScreamForArithmeticsOnIntTemplates' => [
                'code' => '<?php

                    /**
                     * @template T of int|string
                     * @param T $p
                     */
                    function foo($p): void {
                        if (is_int($p)) {
                            $q = $p - 1;
                        }
                    }',
            ],
            'dontScreamForArithmeticsOnFloatTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of ?float
                     * @param T $p
                     * @return (T is null ? null : float)
                     */
                    function foo(?float $p): ?float
                    {
                        if ($p === null) {
                            return null;
                        }
                        return $p - 1;
                    }',
            ],
            'literalIsAlwaysContainedInString' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Norm
                    {
                        /**
                         * @param T $input
                         * @return T
                         */
                        public function normalize(mixed $input): mixed;
                    }

                    /**
                     * @implements Norm<string>
                     */
                    class StringNorm implements Norm
                    {
                        public function normalize(mixed $input): mixed
                        {
                            return strtolower($input);
                        }
                    }

                    /**
                     * @template TNorm
                     *
                     * @param TNorm $value
                     * @param Norm<TNorm> $n
                     */
                    function normalizeField(mixed $value, Norm $n): void
                    {
                        $n->normalize($value);
                    }

                    normalizeField("foo", new StringNorm());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateWithCommentAfterSimpleType' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     *
                     * lorem ipsumm
                     *
                     * @param T $t
                     */
                    function foo(string $t): string
                    {
                        return $t;
                    }',
            ],
            'templateNarrowedWithinABoundHoldingAnotherTemplateIsStillTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template U of float
                     * @template T of U|int
                     * @param T $i
                     * @return T
                     */
                    function notFloat($i) {
                        if (is_float($i)) {
                            throw new RuntimeException();
                        }

                        return $i;
                    }

                    /**
                     * @template U of float
                     * @template V of string
                     * @template T of U|V
                     * @param T $i
                     * @return T
                     */
                    function twoTemplates($i) {
                        if (is_float($i)) {
                            throw new RuntimeException();
                        }

                        return $i;
                    }

                    /**
                     * @template U of float
                     */
                    final class Box {
                        /**
                         * @template T of U|int
                         * @param T $i
                         * @return T
                         */
                        public function notFloat($i) {
                            if (is_float($i)) {
                                throw new RuntimeException();
                            }

                            return $i;
                        }
                    }',
            ],
            'templateIntersectedWithAnInterfaceIsStillTheTemplate' => [
                'code' => '<?php
                    interface Left {}
                    interface Right {}
                    interface Marker {}

                    /**
                     * @template U of Left
                     * @template T of U|Right
                     */
                    final class C {
                        /**
                         * @param T&Marker $x
                         * @return T
                         */
                        public function f($x) {
                            return $x;
                        }
                    }',
            ],
            'templateOfAParamTypedAsAUnionOfTemplatesMatchesTheConditionalReturn' => [
                'code' => '<?php
                    /**
                     * @template-covariant TValue
                     * @template-covariant TReason
                     */
                    interface PromiseInterface {}

                    /**
                     * @template-covariant TValue
                     * @template-covariant TReason
                     * @implements PromiseInterface<TValue, TReason>
                     */
                    final class FulfilledPromise implements PromiseInterface {
                        /** @param TValue $value */
                        public function __construct(public readonly mixed $value) {}
                    }

                    /**
                     * @template TValue
                     * @template TPromise of PromiseInterface<mixed, mixed> = PromiseInterface<mixed, mixed>
                     * @param TValue|TPromise $value
                     * @return ($value is PromiseInterface ? TPromise : FulfilledPromise<TValue, never>)
                     */
                    function promiseFor($value): PromiseInterface {
                        if ($value instanceof PromiseInterface) {
                            return $value;
                        }

                        return new FulfilledPromise($value);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeWithNestedTemplates' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     */
                    interface AType {}

                    /**
                     * @template T of object
                     * @template B of AType<T>
                     */
                    final class BType {}

                    /**
                     * @param BType<object, AType<object>> $_value
                     */
                    function test1(BType $_value): void {}

                    /**
                     * @param BType<stdClass, AType<stdClass>> $_value
                     */
                    function test2(BType $_value): void {}',
            ],
            'staticIssue' => [
                'code' => '<?php

                    /**
                     * @template TTKey as array-key
                     * @template TTValue
                     *
                     * @psalm-consistent-constructor
                     * @psalm-consistent-templates
                     */
                    final class a {

                        /**
                         * @var array<TTKey, TTValue>
                         */
                        protected array $array = [];

                        /**
                         * Constructor
                         *
                         * @param array<TTKey, TTValue> $array
                         */
                        public function __construct(array $array = []) {
                            $this->array = $array;
                        }

                        /**
                         * @template TNewValue
                         * @param TNewValue $item
                         *
                         * @psalm-self-out a<TTKey|int, TTValue|TNewValue>
                         * @return self<TTKey|int, TTValue|TNewValue>
                         */
                        public function add($item): self {
                            /** @var self<TTKey|int, TTValue|TNewValue> $this */
                            $this->array[] = $item;
                            return $this;
                        }

                        /**
                         * @template TRet as list<int|string|float>
                         * @param callable(TTValue, TTKey): TRet $func
                         *
                         * @return self<TTKey, TTValue>
                         */
                        public function sortByArr(callable $func, int $order = -1): self {
                            return new self($this->array);
                        }
                    }


                    class FilterBase {
                        public function setId(): static {
                            return $this;
                        }
                    }

                    class FilterControls extends FilterBase {
                    }


                    $list = new a();
                    $list->add(
                        (new FilterControls())->setId(),
                    );

                    $test = $list->sortByArr(
                        /**
                         * @return list{0: int, 1: int}
                         */
                        static fn ($item): array => [spl_object_id($item), spl_object_id($item)],
                        1,
                    );',
            ],
            'instanceofNarrowsTemplateBound' => [
                'code' => '<?php
                    abstract class NodeB {}
                    class NullableTypeB extends NodeB {
                        public NodeB $type;
                        public function __construct(NodeB $t) { $this->type = $t; }
                    }

                    class ResolverB {
                        /**
                         * @template T of NodeB|null
                         * @param T $node
                         * @return T
                         */
                        private function resolveType(?NodeB $node): ?NodeB
                        {
                            if ($node instanceof NullableTypeB) {
                                $node->type = $node->type;
                                return $node;
                            }
                            return $node;
                        }
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByUnion' => [
                'code' => '<?php
                    interface HasName { public function getName(): string; }
                    class Plain {}
                    final class Named implements HasName {
                        public function getName(): string { return "named"; }
                    }

                    function takesHasName(HasName $named): void {}

                    /**
                     * @template T of Plain|Named
                     * @param T $value
                     * @return T
                     */
                    function narrow($value) {
                        if ($value instanceof HasName) {
                            echo $value->getName();
                            takesHasName($value);
                            return $value;
                        }

                        return $value;
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByTemplateBoundedByUnion' => [
                'code' => '<?php
                    interface HasName { public function getName(): string; }
                    class Plain {}
                    final class Named implements HasName {
                        public function getName(): string { return "named"; }
                    }

                    /**
                     * @template U of Plain|Named
                     * @template T of U
                     * @param T $value
                     */
                    function narrow($value): string {
                        if ($value instanceof HasName) {
                            return $value->getName();
                        }

                        return "";
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByUnionOfClassesWithoutTheInterface' => [
                'code' => '<?php
                    interface HasName {}
                    class Plain {
                        public function plain(): void {}
                    }
                    final class Anonymous {}

                    /**
                     * @template T of Plain|Anonymous
                     * @param T $value
                     * @return T
                     */
                    function narrow($value) {
                        if ($value instanceof HasName) {
                            $value->plain();
                        }

                        return $value;
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByUnionOfClassesAndTypesThatAreNoObjects' => [
                'code' => '<?php
                    interface HasName {}
                    class Plain {
                        public function plain(): void {}
                    }
                    final class Anonymous {}

                    /**
                     * @template T of Plain|Anonymous|array<string, int>|int|null
                     * @param T $value
                     */
                    function narrow($value): void {
                        if ($value instanceof HasName) {
                            $value->plain();
                        }
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByUnionOfClassesAndTemplateThatIsNoObject' => [
                'code' => '<?php
                    interface HasName {}
                    class Plain {
                        public function plain(): void {}
                    }
                    final class Anonymous {}

                    /**
                     * @template V of Anonymous|array<string, int>
                     * @template T of Plain|V
                     * @param T $value
                     * @param V $other
                     */
                    function narrow($value, $other): void {
                        if ($value instanceof HasName) {
                            $value->plain();
                        }
                    }',
            ],
            'instanceofInterfaceNarrowsTemplateBoundedByTemplateBoundedByUnionOfClassesWithoutTheInterface' => [
                'code' => '<?php
                    interface HasName {}
                    class Plain {
                        public function plain(): void {}
                    }
                    final class Anonymous {}

                    /**
                     * @template U of Plain|Anonymous
                     * @template T of U
                     * @param T $value
                     */
                    function narrow($value): void {
                        if ($value instanceof HasName) {
                            $value->plain();
                        }
                    }',
            ],
            'staticCallClosureTemplateBinding' => [
                'code' => '<?php
                    final class Runner {
                        /**
                         * @template T
                         * @param callable():T $f
                         * @return T
                         */
                        public static function run(callable $f) {
                            try {
                                return $f();
                            } finally {
                                error_reporting();
                            }
                        }
                    }
                    function compute(): string {
                        return "x";
                    }
                    function g(): bool {
                        $r = Runner::run(function (): ?string {
                            try {
                                return compute();
                            } catch (Throwable $_e) {
                                return null;
                            }
                        });

                        if (null === $r) {
                            return false;
                        }

                        return $r !== \'\';
                    }',
            ],
            'templateBoundPropertyPathInBooleanChain' => [
                'code' => '<?php
                    interface TypeNode {}
                    class ClassConstantNode implements TypeNode {
                        public function __construct(public string $fq_classlike_name) {}
                    }
                    class ClassStringNode implements TypeNode {
                        public function __construct(public string $as = "object") {}
                    }

                    abstract class NodeVisitor {
                        /**
                         * @template T as TypeNode
                         * @param T $type
                         * @param-out TypeNode $type
                         */
                        abstract protected function enterNode(TypeNode &$type): ?int;
                    }

                    final class ClasslikeReplacer extends NodeVisitor {
                        private string $old = "x";

                        protected function enterNode(TypeNode &$type): ?int {
                            if ($type instanceof ClassConstantNode) {
                                if (strtolower($type->fq_classlike_name) === $this->old) {
                                    $type = new ClassConstantNode("y");
                                }
                            } elseif ($type instanceof ClassStringNode) {
                                if ($type->as !== "object" && strtolower($type->as) === $this->old) {
                                    $type = new ClassStringNode("y");
                                }
                            }
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionTemplateDefaultForTemplateTheCallDoesNotInfer' => [
                'code' => '<?php
                    /**
                     * @template TD = never
                     * @param (callable(): TD)|null $d
                     * @return string|TD
                     */
                    function get(?callable $d = null) {
                        return "";
                    }

                    /**
                     * @template T of bool = true
                     * @param T $v
                     * @return T
                     */
                    function flag(bool $v = true): bool {
                        return $v;
                    }

                    /**
                     * @template T = int
                     * @return list<T>
                     */
                    function emptyListWithDefault(): array {
                        return [];
                    }

                    /**
                     * @template T
                     * @return list<T>
                     */
                    function emptyList(): array {
                        return [];
                    }

                    /** @var mixed $m */
                    $m = null;

                    $omitted = get();
                    $null = get(null);
                    $int = get(fn(): int => 1);
                    $mixed = get(fn(): mixed => $m);
                    $flag = flag();
                    $with_default = emptyListWithDefault();
                    $without_default = emptyList();',
                'assertions' => [
                    '$omitted===' => 'string',
                    '$null===' => 'string',
                    '$int===' => '1|string',
                    '$mixed===' => 'mixed',
                    '$flag===' => 'true',
                    '$with_default===' => 'list<int>',
                    '$without_default===' => 'array<never, never>',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateTheCallDoesNotInferIsItsBoundWhenTheBoundUsesInferredTemplates' => [
                'code' => '<?php
                    /**
                     * @template A of object
                     * @template B of A
                     * @param A $a
                     * @return list<B>
                     */
                    function subtypes(object $a): array {
                        return [];
                    }

                    /**
                     * @template TVal of value-of<TArr>
                     * @template TArr of array<string, int>
                     * @param TArr $arr
                     * @return list<TVal>
                     */
                    function values(array $arr): array {
                        return [];
                    }

                    /**
                     * @template TArr of array<string, int>
                     * @template TKey of key-of<TArr>
                     * @template TOut = list<TKey>
                     * @param TArr $arr
                     * @return TOut
                     */
                    function defaultUsingBound(array $arr) {
                        throw new Exception();
                    }

                    /**
                     * @template T of object = stdClass
                     * @template U of T
                     * @return list<U>
                     */
                    function boundUsingUninferredDefault(): array {
                        return [];
                    }

                    $subtypes = subtypes(new stdClass());
                    $values = values(["a" => 1, "b" => 2]);
                    $default_using_bound = defaultUsingBound(["a" => 1]);
                    $bound_using_uninferred_default = boundUsingUninferredDefault();',
                'assertions' => [
                    '$subtypes===' => 'list<stdClass>',
                    '$values===' => 'list<1|2>',
                    '$default_using_bound===' => "list<'a'>",
                    '$bound_using_uninferred_default===' => 'array<never, never>',
                ],
            ],
            'functionTemplateBoundUsingTemplateDeclaredWithAnotherTagPrefix' => [
                'code' => '<?php
                    final class Foo {}

                    /**
                     * @psalm-template T of object
                     * @template U of T
                     * @param U $value
                     * @return U
                     */
                    function same(object $value): object {
                        return $value;
                    }

                    $foo = same(new Foo());',
                'assertions' => [
                    '$foo===' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionTemplateDefaultNamingEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U = list<T>
                     * @param T $t
                     * @param (callable(T): U)|null $cb
                     * @return U
                     */
                    function wrap(mixed $t, ?callable $cb = null): mixed {
                        throw new Exception();
                    }

                    $default = wrap(1);
                    $inferred = wrap("s", fn(string $s): bool => true);',
                'assertions' => [
                    '$default===' => 'list<1>',
                    '$inferred===' => 'true',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionTemplateDefaultYieldsToArgumentEvidence' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template R = T
                     * @param list<T> $list
                     * @param (callable(T): R)|null $f
                     * @return list<R>
                     */
                    function mapOr(array $list, ?callable $f = null): array {
                        throw new Exception();
                    }

                    /**
                     * @template T = string
                     * @param callable(T): void $cb
                     * @return T
                     */
                    function fromCallbackParam(callable $cb): mixed {
                        throw new Exception();
                    }

                    $default = mapOr([1, 2]);
                    $null = mapOr([1, 2], null);
                    $closure = mapOr([1, 2], fn($x) => [$x]);
                    $upper_bound = fromCallbackParam(function (int $i): void {});',
                'assertions' => [
                    '$default===' => 'list<1|2>',
                    '$null===' => 'list<1|2>',
                    '$closure===' => 'list<list{1|2}>',
                    '$upper_bound===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableOfFunctionWithTemplateDefault' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @return list<T>
                     */
                    function emptyListWithDefault(): array {
                        return [];
                    }

                    $callable = emptyListWithDefault(...);',
                'assertions' => [
                    '$callable===' => 'Closure[impure]<T = int>():list<T>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateDefaultIsNotUsedForAnArgumentWithoutTemplateInformation' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @param callable(): T $c
                     * @return T
                     */
                    function callIt(callable $c): mixed {
                        return $c();
                    }

                    /**
                     * @psalm-mutable
                     * @template V
                     */
                    final class Coll {
                        /** @var list<V> */
                        public array $items = [];
                    }

                    /**
                     * @template T = int
                     * @param Coll<T> $c
                     * @return T
                     */
                    function first(Coll $c): mixed {
                        return $c->items[0];
                    }

                    /**
                     * @psalm-mutable
                     * @template T
                     */
                    interface Promise {
                        /**
                         * @psalm-impure
                         * @template TResult = T
                         * @param (callable(T): TResult)|null $f
                         * @return Promise<TResult>
                         */
                        public function then(?callable $f = null): Promise;
                    }

                    /** @var callable $callable */
                    $callable = null;
                    /** @var Coll $bare */
                    $bare = new Coll();
                    /** @var Promise<int> $promise */
                    $promise = null;

                    $called = callIt($callable);
                    $first = first($bare);
                    $then = $promise->then($callable);',
                'assertions' => [
                    '$called===' => 'mixed',
                    '$first===' => 'mixed',
                    '$then===' => 'Promise<mixed>',
                ],
                'ignored_issues' => ['MixedArgumentTypeCoercion', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateDefaultsFollowTheDeclarationOrderAcrossTagForms' => [
                'code' => '<?php
                    /**
                     * @psalm-template T = int
                     * @template U = list<T>
                     * @return U
                     */
                    function f(): mixed {
                        throw new Exception();
                    }

                    final class C {
                        /**
                         * @phpstan-template T = string
                         * @template U = array{T}
                         * @return U
                         */
                        public static function m(): mixed {
                            throw new Exception();
                        }
                    }

                    $function = f();
                    $method = C::m();',
                'assertions' => [
                    '$function===' => 'list<int>',
                    '$method===' => 'list{string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateDefaultNeedsEveryArgumentForTheTemplateToNameNone' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @param (callable(): T)|null $a
                     * @param (callable(): T)|null $b
                     * @return T
                     */
                    function two(?callable $a, ?callable $b): mixed {
                        throw new Exception();
                    }

                    /** @var callable $callable */
                    $callable = null;

                    $nulls = two(null, null);
                    $null_then_bare = two(null, $callable);
                    $bare_then_null = two($callable, null);',
                'assertions' => [
                    '$nulls===' => 'int',
                    '$null_then_bare===' => 'mixed',
                    '$bare_then_null===' => 'mixed',
                ],
                'ignored_issues' => ['MixedArgumentTypeCoercion', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateDefaultIgnoresWhatAnArgumentSaysAboutOtherTemplates' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @template U
                     * @param (callable(): T)|list<U> $value
                     * @return array{T, U}
                     */
                    function select(callable|array $value): array {
                        throw new Exception();
                    }

                    $selected = select([true]);',
                'assertions' => [
                    '$selected===' => 'list{int, true}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateDefaultNeedsAnArgumentThatCannotBeForTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @template U
                     * @param (callable(): T)|U $value
                     * @return T
                     */
                    function either(mixed $value): mixed {
                        throw new Exception();
                    }

                    /** @var callable $callable */
                    $callable = null;
                    /** @var mixed $mixed */
                    $mixed = null;
                    /** @var Closure|int $closure_or_int */
                    $closure_or_int = null;

                    $from_callable = either($callable);
                    $from_mixed = either($mixed);
                    $from_int = either(5);
                    $from_closure_or_int = either($closure_or_int);',
                'assertions' => [
                    '$from_callable===' => 'mixed',
                    '$from_mixed===' => 'mixed',
                    '$from_int===' => 'int',
                    '$from_closure_or_int===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'templateDefaultsFollowTheDeclarationOrderWhenAPrefixedTagComesLater' => [
                'code' => '<?php
                    /**
                     * @template T = int
                     * @psalm-template U = list<T>
                     * @return U
                     */
                    function f(): mixed {
                        throw new Exception();
                    }

                    $value = f();',
                'assertions' => [
                    '$value===' => 'list<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateDefaultUsingKeyOfAnEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of array-key = key-of<T>
                     * @param T $array
                     * @param (callable(): K)|null $pick
                     * @return K
                     */
                    function firstKey(array $array, ?callable $pick = null): int|string {
                        throw new Exception();
                    }

                    $key = firstKey(["x" => 1]);',
                'assertions' => [
                    '$key===' => '\'x\'',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateDefaultNamingParent' => [
                'code' => '<?php
                    class Par {}

                    final class Child extends Par {
                        /**
                         * @template R of Par = parent
                         * @return R
                         */
                        public function make(): Par {
                            throw new Exception();
                        }
                    }

                    $made = (new Child())->make();',
                'assertions' => [
                    '$made===' => 'Par',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classStringTemplateAcceptsChildOfListenerBound' => [
                'code' => '<?php
                    class Event {}
                    abstract class ARemoteWipeEvent extends Event {}
                    class RemoteWipeStarted extends ARemoteWipeEvent {}

                    /**
                     * @template T of Event
                     */
                    interface IEventListener {
                        /** @param T $event */
                        public function handle(Event $event): void;
                    }

                    /**
                     * @implements IEventListener<ARemoteWipeEvent>
                     */
                    class RemoteWipeListener implements IEventListener {
                        public function handle(Event $event): void {}
                    }

                    /**
                     * @template T of Event
                     * @param class-string<T> $eventName
                     * @param class-string<IEventListener<T>> $className
                     */
                    function addListener(string $eventName, string $className): void {}

                    addListener(RemoteWipeStarted::class, RemoteWipeListener::class);',
            ],
            'classStringOfGenericInterfaceGivenALiteralClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @implements Box<int> */
                    class IntBox implements Box {}

                    /**
                     * @template U
                     * @implements Box<U>
                     */
                    class AnyBox implements Box {}

                    /**
                     * @template V of DateTimeInterface
                     * @implements Box<V>
                     */
                    class DateBox implements Box {}

                    /**
                     * @template T
                     * @param class-string<Box<T>> $class
                     * @return T
                     */
                    function make(string $class) {
                        throw new Exception();
                    }

                    $int = make(IntBox::class);
                    $any = make(AnyBox::class);
                    $box = make(Box::class);
                    $date = make(DateBox::class);

                    /**
                     * @template K
                     * @template V
                     */
                    interface Pair {}

                    /**
                     * @template U
                     * @implements Pair<int, U>
                     */
                    class IntPair implements Pair {}

                    /**
                     * @template K
                     * @template V
                     * @param class-string<Pair<K, V>> $class
                     * @return K
                     */
                    function makeKey(string $class) {
                        throw new Exception();
                    }

                    $key = makeKey(IntPair::class);',
                'assertions' => [
                    '$int===' => 'int',
                    '$any===' => 'mixed',
                    '$box===' => 'mixed',
                    '$date===' => 'DateTimeInterface',
                    '$key===' => 'int',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'iterableTemplateFromSingleArgIterableSubclass' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     * @param iterable<TKey, TValue> $items
                     * @return list<TValue>
                     */
                    function returnChunk(iterable $items): array { return []; }

                    /**
                     * @template TValue
                     * @extends ArrayObject<int, TValue>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    class A extends ArrayObject {}

                    /** @var A<string> $input */
                    $input = new A();
                    $a = returnChunk($input);',
                'assertions' => [
                    '$a' => 'list<string>',
                ],
            ],
            'templateOfLiteralUnionNotNeverAfterIsArrayReturnAndUnrelatedCondition' => [
                'code' => '<?php
                    /**
                     * @template T of "a"|list<"a">
                     * @param T $var
                     */
                    function foo($var): void
                    {
                        if (is_array($var)) {
                            foreach ($var as $v) {
                                foo($v);
                            }
                            return;
                        }

                        if (!rand()) {
                            return;
                        }

                        echo "$var";
                    }',
                'assertions' => [],
            ],
            'templateOrStringIsNotBoundToALiteralString' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|string $arg
                     * @return T
                     */
                    function notString($arg) {
                        if (is_string($arg)) {
                            throw new Exception();
                        }

                        return $arg;
                    }

                    $foo = random_int(0, 1) ? "foobar" : [];
                    $bar = notString($foo);',
                'assertions' => [
                    '$bar===' => 'array<never, never>',
                ],
            ],
            'templateOrIntIsNotBoundToALiteralInt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|int $arg
                     * @return T
                     */
                    function notInt($arg) { throw new Exception(); }

                    $r = notInt(random_int(0, 1) ? 5 : "x");',
                'assertions' => [
                    '$r===' => "'x'",
                ],
            ],
            'templateOrStringStillTakesTheOtherTypesOfTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|string $arg
                     * @return T
                     */
                    function notString($arg) { throw new Exception(); }

                    /** @var int|"lit"|null $v */
                    $v = 1;
                    $r = notString($v);',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
            ],
            'templateOrObjectIsNotBoundToAnObject' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|object $arg
                     * @return T
                     */
                    function notObject($arg) { throw new Exception(); }

                    /** @var stdClass|array<string, int> $a */
                    $a = new stdClass();
                    $r = notObject($a);',
                'assertions' => [
                    '$r===' => 'array<string, int>',
                ],
            ],
            'templateOrIntIsNotBoundToAnIntLiteralOfAMixedInput' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|int $arg
                     * @return T
                     */
                    function notInt($arg) { throw new Exception(); }

                    /** @var "x"|5 $b */
                    $b = 5;
                    $r = notInt($b);
                    $single = notInt("lit");',
                'assertions' => [
                    '$r===' => '\'x\'',
                    '$single===' => '\'lit\'',
                ],
            ],
            'templateOrStringIsBoundToTheLiteralStringsWhenNothingElseIsLeft' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|string $arg
                     * @return ArrayObject<int, T>
                     */
                    function wrap($arg) { throw new Exception(); }

                    $w = wrap(random_int(0, 1) ? "a" : "b");',
                'assertions' => [
                    '$w===' => "ArrayObject<int, `_0:'a'|'b'>",
                ],
            ],
            'stringOrClassStringOfTheTemplateIsBoundByTheClassStringOfTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param string|class-string<T> $abstract
                     * @return ($abstract is class-string<T> ? T : mixed)
                     */
                    function make($abstract) { throw new Exception(); }

                    /** @var ArrayObject|class-string<ArrayObject> $h */
                    $h = ArrayObject::class;
                    $r = make($h);',
                'assertions' => [
                    '$r===' => 'ArrayObject[write-props]<array-key, mixed>',
                ],
                'ignored_issues' => ['PossiblyInvalidArgument'],
            ],
            'templateOrIterableOfTheTemplateIsBoundByTheIterablesOfTheArgument' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    final class Coll implements IteratorAggregate {
                        public function getIterator(): Iterator { throw new Exception(); }

                        /**
                         * @template TWrapValue
                         * @param iterable<array-key, TWrapValue>|TWrapValue $value
                         * @return Coll<array-key, TWrapValue>
                         */
                        public static function wrap($value): Coll { throw new Exception(); }
                    }

                    /** @var Coll<array-key, mixed>|array<array-key, mixed> $in */
                    $in = [];
                    $w = Coll::wrap($in);',
                'assertions' => [
                    '$w===' => 'Coll<array-key, mixed>',
                ],
            ],
            'methodClassStringTemplateTakesAClassOfItsBound' => [
                'code' => '<?php
                    interface Vehicle {}
                    class Car implements Vehicle {}

                    class Garage {
                        /**
                         * @template U of Vehicle
                         * @param class-string<U> $class
                         * @return list<U>
                         */
                        public function find(string $class): array { return []; }
                    }

                    $cars = (new Garage)->find(Car::class);',
                'assertions' => [
                    '$cars===' => 'list<Car>',
                ],
            ],
            'methodTemplateBoundTakesAConstructedGenericOfASubtype' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}
                    }
                    class A {}
                    class B extends A {}
                    final class C extends B {}

                    final class Finder {
                        /**
                         * @template TB of B
                         * @param Coll<TB> $coll
                         * @return TB
                         */
                        public function first(Coll $coll): B { return $coll->items[0]; }
                    }

                    $c = (new Finder)->first(new Coll([new C()]));
                    $b = (new Finder)->first(new Coll([new B()]));',
                'assertions' => [
                    '$c===' => 'C',
                    '$b===' => 'B',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateBoundTakesATypeVariableFilledWithinItLater' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        public array $items = [];
                        /** @param T $x */
                        public function add($x): void { $this->items[] = $x; }
                    }

                    final class Taker {
                        /**
                         * @template TX of int
                         * @param Box<TX> $box
                         */
                        public function take(Box $box): void {}
                    }

                    $box = new Box();
                    (new Taker)->take($box);
                    $box->add(5);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionalReturnOnArgumentOnlyCoercedToTheBoundKeepsTheBoundPartsItContains' => [
                'code' => '<?php
                    /** @return array|scalar */
                    function arrayOrScalar() {
                        return "";
                    }

                    /** @return array|int */
                    function arrayOrInt() {
                        return [];
                    }

                    $from_scalar = substr_replace(arrayOrScalar(), "x", 0, 1);
                    $from_int = substr_replace(arrayOrInt(), "x", 0, 1);',
                'assertions' => [
                    '$from_scalar===' => 'array<array-key, string>|string',
                    '$from_int===' => 'array<array-key, string>',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion', 'PossiblyInvalidArgument'],
            ],
            'templateBoundByArgumentOnlyCoercedToTheBoundKeepsTheStringItContains' => [
                'code' => '<?php
                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     * @return T
                     */
                    function identity($value) {
                        return $value;
                    }

                    /** @return array|scalar */
                    function arrayOrScalar() {
                        return "";
                    }

                    $value = identity(arrayOrScalar());',
                'assertions' => [
                    '$value===' => 'array<array-key, mixed>|string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'templateBoundByArgumentOnlyCoercedToTheBoundKeepsTheBoundPartsItContains' => [
                'code' => '<?php
                    interface I {}
                    class A {}

                    /**
                     * @template T of I|string
                     * @param T $value
                     * @return T
                     */
                    function identity($value) {
                        return $value;
                    }

                    /** @return A|string */
                    function aOrString() {
                        return "";
                    }

                    /** @return object|string */
                    function objectOrString() {
                        return "";
                    }

                    /**
                     * @template T of int|array
                     * @param T $value
                     * @return T
                     */
                    function intOrArray($value) {
                        return $value;
                    }

                    /** @return float|array */
                    function floatOrArray() {
                        return [];
                    }

                    $from_a = identity(aOrString());
                    $from_object = identity(objectOrString());
                    $from_float = intOrArray(floatOrArray());',
                'assertions' => [
                    '$from_a===' => 'string',
                    '$from_object===' => 'I|string',
                    '$from_float===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion', 'PossiblyInvalidArgument', 'InvalidScalarArgument'],
            ],
            'callableOfATemplateOfTheCallerKeepsItsUpperBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $cb
                     * @return T
                     */
                    function fromCallback(callable $cb) { throw new Exception(); }

                    /**
                     * @template U of string
                     * @param U $u
                     */
                    function g($u): void {
                        /** @param U $x */
                        $f = function ($x): void {};
                        $r = fromCallback($f);
                        takesString($r);
                    }

                    function takesString(string $s): void {}',
                'assertions' => [],
                'ignored_issues' => ['UnusedParam', 'UnusedClosureParam'],
                'php_version' => '8.2',
            ],
            'templateArgumentWithNoPartOfTheBoundIsNotNarrowedToTheBoundPartsItContains' => [
                'code' => '<?php
                    /**
                     * @template T of (callable(string): mixed)|null
                     * @param T $f
                     * @return T
                     */
                    function take($f) {
                        return $f;
                    }

                    /**
                     * @template S of (callable(int): mixed)|null
                     * @param S $f
                     * @return callable(string): mixed
                     */
                    function forward($f): callable {
                        $taken = take($f);
                        return $taken ?? static fn(string $s): int => 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['InvalidScalarArgument'],
                'php_version' => '8.0',
            ],
            'templateBoundByArgumentWithNoPartOfTheBoundKeepsTheBoundPartsItContains' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-string|array
                     * @param T $value
                     * @return T
                     */
                    function nonEmptyStringOrArray($value) {
                        return $value;
                    }

                    /** @return scalar */
                    function scalarValue() {
                        return "";
                    }

                    function stringValue(): string {
                        return "";
                    }

                    function intValue(): int {
                        return 0;
                    }

                    $from_scalar = substr_replace(scalarValue(), "x", 0, 1);
                    $from_string = nonEmptyStringOrArray(stringValue());
                    $from_int = nonEmptyStringOrArray(intValue());',
                'assertions' => [
                    '$from_scalar===' => 'string',
                    '$from_string===' => 'non-empty-string',
                    '$from_int===' => 'array<array-key, mixed>|non-empty-string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion', 'InvalidScalarArgument'],
            ],
            'templateUpperBoundByCallableParamWithNoPartOfTheBoundKeepsTheBoundPartsItContains' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-string|array
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function fromCallback(callable $callback) {
                        throw new Exception();
                    }

                    $value = fromCallback(function (string $s): void {});',
                'assertions' => [
                    '$value===' => 'non-empty-string',
                ],
            ],
            'callableParamWithoutTheTypeArgumentsOfAGenericBoundDoesNotBindIt' => [
                'code' => '<?php
                    function f(string $dir_path): void {
                        $iterator = new RecursiveDirectoryIterator($dir_path);
                        $iterator = new RecursiveCallbackFilterIterator(
                            $iterator,
                            static function (mixed $current, mixed $_, RecursiveIterator $iterator): bool {
                                return true;
                            },
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnusedVariable'],
                'php_version' => '8.0',
            ],
            'callableParamTypedWithATemplateOfTheCallerRecordsAnUpperBound' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $cb
                     * @return T
                     */
                    function fromCallback(callable $cb) {
                        throw new Exception();
                    }

                    /**
                     * @template U of string
                     * @param U $u
                     * @return U
                     */
                    function g($u) {
                        /** @param U $x */
                        $f = function ($x): void {};
                        return fromCallback($f);
                    }

                    /** @template V of string */
                    final class C {
                        /** @return V */
                        public function get() {
                            /** @param V $x */
                            $f = function ($x): void {};
                            return fromCallback($f);
                        }
                    }',
            ],
            'templateUpperBoundByCallableParamOnlyCoercedToTheBoundKeepsTheBoundPartsItContains' => [
                'code' => '<?php
                    /**
                     * @template T of string|array<string>
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function fromCallback(callable $callback) {
                        throw new Exception();
                    }

                    /**
                     * @template T of string|array<string>
                     * @param T $value
                     * @param callable(T): void $callback
                     * @return T
                     */
                    function withCallback($value, callable $callback) {
                        return $value;
                    }

                    /**
                     * @param callable(array|scalar): void $callback
                     * @param string|array<string> $string_or_array
                     */
                    function takesArrayOrScalar(callable $callback, string $string, $string_or_array): void {
                        $from_callback = fromCallback($callback);
                        /** @psalm-check-type-exact $from_callback = array<array-key, mixed>|string */

                        withCallback($string, $callback);
                        withCallback($string_or_array, $callback);
                    }',
            ],
            'omittedNullDefaultOfATemplateNoArgumentBindsIsNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $x
                     * @return T
                     */
                    function f($x = null) {
                        return $x;
                    }

                    $a = f();',
                'assertions' => [
                    '$a===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'omittedDefaultOfAFunctionParamBindsTheTemplateAnArgumentBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<string, T> $a
                     * @param T $b
                     * @return T
                     */
                    function get(array $a, string $k, $b = false) {
                        return $a[$k] ?? $b;
                    }

                    /** @var array<string, int> $l */
                    $l = [];
                    $omitted = get($l, "a");
                    $given = get($l, "a", false);
                    $given_string = get($l, "a", "b");
                    $named = get(k: "a", a: $l);
                    if ($omitted === false) {
                        echo "missing";
                    }',
                'assertions' => [
                    '$omitted===' => 'false|int',
                    '$given===' => 'false|int',
                    '$given_string===' => "'b'|int",
                    '$named===' => 'false|int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'omittedDefaultsOfAFunctionWithSeveralTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template D
                     * @param array<string, T> $a
                     * @param D $d
                     * @param T $t
                     * @return array{T, D}
                     */
                    function pair(array $a, $d = null, $t = false): array {
                        return [$a["x"] ?? $t, $d];
                    }

                    /** @var array<string, int> $l */
                    $l = [];
                    $both_omitted = pair($l);
                    $one_omitted = pair($l, "d");
                    $given = pair($l, "d", 1.5);',
                'assertions' => [
                    '$both_omitted===' => 'list{false|int, null}',
                    '$one_omitted===' => "list{false|int, 'd'}",
                    '$given===' => "list{float(1.5)|int, 'd'}",
                ],
            ],
            'omittedDefaultOfAFunctionDecidesItsConditionalReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $a
                     * @param T $b
                     * @return (T is int ? "int" : "other")
                     */
                    function kind(array $a, $b = false): string {
                        return is_int($a[0] ?? $b) ? "int" : "other";
                    }

                    /** @var list<int> $l */
                    $l = [];
                    $omitted = kind($l);
                    $given = kind($l, 1);',
                'assertions' => [
                    '$omitted===' => "'int'|'other'",
                    '$given===' => "'int'",
                ],
            ],
            'omittedArrayOrConstantDefaultOfAFunctionBindsTheTemplate' => [
                'code' => '<?php
                    const FALLBACK = 5;

                    /**
                     * @template T
                     * @param list<T> $a
                     * @param T $b
                     * @return T
                     */
                    function firstOrArray(array $a, $b = []) {
                        return $a[0] ?? $b;
                    }

                    /**
                     * @template T
                     * @param list<T> $a
                     * @param T $b
                     * @return T
                     */
                    function firstOrConstant(array $a, $b = FALLBACK) {
                        return $a[0] ?? $b;
                    }

                    /** @var list<string> $l */
                    $l = [];
                    $array = firstOrArray($l);
                    $constant = firstOrConstant($l);',
                'assertions' => [
                    '$array===' => 'array<never, never>|string',
                    '$constant===' => '5|string',
                ],
            ],
            'omittedNullDefaultOfAFunctionParamThatIsATemplateOrNullDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<string, T> $a
                     * @param T|null $b
                     * @return T
                     */
                    function get(array $a, string $k, $b = null) {
                        return $a[$k] ?? $b ?? throw new Exception();
                    }

                    /** @var array<string, int> $l */
                    $l = [];
                    $omitted = get($l, "a");',
                'assertions' => [
                    '$omitted===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'omittedNullDefaultReadByAConditionalReturnTypeDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @param T|null $y
                     * @return ($y is null ? T : list<T>)
                     */
                    function one($x, $y = null) {
                        return $y === null ? $x : [$x, $y];
                    }

                    final class C {
                        /**
                         * @template T
                         * @param T $x
                         * @param T|null $y
                         * @return ($y is null ? T : list<T>)
                         */
                        public static function one($x, $y = null) {
                            return $y === null ? $x : [$x, $y];
                        }
                    }

                    $function = one(5);
                    $function_given = one(5, 6);
                    $method = C::one(5);
                    $method_given = C::one(5, 6);',
                'assertions' => [
                    '$function===' => '5',
                    '$function_given===' => 'list<5|6>',
                    '$method===' => '5',
                    '$method_given===' => 'list<5|6>',
                ],
            ],
            'omittedDefaultOfAFunctionTakingAClosure' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template R
                     * @param list<T> $a
                     * @param callable(T): R $f
                     * @param R $b
                     * @return R
                     */
                    function mapFirst(array $a, callable $f, $b = false) {
                        return $a === [] ? $b : $f($a[0]);
                    }

                    /** @var list<int> $l */
                    $l = [];
                    $omitted = mapFirst($l, fn($i) => [$i]);
                    $given = mapFirst($l, fn($i) => [$i], null);',
                'assertions' => [
                    '$omitted===' => 'false|list{int}',
                    '$given===' => 'list{int}|null',
                ],
            ],
            'omittedNullDefaultGivesTheBoundOfTheTemplate' => [
                'code' => '<?php
                    class Model {}

                    /** @template T of object */
                    final class Query {
                        /** @param T|null $item */
                        public function __construct(private ?object $item) {}

                        /** @return T|null */
                        public function first(): ?object { return $this->item; }
                    }

                    /**
                     * @template T of Model
                     * @param T|null $model
                     * @return Query<T>
                     */
                    function newQuery(?Model $model = null): Query {
                        /** @var Query<T> */
                        return new Query($model ?? new Model());
                    }

                    $omitted = newQuery()->first();
                    $null = newQuery(null)->first();',
                'assertions' => [
                    '$omitted===' => 'Model|null',
                    '$null===' => 'Model|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callOmittingTheOnlySourceOfTheReturnedTemplateReturns' => [
                'code' => '<?php
                    class Model {}

                    /**
                     * @template T of Model
                     * @param class-string<T>|null $class
                     * @return T
                     */
                    function make(?string $class = null): Model { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return T
                     */
                    function build(?callable $factory = null): Model { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return T|null
                     */
                    function find(?callable $factory = null): ?Model { return $factory ? $factory() : null; }

                    $class_omitted = make();
                    $class_null = make(null);
                    $factory_omitted = build();
                    $factory_null = build(null);
                    $nullable_omitted = find();
                    $nullable_null = find(null);',
                'assertions' => [
                    '$class_omitted===' => 'Model',
                    '$class_null===' => 'Model',
                    '$factory_omitted===' => 'Model',
                    '$factory_null===' => 'Model',
                    '$nullable_omitted===' => 'null',
                    '$nullable_null===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'omittedOrNullCallbackOrIterableGivesNoValue' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template D
                     * @param T $value
                     * @param (callable(): D)|null $default
                     * @return T|D
                     */
                    function valueOr(mixed $value, ?callable $default = null): mixed { return $value ?? ($default ? $default() : $value); }

                    /**
                     * @template T
                     * @param iterable<T>|null $items
                     * @return list<T>
                     */
                    function toList(?iterable $items = null): array { return []; }

                    $callback_omitted = valueOr(5);
                    $callback_null = valueOr(5, null);
                    $callback_given = valueOr(5, fn(): string => "a");
                    $items_omitted = toList();

                    /**
                     * @template T
                     * @param Traversable<T>|null $items
                     * @return list<T>
                     */
                    function traverse(?Traversable $items = null): array { return []; }

                    $items_null = toList(null);
                    $traversable_omitted = traverse();
                    $traversable_null = traverse(null);',
                'assertions' => [
                    '$callback_omitted===' => '5',
                    '$callback_null===' => '5',
                    '$callback_given===' => "'a'|5",
                    '$items_omitted===' => 'array<never, never>',
                    '$items_null===' => 'array<never, never>',
                    '$traversable_omitted===' => 'array<never, never>',
                    '$traversable_null===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'omittedOrNullDefaultIsNotReturnedInsteadOfAnotherType' => [
                'code' => '<?php
                    abstract class Model {}
                    final class User extends Model {}
                    final class Guest extends Model {}

                    /** @template-contravariant T */
                    interface Consumer {}

                    /**
                     * @template T of Model
                     * @template D of Model
                     * @param T|null $value
                     * @param D|null $default
                     * @return T|D|null
                     */
                    function firstOf(?Model $value, ?Model $default = null): ?Model { return $value ?? $default; }

                    /**
                     * @template T
                     * @template D of object
                     * @param list<T> $items
                     * @param D|null $extra
                     * @return list<T|D>
                     */
                    function append(array $items, ?object $extra = null): array { return $extra ? [...$items, $extra] : $items; }

                    /**
                     * @template T
                     * @template D of object
                     * @param list<T> $items
                     * @param class-string<D>|null $class
                     * @return T|D
                     */
                    function firstOrNew(array $items, ?string $class = null): mixed { throw new Exception(); }

                    /**
                     * @template T
                     * @template D of object
                     * @param T $value
                     * @param (Closure(): D)|string $default
                     * @return T|D
                     */
                    function valueOrMake(mixed $value, Closure|string $default = ""): mixed { throw new Exception(); }

                    /**
                     * @template T
                     * @template D
                     * @param T $value
                     * @param D|null $default
                     * @return T|D
                     */
                    function valueOr(mixed $value, mixed $default = null): mixed { return $value ?? $default; }

                    /**
                     * @template T
                     * @template D of object
                     * @param T $value
                     * @param D|null $default
                     * @return Closure(): (T|D)
                     */
                    function lazy(mixed $value, ?object $default = null): Closure { return fn(): mixed => $value ?? $default; }

                    /**
                     * @template T of Model
                     * @template D of Model
                     * @param T $value
                     * @param D|null $default
                     * @return Consumer<T|D>
                     */
                    function consumer(Model $value, ?Model $default = null): Consumer { throw new Exception(); }

                    /** @template T */
                    final class Collection {
                        /** @param list<T> $items */
                        public function __construct(private array $items) {}

                        /**
                         * @template D of object
                         * @param D|null $default
                         * @return T|D|null
                         */
                        public function first(?object $default = null): mixed { return $this->items[0] ?? $default; }
                    }

                    $value_omitted = firstOf(new User());
                    $value_null = firstOf(new User(), null);
                    $value_given = firstOf(new User(), new Guest());
                    $list_omitted = append([new User()]);
                    $list_null = append([new User()], null);
                    $class_omitted = firstOrNew([new User()]);
                    $class_null = firstOrNew([new User()], null);
                    $string_omitted = valueOrMake(new User());
                    $unbounded_omitted = valueOr(new User());
                    $unbounded_null = valueOr(new User(), null);
                    $closure_omitted = lazy(new User())();
                    $closure_null = lazy(new User(), null)();
                    $consumer_omitted = consumer(new User());
                    $consumer_null = consumer(new User(), null);
                    $method_omitted = (new Collection([new User()]))->first();
                    $method_null = (new Collection([new User()]))->first(null);',
                'assertions' => [
                    '$value_omitted===' => 'User|null',
                    '$value_null===' => 'User|null',
                    '$value_given===' => 'Guest|User|null',
                    '$list_omitted===' => 'list<User>',
                    '$list_null===' => 'list<User>',
                    '$class_omitted===' => 'User',
                    '$class_null===' => 'User',
                    '$string_omitted===' => 'User',
                    '$unbounded_omitted===' => 'User|null',
                    '$unbounded_null===' => 'User|null',
                    '$closure_omitted===' => 'User',
                    '$closure_null===' => 'User',
                    '$consumer_omitted===' => 'Consumer<Model>',
                    '$consumer_null===' => 'Consumer<Model>',
                    '$method_omitted===' => 'User|null',
                    '$method_null===' => 'User|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templatesGivenNothingAreAllReturnedAtTheirBoundWithoutAnotherType' => [
                'code' => '<?php
                    class Model {}
                    class Other {}

                    /**
                     * @template T of Model
                     * @template D of Other
                     * @param T|null $value
                     * @param D|null $default
                     * @return T|D|null
                     */
                    function firstOf(?Model $value = null, ?Other $default = null): ?object { return $value ?? $default; }

                    /**
                     * @template T of Model
                     * @param T|null $model
                     * @return T|false
                     */
                    function find(?Model $model = null): Model|false { return $model ?? false; }

                    $both_omitted = firstOf();
                    $both_null = firstOf(null, null);
                    $false_omitted = find();
                    $false_null = find(null);',
                'assertions' => [
                    '$both_omitted===' => 'Model|Other|null',
                    '$both_null===' => 'Model|Other|null',
                    '$false_omitted===' => 'Model|false',
                    '$false_null===' => 'Model|false',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valueGivenInsteadOfACallbackOrIterableGivesTheBound' => [
                'code' => '<?php
                    class Model {}
                    final class Source {}

                    /** @template T */
                    final class Collection {
                        /** @return T */
                        public function first(): mixed { throw new Exception(); }
                    }

                    /**
                     * @template T of Model
                     * @param iterable<T>|string $models
                     * @return list<T>
                     */
                    function parse(iterable|string $models): array { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (Closure(): T)|class-string $factory
                     * @return T|null
                     */
                    function make(Closure|string $factory): ?Model { return is_string($factory) ? null : $factory(); }

                    /**
                     * @template T of Model
                     * @param iterable<T>|Source $models
                     * @return Collection<T>
                     */
                    function collect(iterable|Source $models): Collection { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param iterable<T>|null $first
                     * @param iterable<T>|string $second
                     * @return list<T>
                     */
                    function merge(?iterable $first, iterable|string $second = ""): array { throw new Exception(); }

                    $string = parse("a,b");
                    $class = make(Model::class);
                    $object = collect(new Source())->first();
                    $null_then_string = merge(null, "a,b");
                    $null_then_omitted = merge(null);',
                'assertions' => [
                    '$string===' => 'list<Model>',
                    '$class===' => 'Model|null',
                    '$object===' => 'Model',
                    '$null_then_string===' => 'list<Model>',
                    '$null_then_omitted===' => 'list<Model>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullForACallbackTakingTheTemplateGivesItsBound' => [
                'code' => '<?php
                    class Model {}

                    /** @template-contravariant T */
                    interface Handler {}

                    /**
                     * @template T of Model
                     * @param (callable(T): void)|null $callback
                     * @return Handler<T>
                     */
                    function handler(?callable $callback = null): Handler { throw new Exception(); }

                    $omitted = handler();
                    $null = handler(null);',
                'assertions' => [
                    '$omitted===' => 'Handler<Model>',
                    '$null===' => 'Handler<Model>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callbackTakingTheTemplateInAnotherTypeGivesItsBound' => [
                'code' => '<?php
                    class Model {}

                    /** @template T */
                    interface Handler {}

                    /**
                     * @template T of Model
                     * @param array<callable(T): void>|null $callbacks
                     * @return Handler<T>
                     */
                    function handlers(?array $callbacks = null): Handler { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): (callable(T): void))|null $maker
                     * @return Handler<T>
                     */
                    function make(?callable $maker = null): Handler { throw new Exception(); }

                    /** @template-contravariant T */
                    interface Consumer {}

                    /**
                     * @template T of Model
                     * @param (callable(): Consumer<T>)|null $maker
                     * @return Handler<T>
                     */
                    function consume(?callable $maker = null): Handler { throw new Exception(); }

                    /** @template T */
                    interface Box {}

                    /** @template-covariant T */
                    interface Producer {}

                    /**
                     * @template T of Model
                     * @param list<Box<contravariant T>>|null $boxes
                     * @return list<T>
                     */
                    function boxes(?array $boxes = null): array { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param list<Producer<T>&Consumer<T>>|null $pipes
                     * @return list<T>
                     */
                    function pipes(?array $pipes = null): array { throw new Exception(); }

                    $boxes_omitted = boxes();
                    $boxes_null = boxes(null);
                    $pipes_omitted = pipes();
                    $pipes_null = pipes(null);
                    $consumer_omitted = consume();
                    $consumer_null = consume(null);
                    $array_omitted = handlers();
                    $array_null = handlers(null);
                    $maker_omitted = make();
                    $maker_null = make(null);',
                'assertions' => [
                    '$boxes_omitted===' => 'list<Model>',
                    '$boxes_null===' => 'list<Model>',
                    '$pipes_omitted===' => 'list<Model>',
                    '$pipes_null===' => 'list<Model>',
                    '$consumer_omitted===' => 'Handler<Model>',
                    '$consumer_null===' => 'Handler<Model>',
                    '$array_omitted===' => 'Handler<Model>',
                    '$array_null===' => 'Handler<Model>',
                    '$maker_omitted===' => 'Handler<Model>',
                    '$maker_null===' => 'Handler<Model>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'missingCallbackGivesTheBoundOfAValueTheCallReturnsAnyway' => [
                'code' => '<?php
                    class Model {}

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return array{item: T}
                     */
                    function shape(?callable $factory = null): array { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return non-empty-list<T>
                     */
                    function some(?callable $factory = null): array { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return Closure(): T
                     */
                    function lazy(?callable $factory = null): Closure { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return Closure(T): void
                     */
                    function consumer(?callable $factory = null): Closure { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return T&Countable
                     */
                    function counted(?callable $factory = null): Model { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param-out T $model
                     * @param (callable(): T)|null $factory
                     */
                    function fill(mixed &$model, ?callable $factory = null): void { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return T
                     */
                    function build(?callable $factory = null): Model { throw new Exception(); }

                    $shape_omitted = shape()["item"];
                    $shape_null = shape(null)["item"];
                    $some_omitted = some();
                    $some_null = some(null);
                    $lazy_omitted = lazy()();
                    $lazy_null = lazy(null)();
                    consumer()(new Model());
                    consumer(null)(new Model());
                    $counted_omitted = counted();
                    $counted_null = counted(null);
                    fill($filled_omitted);
                    fill($filled_null, null);
                    $first_class_omitted = build(...)();
                    $first_class_null = build(...)(null);',
                'assertions' => [
                    '$shape_omitted===' => 'Model',
                    '$shape_null===' => 'Model',
                    '$some_omitted===' => 'non-empty-list<Model>',
                    '$some_null===' => 'non-empty-list<Model>',
                    '$lazy_omitted===' => 'Model',
                    '$lazy_null===' => 'Model',
                    '$counted_omitted===' => 'Model&Countable',
                    '$counted_null===' => 'Model&Countable',
                    '$filled_omitted===' => 'Model',
                    '$filled_null===' => 'Model',
                    '$first_class_omitted===' => 'Model',
                    '$first_class_null===' => 'Model',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnNeverOfATemplateGivenNothing' => [
                'code' => '<?php
                    class Model {}

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return (T is never ? "nothing" : "something")
                     */
                    function factory(?callable $factory = null): string { return $factory ? "something" : "nothing"; }

                    /**
                     * @template T of Model
                     * @param T|null $model
                     * @return (T is never ? "nothing" : "something")
                     */
                    function model(?Model $model = null): string { return $model ? "something" : "nothing"; }

                    $factory_omitted = factory();
                    $factory_null = factory(null);
                    $factory_given = factory(fn(): Model => new Model());
                    $model_omitted = model();
                    $model_null = model(null);
                    $model_given = model(new Model());',
                'assertions' => [
                    '$factory_omitted===' => "'nothing'",
                    '$factory_null===' => "'nothing'",
                    '$factory_given===' => "'something'",
                    '$model_omitted===' => "'nothing'",
                    '$model_null===' => "'nothing'",
                    '$model_given===' => "'something'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'conditionalOnAnOmittedParamReturnsTheBoundOfItsTemplate' => [
                'code' => '<?php
                    class Model {}

                    /** @template T of Model */
                    final class Query {}

                    /**
                     * @template T of Model
                     * @param T|null $model
                     * @return ($model is null ? Query<T> : T)
                     */
                    function query(?Model $model = null): object { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param class-string<T>|null $class
                     * @return ($class is null ? T : list<T>)
                     */
                    function make(?string $class = null): mixed { throw new Exception(); }

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @return ($factory is null ? T : list<T>)
                     */
                    function build(?callable $factory = null): mixed { throw new Exception(); }

                    /**
                     * @template T
                     * @template D
                     * @param T $value
                     * @param (callable(): D)|null $default
                     * @return ($default is null ? T|D : list<T|D>)
                     */
                    function valueOr(mixed $value, ?callable $default = null): mixed { throw new Exception(); }

                    $query_omitted = query();
                    $query_null = query(null);
                    $class_omitted = make();
                    $class_null = make(null);
                    $factory_omitted = build();
                    $factory_null = build(null);
                    $value_omitted = valueOr(5);
                    $value_null = valueOr(5, null);',
                'assertions' => [
                    '$query_omitted===' => 'Query<Model>',
                    '$query_null===' => 'Query<Model>',
                    '$class_omitted===' => 'Model',
                    '$class_null===' => 'Model',
                    '$factory_omitted===' => 'Model',
                    '$factory_null===' => 'Model',
                    '$value_omitted===' => '5',
                    '$value_null===' => '5',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectsOfAMissingCallbackOrListGiveNoValue' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Option {}

                    /**
                     * @template T
                     * @template D
                     * @param T $value
                     * @param (callable(): Option<D>)|null $default
                     * @return T|D
                     */
                    function valueOr(mixed $value, ?callable $default = null): mixed { throw new Exception(); }

                    /**
                     * @template T
                     * @param list<Option<T>>|null $options
                     * @return list<T>
                     */
                    function values(?array $options = null): array { throw new Exception(); }

                    $callback_omitted = valueOr(5);
                    $callback_null = valueOr(5, null);
                    $list_omitted = values();
                    $list_null = values(null);',
                'assertions' => [
                    '$callback_omitted===' => '5',
                    '$callback_null===' => '5',
                    '$list_omitted===' => 'array<never, never>',
                    '$list_null===' => 'array<never, never>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'boundOfATemplateNamingAnotherOneGivenNothing' => [
                'code' => '<?php
                    class Model {}
                    final class User extends Model {}

                    /**
                     * @template T of Model
                     * @template U of T
                     * @param T|null $model
                     * @param U|null $child
                     * @return list<U>
                     */
                    function all(?Model $model = null, ?Model $child = null): array { return []; }

                    /**
                     * @template T of Model
                     * @template U of T
                     * @param (callable(): T)|null $model
                     * @param (callable(): U)|null $child
                     * @return U
                     */
                    function build(?callable $model = null, ?callable $child = null): Model { throw new Exception(); }

                    $omitted = all();
                    $nulls = all(null, null);
                    /**
                     * @template A of array<string, int>
                     * @template K of key-of<A>
                     * @template V of value-of<A>
                     * @param A|null $array
                     * @param K|null $key
                     * @param V|null $value
                     * @return array{list<K>, V}
                     */
                    function item(?array $array = null, ?string $key = null, ?int $value = null): array { throw new Exception(); }

                    /**
                     * @template A of array<string, array<string, int>>
                     * @template V of value-of<A>
                     * @template W of value-of<V>
                     * @param A|null $array
                     * @param V|null $row
                     * @param W|null $value
                     * @return array{V, W}
                     */
                    function nested(?array $array = null, ?array $row = null, mixed $value = null): array { throw new Exception(); }

                    /** @template-covariant T */
                    interface Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T|null $item
                     * @return list<T>
                     */
                    function sorted(?Comparable $item = null): array { throw new Exception(); }

                    /**
                     * @template T of value-of<U>
                     * @template U of array<string, value-of<T>>
                     * @param T|null $value
                     * @return list<T>
                     */
                    function cycle(mixed $value = null): array { throw new Exception(); }

                    $nested_omitted = nested();
                    $nested_null = nested(null, null, null);
                    $sorted_omitted = sorted();
                    cycle(); // only has to end
                    $item_omitted = item();
                    $item_null = item(null, null, null);
                    $one_given = all(new User());
                    $callbacks_omitted = build();
                    $callbacks_null = build(null, null);',
                'assertions' => [
                    '$omitted===' => 'list<Model>',
                    '$nulls===' => 'list<Model>',
                    '$one_given===' => 'list<User>',
                    '$nested_omitted===' => 'list{array<string, int>, int}',
                    '$nested_null===' => 'list{array<string, int>, int}',
                    '$sorted_omitted===' => 'list<Comparable<Comparable<mixed>>>',
                    '$item_omitted===' => 'list{list<string>, int}',
                    '$item_null===' => 'list{list<string>, int}',
                    '$callbacks_omitted===' => 'Model',
                    '$callbacks_null===' => 'Model',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'boundOfATemplateNamedByAnOmittedCallbackAndAnotherParam' => [
                'code' => '<?php
                    class Model {}
                    final class User extends Model {}

                    /**
                     * @template T of Model
                     * @param (callable(): T)|null $factory
                     * @param T|null $model
                     * @return list<T>
                     */
                    function all(?callable $factory = null, ?Model $model = null): array { return []; }

                    $omitted = all();
                    $nulls = all(null, null);
                    $one_given = all(null, new User());
                    $callback_given = all(fn(): User => new User());',
                'assertions' => [
                    '$omitted===' => 'list<Model>',
                    '$nulls===' => 'list<Model>',
                    '$one_given===' => 'list<User>',
                    '$callback_given===' => 'list<User>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectCreatedWithoutTheCallbackOfItsTemplateIsOfNever' => [
                'code' => '<?php
                    /** @template A */
                    class Config {
                        /** @param (callable(): A)|null $x */
                        public function __construct($x = null) {}

                        /**
                         * @template NewA
                         * @param (callable(): NewA)|null $x
                         * @return Config<NewA>
                         */
                        public static function create($x = null) { return new self($x); }
                    }

                    /** @return Config<never> */
                    function namedEmptyConfig() { return Config::create(); }

                    /** @return Config<never> */
                    function namedNullConfig() { return Config::create(null); }

                    /** @return Config<never> */
                    function emptyConfig() { return new Config(); }

                    /** @return Config<never> */
                    function nullConfig() { return new Config(null); }

                    /** @return Config<string> */
                    function configured() { return new Config(fn () => "hello"); }',
            ],
            'spreadAndByReferenceArgumentsOfAFunctionBindItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $first
                     * @param T ...$rest
                     * @return T
                     */
                    function last($first, ...$rest) {
                        return $rest === [] ? $first : end($rest);
                    }

                    /**
                     * @template T
                     * @param list<T> $a
                     * @param T $v
                     * @return T
                     * @param-out list<T> $a
                     */
                    function push(array &$a, $v) {
                        $a[] = $v;
                        return $a[0];
                    }

                    /** @var list<int> $ints */
                    $ints = [];
                    /** @var list<string> $strings */
                    $strings = [];
                    $spread = last("n", ...$ints);
                    $by_ref = push($strings, 5);',
                'assertions' => [
                    '$spread===' => "'n'|int",
                    '$by_ref===' => '5|string',
                ],
            ],
            'valueANullableByRefParamHeldDoesNotBindATemplateAnotherArgumentBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @param callable(): T $make
                     * @return T
                     */
                    function lazy(mixed &$slot, callable $make): mixed {
                        return $slot ??= $make();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @param T|null $slot
                     * @return T
                     */
                    function put(mixed $value, mixed &$slot): mixed {
                        return $slot = $value;
                    }

                    $null = null;
                    $lazy_null = lazy($null, fn() => 1);
                    $lazy_undefined = lazy($undefined, fn() => 1);
                    $null2 = null;
                    $put_null = put(1, $null2);
                    $put_undefined = put(1, $undefined2);',
                'assertions' => [
                    '$lazy_null===' => '1',
                    '$lazy_undefined===' => '1',
                    '$put_null===' => '1',
                    '$put_undefined===' => '1',
                    '$undefined===' => '1|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueANullableByRefParamOfAMethodHeldDoesNotBindATemplateAnotherArgumentBinds' => [
                'code' => '<?php
                    final class C {
                        /**
                         * @template T
                         * @param T|null $slot
                         * @param callable(): T $make
                         * @return T
                         */
                        public static function lazy(mixed &$slot, callable $make): mixed {
                            return $slot ??= $make();
                        }

                        /**
                         * @template T
                         * @param T|null $slot
                         * @param T $value
                         * @return T
                         */
                        public function put(mixed &$slot, mixed $value): mixed {
                            return $slot = $value;
                        }
                    }

                    $static = C::lazy($undefined, fn() => 1);
                    $null = null;
                    $instance = (new C())->put($null, 1);
                    $named = (new C())->put(value: 1, slot: $undefined2);',
                'assertions' => [
                    '$static===' => '1',
                    '$instance===' => '1',
                    '$named===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfAnotherTypeOfAByRefParamDoesNotBindATemplateAnotherArgumentBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|string|false $slot
                     * @param T $value
                     * @return T
                     */
                    function put(mixed &$slot, mixed $value): mixed {
                        return $slot = $value;
                    }

                    $false = false;
                    $put_false = put($false, 1);
                    $string = "a";
                    $put_string = put($string, 1);',
                'assertions' => [
                    '$put_false===' => '1',
                    '$put_string===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamReadByAConditionalReturnTypeDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @param T $value
                     * @return ($slot is null ? T : list<T>)
                     */
                    function add(mixed &$slot, mixed $value): mixed {
                        return $slot === null ? $value : [$slot, $value];
                    }

                    $null = null;
                    $add_null = add($null, 1);
                    $add_undefined = add($undefined, 1);',
                'assertions' => [
                    '$add_null===' => '1',
                    '$add_undefined===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamWithAnotherOutTypeDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $error
                     * @param T $value
                     * @param-out string $error
                     * @return T
                     */
                    function check(mixed &$error, mixed $value): mixed {
                        $error = "none";
                        return $value;
                    }

                    $null = null;
                    $check_null = check($null, 1);
                    $check_undefined = check($undefined, 1);',
                'assertions' => [
                    '$check_null===' => '1',
                    '$check_undefined===' => '1',
                    '$undefined===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamIsCompatibleWithAnInvariantArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @param T|null $slot
                     * @param Box<T> $box
                     * @return T
                     */
                    function unbox(mixed &$slot, Box $box): mixed {
                        return $slot = $box->value;
                    }

                    /** @param Box<int> $box */
                    function f(Box $box): int {
                        return unbox($slot, $box);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamIsNotWhatACallbackThatReadsTheTemplateTakes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @param T $value
                     * @param callable(T): int $read
                     */
                    function inspect(mixed &$slot, mixed $value, callable $read): void {
                        $slot = $value;
                        $read($value);
                    }

                    /**
                     * @template T
                     * @param T|null $slot
                     * @param callable(): T $make
                     * @param callable(T): int $read
                     */
                    function make(mixed &$slot, callable $make, callable $read): void {
                        $slot = $make();
                        $read($slot);
                    }

                    /**
                     * @template T
                     * @param T|null $slot
                     * @param T $value
                     * @param callable((T is A ? A : int)): int $read
                     */
                    function decide(mixed &$slot, mixed $value, callable $read): void {
                        $slot = $value;
                    }

                    /** @template T */
                    final class Inspector {
                        /**
                         * @param T|null $slot
                         * @param T $value
                         * @param callable(T): int $read
                         */
                        public function __construct(mixed &$slot, mixed $value, callable $read) {
                            $slot = $value;
                            $read($value);
                        }

                        /**
                         * @template U
                         * @param U|null $slot
                         * @param U $value
                         * @param callable(U): int $read
                         */
                        public static function inspect(mixed &$slot, mixed $value, callable $read): void {
                            $slot = $value;
                            $read($value);
                        }
                    }

                    final class A { public int $id = 1; }

                    $null = null;
                    inspect($null, new A(), fn($v) => $v->id);
                    $null2 = null;
                    make($null2, fn() => new A(), fn($v) => $v->id);
                    $null3 = null;
                    new Inspector($null3, new A(), fn($v) => $v->id);
                    $null4 = null;
                    Inspector::inspect($null4, new A(), fn($v) => $v->id);
                    $null5 = null;
                    decide($null5, new A(), fn($v) => $v->id);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamIsNotWhatACallbackBeforeTheOneThatBindsTheTemplateTakes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @param callable(T): int $read
                     * @param callable(): T $make
                     */
                    function lazy(mixed &$slot, callable $read, callable $make): void {
                        $read($slot ??= $make());
                    }

                    $null = null;
                    lazy($null, fn($v): int => 1, fn() => new Exception());
                    lazy($undefined, fn($v): int => 1, fn() => new Exception());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfAnotherTypeOfAByRefParamIsNotWhatACallbackThatReadsTheTemplateTakes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|false $slot
                     * @param T $value
                     * @param callable(T): int $read
                     */
                    function inspect(mixed &$slot, mixed $value, callable $read): void {
                        $slot = $value;
                        $read($value);
                    }

                    final class A { public int $id = 1; }

                    $false = false;
                    inspect($false, new A(), fn($v) => $v->id);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAnArrayUnpackedIntoAByRefParamDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param T|null ...$slots
                     * @return T
                     */
                    function fill(mixed $value, mixed &...$slots): mixed {
                        foreach ($slots as &$slot) {
                            $slot = $value;
                        }
                        return $value;
                    }

                    $nulls = [null, null];
                    $filled = fill(1, ...$nulls);
                    $null = null;
                    $filled_after_another = fill(1, $null, $undefined, ...$nulls);',
                'assertions' => [
                    '$filled===' => '1',
                    '$filled_after_another===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamOfAnInheritedConstructorDoesNotBindTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Slot {
                        /**
                         * @param T|null $slot
                         * @param T $value
                         */
                        public function __construct(mixed &$slot, public mixed $value) {
                            $slot = $value;
                        }
                    }

                    /**
                     * @template T
                     * @extends Slot<T|int>
                     */
                    final class IntOrSlot extends Slot {}

                    /** @return IntOrSlot<string> */
                    function make(): IntOrSlot {
                        $null = null;
                        return new IntOrSlot($null, "a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullOfAByRefParamDoesNotBindATemplateOfTheBoundOfItsTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TSlot of T|null
                     * @param TSlot $slot
                     * @param T $value
                     * @return T
                     */
                    function put(mixed &$slot, mixed $value): mixed {
                        return $value;
                    }

                    $null = null;
                    $put_null = put($null, 1);',
                'assertions' => [
                    '$put_null===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfAByRefParamBindsTheTemplateThatNothingElseBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|null $slot
                     * @return T
                     */
                    function get(mixed &$slot): mixed {
                        return $slot;
                    }

                    /**
                     * @template T
                     * @param T|null|list<T> $slot
                     * @param callable(): T $make
                     * @return T
                     */
                    function lazy(mixed &$slot, callable $make): mixed {
                        return $slot = $make();
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @param T|null $slot
                     * @param T $other
                     * @return T
                     */
                    function put(mixed $value, mixed &$slot, mixed $other): mixed {
                        return $slot = rand(0, 1) ? $value : $other;
                    }

                    /**
                     * @template T
                     * @param T|float|string $slot
                     * @param T $value
                     * @return T
                     */
                    function other(mixed &$slot, mixed $value): mixed {
                        return is_float($slot) || is_string($slot) ? $value : $slot;
                    }

                    /**
                     * @template T
                     * @param T|callable $slot
                     * @param T $value
                     * @return T
                     */
                    function notCallable(mixed &$slot, mixed $value): mixed {
                        return is_callable($slot) ? $value : $slot;
                    }

                    $null = null;
                    $get_null = get($null);
                    $get_undefined = get($undefined);
                    $null2 = null;
                    $never = lazy($null2, fn() => throw new Exception());

                    /** @var int|null $int */
                    $int = null;
                    $int_or_string = lazy($int, fn() => "a");
                    /** @var list<null> $nulls */
                    $nulls = [];
                    $int_or_null = lazy($nulls, fn() => 1);
                    $null_by_value = put(null, $undefined2, 1);
                    $five = 5;
                    $int_for_float = other($five, true);
                    $exception = new Exception();
                    $stringable_for_string = other($exception, true);
                    $string = "a";
                    $string_for_callable = notCallable($string, true);
                    $closure = fn(): int => 1;
                    $callable = notCallable($closure, true);
                    $closure_or_string = rand(0, 1) ? fn(): int => 1 : "a";
                    $string_or_callable = notCallable($closure_or_string, true);',
                'assertions' => [
                    '$get_null===' => 'null',
                    '$get_undefined===' => 'null',
                    '$never===' => 'null',
                    '$int_or_string===' => "'a'|int",
                    '$int_or_null===' => '1|null',
                    '$null_by_value===' => '1|null',
                    '$int_for_float===' => '5|true',
                    '$stringable_for_string===' => 'Exception|true',
                    '$string_for_callable===' => "'a'|true",
                    '$callable===' => 'true',
                    '$string_or_callable===' => "'a'|Closure[pure]():1|true",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfANonEmptyArrayOrMixedIsNotNull' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @param array<string> $names
                     */
                    function f($m, array $names): void {
                        $x = rand(0, 1) ? $m : $names;
                        if (count($x) === 1) {
                            $k = key($x);
                            /** @psalm-check-type-exact $k = array-key */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
            ],
            'typeCheckOfATemplateBoundedByAUnionWithAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template I of object|bool
                     * @template P of array<I>|I
                     * @param P $p
                     */
                    function boolOrObject($p): string {
                        if (is_bool($p)) {
                            return "bool";
                        }

                        if (is_array($p)) {
                            return "array";
                        }

                        return "object";
                    }

                    /**
                     * @template I of int|string
                     * @template P of list<I>|I|null
                     * @param P $p
                     */
                    function intOrString($p): string {
                        if (is_int($p)) {
                            return "int";
                        }

                        if (is_string($p)) {
                            return "string";
                        }

                        return "other";
                    }',
            ],
            'templateBoundedByNumericCanBeIdenticalToAString' => [
                'code' => '<?php
                    /**
                     * @template T of numeric
                     * @param T $t
                     */
                    function f($t, string $s): void {
                        if ($t === $s) {
                            takesNumericString($t);
                        }
                    }

                    /** @param numeric-string $s */
                    function takesNumericString(string $s): void {}',
            ],
            'valuesOfTwoTemplatesCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @template TNeedle
                     * @param array<TKey, TValue> $array
                     * @param TNeedle $needle
                     * @return TKey|null
                     */
                    function indexOf(array $array, $needle) {
                        foreach ($array as $key => $value) {
                            if ($value === $needle) {
                                return $key;
                            }
                        }

                        return null;
                    }',
            ],
            'valuesOfTwoTemplatesCanBeIdenticalAfterNotIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param TFirst $first
                     * @param TSecond $second
                     * @return TFirst|null
                     */
                    function keepSame($first, $second) {
                        if ($first !== $second) {
                            return null;
                        }

                        return $first;
                    }',
            ],
            'valuesOfTwoTemplatesWithOverlappingBoundsCanBeIdentical' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}

                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isSameScalar($first, $second): bool {
                        return $first === $second;
                    }

                    /**
                     * @template TFirst of HasId
                     * @template TSecond of HasName
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isSameObject($first, $second): bool {
                        return $first === $second;
                    }',
            ],
            'valuesOfTwoTemplatesCanBeIdenticalInMatch' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function describe($first, $second): string {
                        return match ($first) {
                            $second => "same",
                            default => "different",
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'arrayShapesOfTwoTemplatesCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param array{TFirst} $first
                     * @param array{TSecond} $second
                     */
                    function isSame(array $first, array $second): bool {
                        return $first === $second;
                    }',
            ],
            'arrayReadAtAnOffsetOfAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TOffset of array-key
                     * @param array<TKey, int> $array
                     * @param TOffset $offset
                     */
                    function valueAt(array $array, $offset): int {
                        return $array[$offset] ?? 0;
                    }',
            ],
            'genericObjectsWithTwoTemplatesAsTypeArgumentsCanBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param Box<TFirst> $first
                     * @param Box<TSecond> $second
                     */
                    function isSameBox(Box $first, Box $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unrelatedGenericInterfacesOfDifferentTypeArgumentsCanBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    interface Consumer {}

                    /**
                     * @param Producer<int> $first
                     * @param Consumer<string> $second
                     */
                    function isSame(Producer $first, Consumer $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericInterfaceAndUnrelatedGenericClassCanBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    class Box {}

                    /**
                     * @param Producer<int> $first
                     * @param Box<string> $second
                     */
                    function isSame(Producer $first, Box $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericClassAndUnrelatedGenericInterfaceCanBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    class Box {}

                    /**
                     * @param Box<int> $first
                     * @param Producer<string> $second
                     */
                    function isSame(Box $first, Producer $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericInterfacesOfOverlappingArgumentsForTheirSharedParentCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends IteratorAggregate<int, T>
                     */
                    interface Producer extends IteratorAggregate {}

                    /**
                     * @template T
                     * @extends IteratorAggregate<int, T>
                     */
                    interface Consumer extends IteratorAggregate {}

                    /**
                     * @param Producer<int|string> $first
                     * @param Consumer<string|bool> $second
                     */
                    function isSame(Producer $first, Consumer $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'covariantGenericObjectsWithATemplateRepeatedWhereTheOtherHasTemplatesOfDisjointBoundsCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template-covariant A
                     * @template-covariant B
                     * @psalm-immutable
                     */
                    final class Pair {
                        /**
                         * @param A $a
                         * @param B $b
                         */
                        public function __construct(public mixed $a, public mixed $b) {}
                    }

                    /**
                     * @template T of int|string
                     * @template U of int
                     * @template V of string
                     * @param Pair<T, T> $p
                     * @param Pair<U, V> $q
                     */
                    function pairs(Pair $p, Pair $q): bool {
                        return $p === $q;
                    }

                    $x = new Pair(1, "a");
                    pairs($x, $x);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'contravariantGenericObjectsWithATemplateRepeatedWhereTheOtherHasTemplatesOfDisjointBoundsCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template-contravariant A
                     * @template-contravariant B
                     */
                    final class Sink {
                        /** @param A $a */
                        public function first(mixed $a): void {}
                        /** @param B $b */
                        public function second(mixed $b): void {}
                    }

                    /**
                     * @template T of int|string
                     * @template U of int
                     * @template V of string
                     * @param Sink<T, T> $p
                     * @param Sink<U, V> $q
                     */
                    function sinks(Sink $p, Sink $q): bool {
                        return $p === $q;
                    }

                    /** @return Sink<int|string, int|string> */
                    function makeSink(): Sink {
                        return new Sink();
                    }

                    $x = makeSink();
                    sinks($x, $x);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericObjectsWithATemplateRepeatedInAContravariantAndAnInvariantPositionCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template-contravariant B
                     */
                    final class Sink {
                        /** @param A $a */
                        public function first(mixed $a): void {}
                        /** @param B $b */
                        public function second(mixed $b): void {}
                    }

                    /**
                     * @template T of int|string
                     * @template U of int
                     * @template V of string
                     * @param Sink<T, T> $p
                     * @param Sink<U, V> $q
                     */
                    function sinks(Sink $p, Sink $q): bool {
                        return $p === $q;
                    }

                    /** @return Sink<int, int|string> */
                    function makeSink(): Sink {
                        return new Sink();
                    }

                    $x = makeSink();
                    sinks($x, $x);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericObjectsWithATemplateRepeatedAndIntersectionsThatMayMeetCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    final class Pair {}

                    /** @template T */
                    interface Box {}
                    interface Left {}
                    interface Right {}

                    /**
                     * @template T of int|string
                     * @template U of int
                     * @param Pair<T, T> $p
                     * @param Pair<U, U> $q
                     */
                    function pairs($p, $q): bool {
                        return $p === $q;
                    }

                    /**
                     * @template T
                     * @template U
                     * @param Box<T>&Left $a
                     * @param Box<U>&Right $b
                     */
                    function boxes($a, $b): bool {
                        return $a === $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'genericObjectsWithTemplatesInsideListsAsTypeArgumentsCanBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TFirst
                     * @template TSecond
                     * @param Box<list<TFirst>> $first
                     * @param Box<list<TSecond>> $second
                     */
                    function isSameBox(Box $first, Box $second): bool {
                        return $first === $second;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valuesOfTwoTemplatesBoundByUnionsShareTheCommonTypesOnceIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param TFirst $first
                     * @param TSecond $second
                     * @return TFirst|null
                     */
                    function keepSame($first, $second) {
                        if ($first === $second) {
                            echo strlen($first), strlen($second);

                            return $first;
                        }

                        return null;
                    }',
            ],
            'valuesOfTwoTemplatesWhoseBoundsShareOnlyTheEmptyArrayCanBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst of array<int, int>|int
                     * @template TSecond of array<int, string>|string
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isSame($first, $second): bool {
                        if ($first === $second) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'valuesOfTwoTemplatesBoundByUnionsCanBeLooselyEqualWithDifferentTypes' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isIntEqualTo($first, $second): bool {
                        if ($first == $second) {
                            return is_int($first);
                        }

                        return false;
                    }',
            ],
            'itemsOfTwoArraysOfTemplatesBoundByUnionsCanBeLooselyEqualWithDifferentTypes' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param array<TFirst> $first
                     * @param array<TSecond> $second
                     */
                    function areEqual(array $first, array $second): bool {
                        if ($first == $second) {
                            foreach ($first as $item) {
                                if (is_int($item)) {
                                    return true;
                                }
                            }
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemsOfTwoListsOfTemplatesBoundByUnionsCanBeLooselyEqualWithDifferentTypes' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param list<TFirst> $first
                     * @param list<TSecond> $second
                     */
                    function areEqual(array $first, array $second): bool {
                        if ($first == $second) {
                            foreach ($first as $item) {
                                if (is_int($item)) {
                                    return true;
                                }
                            }
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'itemsOfTwoShapesOfTemplatesBoundByUnionsCanBeLooselyEqualWithDifferentTypes' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param array{a: TFirst} $first
                     * @param array{a: TSecond} $second
                     */
                    function areEqual(array $first, array $second): bool {
                        if ($first == $second) {
                            return is_int($first["a"]);
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'theItemsOfAnArrayLooselyEqualToAListOrAShapeKeepTheTemplateOfTheArray' => [
                'code' => '<?php
                    /** @param int|string $v */
                    function takesIntOrString($v): void {}

                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param array<int, TFirst> $first
                     * @param list<TSecond> $second
                     */
                    function arrayVsList(array $first, array $second): void {
                        if ($first == $second) {
                            /** @psalm-check-type $first = list<TFirst> */;
                            foreach ($first as $item) {
                                takesIntOrString($item);
                                if (is_int($item)) {
                                    takesIntOrString($item);
                                }
                            }
                        }
                    }

                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param array<string, TFirst> $first
                     * @param array{a: TSecond} $second
                     */
                    function arrayVsShape(array $first, array $second): void {
                        if ($first == $second) {
                            takesIntOrString($first["a"]);
                        }
                    }

                    /**
                     * @template TFirst of int|string
                     * @template TSecond of string|bool
                     * @param list<TFirst> $first
                     * @param array<int, TSecond> $second
                     */
                    function listVsArray(array $first, array $second): void {
                        if ($first == $second) {
                            /** @psalm-check-type $second = list<TSecond> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'valuesOfTwoTemplatesBoundByDisjointScalarsCanBeLooselyEqual' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int
                     * @template TSecond of string
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function same($first, $second): bool {
                        if ($first == $second) {
                            return true;
                        }

                        return false;
                    }',
            ],
            'templateIdenticalToATemplateBoundByItsNullableBoundIsNotNull' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int
                     * @template TSecond of int|null
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function absIfSame($first, $second): int {
                        return $first === $second ? abs($first) : 0;
                    }',
            ],
            'templatesIntersectedWithAnInterfaceAndAClassCanBeIdentical' => [
                'code' => '<?php
                    interface HasId {}
                    interface HasName {}
                    class User {}

                    /**
                     * @template TFirst of HasId
                     * @template TSecond of HasId
                     * @param TFirst&HasName $first
                     * @param TSecond&User $second
                     */
                    function isSame($first, $second): bool {
                        return $first === $second;
                    }',
            ],
            'templatesOfFloatOrBoolAndIntOrBoolShareBoolOnceIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst of float|bool
                     * @template TSecond of int|bool
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function boolIfSame($first, $second): ?bool {
                        return $first === $second ? $first : null;
                    }',
            ],
            'templateBoundIsNarrowedByAnIdenticalValueOfTheOtherSide' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takesPositiveInt(int $i): void {}
                    /** @param list<string> $l */
                    function takesListOfStrings(array $l): void {}
                    /** @param numeric-string $s */
                    function takesNumericString(string $s): void {}

                    /**
                     * @template T of positive-int
                     * @param T $t
                     */
                    function e1($t, int $i): void {
                        if ($i === $t) {
                            takesPositiveInt($i);
                        }
                    }

                    /**
                     * @template T of list<string>
                     * @param T $t
                     */
                    function e2($t, array $a): void {
                        if ($a === $t) {
                            takesListOfStrings($a);
                        }
                    }

                    /**
                     * @template T of numeric
                     * @param T $t
                     */
                    function e3($t, string $s): void {
                        if ($t === $s) {
                            takesNumericString($s);
                        }
                    }

                    /**
                     * @template T of numeric
                     * @param T $t
                     */
                    function e4($t): void {
                        if (is_string($t)) {
                            takesNumericString($t);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureReturningNullStillBindsATemplateOfTheCalledFunction' => [
                'code' => '<?php
                    /**
                     * @template X
                     * @param callable(): X $f
                     * @return X
                     */
                    function produce(callable $f) {
                        return $f();
                    }

                    function maybe(): ?int {
                        return null;
                    }

                    $a = produce(fn() => null);
                    $b = produce(maybe(...));
                    $c = array_map(fn(int $i) => null, [1, 2]);',
                'assertions' => [
                    '$a===' => 'null',
                    '$b===' => 'int|null',
                    '$c===' => 'list{null, null}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnedClosureReturningNullAcceptedWhereTheTemplateAllowsNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TNullable of ?int
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(private $value) {}

                        /** @return Closure(): (T|null) */
                        public function orNull(): Closure {
                            return fn() => null;
                        }

                        /** @return Closure(): TNullable */
                        public function nullableBound(): Closure {
                            return fn() => null;
                        }

                        /** @return Closure(): ?string */
                        public function nullableString(): Closure {
                            return fn() => null;
                        }

                        /** @return Closure(): T */
                        public function value(): Closure {
                            return fn() => $this->value;
                        }

                        /** @return Closure(): Closure(): T */
                        public function nested(): Closure {
                            return fn() => fn() => $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullAcceptedAsTheDefaultOfATemplateParameterAndComparedWithIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return T|int
                     */
                    function orZero($x = null) {
                        return $x === null ? 0 : $x;
                    }',
            ],
            'templateOfWhichEachBoundPartFitsAUnionWithATemplate' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                        case Spades;
                    }

                    /**
                     * @template T of int|string
                     * @template U of object
                     * @param T $t
                     * @param U $u
                     * @return int|string|U
                     */
                    function scalars($t, $u) {
                        return $t;
                    }

                    /**
                     * @template T of Suit
                     * @template U of int
                     * @param T $t
                     * @param U $u
                     * @return Suit::Hearts|Suit::Spades|U
                     */
                    function cases($t, $u) {
                        return $t;
                    }

                    /**
                     * @template U of object
                     * @template T of U|null
                     * @param T $t
                     * @param U $u
                     * @return U|null
                     */
                    function boundedByATemplate($t, $u) {
                        return $t;
                    }

                    /**
                     * @template T
                     * @template U of T|int
                     * @param U $u
                     * @param T $t
                     * @return T|int
                     */
                    function boundedByAnUnboundedTemplate($u, $t) {
                        return $u;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'templateWhereStaticOrAnIntersectedShapeIsExpected' => [
                'code' => '<?php
                    class Id {
                        /** @param static|null $_id */
                        public function equals(?self $_id): bool {
                            return true;
                        }
                    }

                    final class Foo {
                        public int $a = 1;
                    }

                    /**
                     * @template T of Id
                     * @param T $a
                     * @param T $b
                     */
                    function same(Id $a, Id $b): bool {
                        return $a->equals($b);
                    }

                    /**
                     * @template T of Foo
                     * @template U of int
                     * @param T $t
                     * @param U $_u
                     * @return (object{a: int}&T)|U
                     */
                    function shape($t, $_u) {
                        return $t;
                    }',
            ],
            'templateWhereStaticIntersectedWithItIsExpected' => [
                'code' => '<?php
                    abstract class Q {
                        /**
                         * @template T of static
                         * @param T $t
                         * @return static&T
                         */
                        public function staticBound($t) {
                            return $t;
                        }

                        /**
                         * @template T of Q
                         * @param T $t
                         * @return static&T
                         */
                        public function classBound($t) {
                            return $t;
                        }

                        /**
                         * @template T of Q
                         * @param T $t
                         * @return (static&T)|int
                         */
                        public function inAUnion($t) {
                            return $t;
                        }
                    }',
            ],
            'templateBoundedByTemplatesOfTheReturnedUnion' => [
                'code' => '<?php
                    /**
                     * @template U of object
                     * @template V of int
                     * @template T of U|V
                     * @param T $t
                     * @param U $_u
                     * @param V $_v
                     * @return U|V
                     */
                    function run($t, $_u, $_v) {
                        return $t;
                    }',
            ],
            'arrayKeyTemplateAsAnIntAStringOrAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @template U of object
                     * @param T $t
                     * @param U $_u
                     * @return int|string|U
                     */
                    function run($t, $_u) {
                        return $t;
                    }',
            ],
            'keyOfTemplateAsAUnionOfItsBoundAndAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @template U
                     * @param T $_a
                     * @param K $k
                     * @param U $_u
                     * @return key-of<T>|U
                     */
                    function run(array $_a, $k, $_u) {
                        return $k;
                    }',
            ],
            'intersectedTemplateOfWhichEachBoundPartFits' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    function takesEither(A|B $_x): void {}
                    function takesNamed(Countable $_x): void {}

                    /** @param A|(B&Countable) $_x */
                    function takesIntersection(object $_x): void {}

                    /**
                     * @template T of A|B|null
                     * @param T&Countable $x
                     */
                    function run(object $x): void {
                        takesEither($x);
                        takesNamed($x);
                        takesIntersection($x);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templateWithStaticOrIntersectionInTheReturnType' => [
                'code' => '<?php
                    interface Named {}
                    class Bar {}
                    class Foo {
                        /**
                         * @template T of Bar|static
                         * @param T $t
                         * @return Bar|static
                         */
                        public function staticBound($t) {
                            return $t;
                        }

                        /**
                         * @template T of Bar
                         * @param T&Named $t
                         * @return (T&Named)|static
                         */
                        public function intersection($t) {
                            return $t;
                        }

                        /**
                         * @template T of Bar|null
                         * @param T $t
                         * @return T|static
                         */
                        public function itself($t) {
                            return $t;
                        }
                    }',
            ],
            'closureReturningNullAcceptedWhereTheFunctionTemplateAllowsNull' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TNullable of ?int
                     * @param T $x
                     * @param TNullable $y
                     */
                    function f($x, $y): void {
                        /** @param callable(): (T|null) $f */
                        $orNull = function (callable $f): void {};
                        $orNull(fn() => null);
                        $orNull(fn() => rand(0, 1) ? $x : null);

                        /** @param callable(): TNullable $f */
                        $nullableBound = function (callable $f): void {};
                        $nullableBound(fn() => null);

                        /** @param callable(): mixed $f */
                        $anything = function (callable $f): void {};
                        $anything(fn() => null);

                        /** @param callable(): void $f */
                        $noResult = function (callable $f): void {};
                        $noResult(fn() => null);

                        /** @param Closure(): T $f */
                        $same = function (Closure $f): void {};
                        $same(fn() => $x);
                    }',
            ],
            'templateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @return T&array{user_id: int}
                     */
                    function appendUser(array $data): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T
                     * @param T $data
                     * @return T&array{user_id: int}
                     */
                    function appendUserToAnything($data): array {
                        throw new RuntimeException();
                    }

                    /** @var array<string, int> */
                    $generic = [];

                    $a = appendUser(["name" => "x"]);
                    $b = appendUser($generic);
                    $c = appendUserToAnything(["name" => "x"]);',
                'assertions' => [
                    '$a===' => "array{name: 'x', user_id: int}",
                    '$b===' => 'array{user_id: int, ...<string, int>}',
                    '$c===' => "array{name: 'x', user_id: int}",
                ],
            ],
            'templateOfEmptyOrGenericArrayIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @return T&array{user_id: int}
                     */
                    function appendUser(array $data): array {
                        throw new RuntimeException();
                    }

                    /**
                     * @template T of array
                     * @param T $data
                     * @return T&array{id?: int}
                     */
                    function maybeId(array $data): array {
                        throw new RuntimeException();
                    }

                    /** @var array<string, string> */
                    $strings = [];

                    $a = appendUser([]);
                    $b = maybeId($strings);',
                'assertions' => [
                    '$a===' => 'array{user_id: int}',
                    '$b===' => 'array{id?: never, ...<string, string>}',
                ],
            ],
            'templateOfSeveralItemsIsBoundByEachWhateverItsDepth' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: T, b: list<T>} $x
                     * @return T
                     */
                    function shape(array $x) {
                        return $x["a"];
                    }

                    /**
                     * @template T
                     * @param list{T, list<T>} $x
                     * @return T
                     */
                    function pair(array $x) {
                        return $x[0];
                    }

                    /**
                     * @template T
                     * @param array{a: list<list<T>>, b: T, ...<string, list<T>>} $x
                     * @return T
                     */
                    function unsealed(array $x) {
                        return $x["b"];
                    }

                    /**
                     * @template T of array-key
                     * @param array<T, list<T>> $x
                     * @return list<T>
                     */
                    function keyAndValue(array $x) {
                        return array_keys($x);
                    }

                    /**
                     * @template T
                     * @param object{a: T, b: list<T>} $x
                     * @return T
                     */
                    function objectShape(object $x) {
                        return $x->a;
                    }

                    $shape = shape(["a" => 1, "b" => ["s"]]);
                    $emptyList = shape(["a" => 1, "b" => []]);
                    $pair = pair([1, ["s"]]);
                    $unsealed = unsealed(["a" => [["s"]], "b" => 1, "x" => [true]]);
                    $keyAndValue = keyAndValue([1 => ["s"]]);
                    $objectShape = objectShape((object) ["a" => 1, "b" => ["s"]]);',
                'assertions' => [
                    '$shape===' => "'s'|1",
                    '$emptyList===' => '1',
                    '$pair===' => "'s'|1",
                    '$unsealed===' => "'s'|1|true",
                    '$keyAndValue===' => "list<'s'|1>",
                    '$objectShape===' => "'s'|1",
                ],
            ],
            'alternativesInsideAnItemStillBindByTheirDeepestOne' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: T, b: T|iterable<T>} $x
                     * @return T
                     */
                    function alternatives(array $x) {
                        return $x["a"];
                    }

                    $list = alternatives(["a" => 1, "b" => ["s"]]);
                    $bare = alternatives(["a" => 1, "b" => "s"]);',
                'assertions' => [
                    '$list===' => "'s'|1",
                    '$bare===' => "'s'|1",
                ],
            ],
            'alternativeOfAnItemBoundAsAnotherItemIsStaysTheDeepest' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: list<T>, b: T|iterable<int, T>} $x
                     * @return T
                     */
                    function alternativeLast(array $x) {
                        return $x["a"][0];
                    }

                    /**
                     * @template T
                     * @param array{b: T|iterable<int, T>, a: list<T>} $x
                     * @return T
                     */
                    function alternativeFirst(array $x) {
                        return $x["a"][0];
                    }

                    /**
                     * @template T
                     * @param array{a: T|iterable<int, T>, b: T} $x
                     * @return T
                     */
                    function bareLast(array $x) {
                        return $x["b"];
                    }

                    $last = alternativeLast(["a" => ["s"], "b" => ["k" => "s"]]);
                    $first = alternativeFirst(["b" => ["k" => "s"], "a" => ["s"]]);
                    $bareLast = bareLast(["a" => ["k" => "s"], "b" => ["k" => "s"]]);',
                'assertions' => [
                    '$last===' => "'s'",
                    '$first===' => "'s'",
                    '$bareLast===' => "'s'|array{k: 's'}",
                ],
            ],
            'alternativesTakingPartsOfAnItemAreKeptWhateverTheOrderOfTheItems' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: list<T>, b: T|list<T>} $x
                     * @return T
                     */
                    function listLast(array $x) {
                        return $x["a"][0];
                    }

                    /**
                     * @template T
                     * @param array{b: T|list<T>, a: list<T>} $x
                     * @return T
                     */
                    function listFirst(array $x) {
                        return $x["a"][0];
                    }

                    /**
                     * @template T
                     * @param array{a: iterable<T>, b: T|iterable<T>} $x
                     * @return T
                     */
                    function iterableLast(array $x) {
                        throw new Exception();
                    }

                    /**
                     * @template T
                     * @param array{b: T|iterable<T>, a: iterable<T>} $x
                     * @return T
                     */
                    function iterableFirst(array $x) {
                        throw new Exception();
                    }

                    /**
                     * @param list<string> $list
                     * @param list<string>|int $list_or_int
                     * @param iterable<string> $iterable
                     * @param iterable<string>|int $iterable_or_int
                     */
                    function test(array $list, $list_or_int, iterable $iterable, $iterable_or_int): void {
                        $listLast = listLast(["a" => $list, "b" => $list_or_int]);
                        /** @psalm-check-type-exact $listLast = int|string */
                        $listFirst = listFirst(["b" => $list_or_int, "a" => $list]);
                        /** @psalm-check-type-exact $listFirst = int|string */
                        $iterableLast = iterableLast(["a" => $iterable, "b" => $iterable_or_int]);
                        /** @psalm-check-type-exact $iterableLast = int|string */
                        $iterableFirst = iterableFirst(["b" => $iterable_or_int, "a" => $iterable]);
                        /** @psalm-check-type-exact $iterableFirst = int|string */
                    }',
            ],
            'emptyAlternativeOfAnItemLeavesTheTypeToTheOtherItems' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array{a: T, b: T|iterable<T>} $x
                     * @return T
                     */
                    function emptyLast(array $x) {
                        return $x["a"];
                    }

                    /**
                     * @template T
                     * @param array{b: T|iterable<T>, a: T} $x
                     * @return T
                     */
                    function emptyFirst(array $x) {
                        return $x["a"];
                    }

                    $last = emptyLast(["a" => 1, "b" => []]);
                    $first = emptyFirst(["b" => [], "a" => 1]);',
                'assertions' => [
                    '$last===' => '1',
                    '$first===' => '1',
                ],
            ],
            'templateOfSeveralMembersOfAnIntersectionIsBoundByEach' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Source {}

                    /** @template-covariant T */
                    interface Group {}

                    /**
                     * @template T
                     * @param Source<T>&Group<list<T>> $x
                     * @return T
                     */
                    function first($x) {
                        throw new Exception();
                    }

                    /** @param Source<int>&Group<list<string>> $x */
                    function test($x): void {
                        $first = first($x);
                        /** @psalm-check-type-exact $first = int|string */
                    }',
            ],
            'itemPinnedByAnInvariantArgumentTakesTheTypeOfTheArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @template T
                     * @param array{a: T, b: Box<T>} $x
                     * @return T
                     */
                    function boxed(array $x) {
                        return $x["a"];
                    }

                    /**
                     * @template T
                     * @param array{a: T, b: list<T>} $x
                     * @param Box<T> $box
                     * @return Box<T>
                     */
                    function besideABox(array $x, Box $box): Box {
                        return $box;
                    }

                    /** @param Box<float> $box */
                    function testArguments(Box $box): void {
                        $pinned = besideABox(["a" => 1, "b" => [1.5]], $box);
                        /** @psalm-check-type-exact $pinned = Box<float> */
                    }

                    /** @param Box<float> $box */
                    function test(Box $box): float {
                        $pinned = boxed(["a" => 1, "b" => $box]);
                        /** @psalm-check-type-exact $pinned = float */
                        return $pinned;
                    }',
            ],
            'templateOfTheItemsAShapeDoesNotList' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @param array{id: int, ...<string, V>} $row
                     * @return array<string, V>
                     */
                    function options(array $row): array {
                        unset($row["id"]);
                        return $row;
                    }

                    $options = options(["id" => 1, "name" => "x"]);
                    $none = options(["id" => 1]);',
                'assertions' => [
                    '$options===' => "array<string, 'x'>",
                    '$none===' => 'array<string, mixed>',
                ],
            ],
            'templateOfTheKeysAShapeDoesNotList' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     * @param array{id: int, ...<K, V>} $row
                     * @return array{K, V}
                     */
                    function firstOption(array $row): array {
                        throw new RuntimeException();
                    }

                    /** @var array{id: int, name: string, ...<int, float>} */
                    $row = ["id" => 1, "name" => "x"];
                    $first = firstOption($row);',
                'assertions' => [
                    '$first===' => "list{'name'|int, float|string}",
                ],
            ],
            'templateOfTheStringKeysAShapeDoesNotListMayBeAnInt' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @param array{id: int, ...<K, mixed>} $row
                     * @return K
                     */
                    function firstKey(array $row) {
                        throw new RuntimeException();
                    }

                    /** @var array{id: int, ...<string, float>} */
                    $row = ["id" => 1];
                    $key = firstKey($row);
                    if (is_int($key)) {
                        echo "int";
                    }',
                'assertions' => [
                    '$key===' => 'string',
                ],
            ],
            'templateOfTheItemsAShapeDoesNotListGivenDisjointShapes' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @param array{id: int, kind: string, ...<string, V>} $row
                     * @return V
                     */
                    function firstOption(array $row) {
                        throw new RuntimeException();
                    }

                    /** @var array{id: int, kind: "a", x: float}|array{id: int, kind: "b", y: string} */
                    $row = ["id" => 1, "kind" => "a", "x" => 1.5];
                    $first = firstOption($row);',
                'assertions' => [
                    '$first===' => 'float|string',
                ],
            ],
            'templateOfTheItemsAShapeDoesNotListGivenAnImpossibleItem' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @param array{id: int, ...<string, V>} $row
                     * @return array<string, V>
                     */
                    function options(array $row): array {
                        unset($row["id"]);
                        return $row;
                    }

                    /** @var array{id: int, name?: never} */
                    $row = ["id" => 1];
                    $options = options($row);',
                'assertions' => [
                    '$options===' => 'array<string, mixed>',
                ],
            ],
            'templateOfTheItemsAShapeDoesNotListGivenAGenericArray' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @param array{id?: int, ...<string, V>} $row
                     * @return V
                     */
                    function firstOption(array $row) {
                        throw new RuntimeException();
                    }

                    /** @var array<string, int> */
                    $row = [];
                    $first = firstOption($row);',
                'assertions' => [
                    '$first===' => 'int',
                ],
            ],
            'templateOfTheItemsAListDoesNotList' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list{int, ...<T>} $list
                     * @return T
                     */
                    function second(array $list) {
                        throw new RuntimeException();
                    }

                    $second = second([1, "a", true]);',
                'assertions' => [
                    '$second===' => "'a'|true",
                ],
            ],
            'templateOfTheItemsAShapeReturnedByAClosureDoesNotList' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @param Closure(): array{id: int, ...<string, V>} $row
                     * @return V
                     */
                    function firstOption(Closure $row) {
                        throw new RuntimeException();
                    }

                    $first = firstOption(fn() => ["id" => 1, "name" => "x"]);',
                'assertions' => [
                    '$first===' => "'x'",
                ],
            ],
            'templateOfAListGivenAGenericArray' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $list
                     * @return T
                     */
                    function pick(array $list) {
                        throw new RuntimeException();
                    }

                    /** @var array<int, string> */
                    $array = [];
                    $item = pick($array);',
                'assertions' => [
                    '$item===' => 'string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'templateOfAListGivenAnUnsealedListWithSeveralItems' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $list
                     * @return T
                     */
                    function pick(array $list) {
                        throw new RuntimeException();
                    }

                    /** @var list{int, string, ...<float>} */
                    $list = [1, "a"];
                    $item = pick($list);',
                'assertions' => [
                    '$item===' => 'float|int|string',
                ],
            ],
            'templateIntersectedWithArrayShapes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $data
                     * @return T&array{a: int}&array{b: string}
                     */
                    function addAB($data): array {
                        throw new RuntimeException();
                    }

                    $a = addAB(["c" => 1.0]);',
                'assertions' => [
                    '$a===' => 'array{a: int, b: string, c: float(1)}',
                ],
            ],
            'paramOfTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T&array{id: int} $data
                     * @return T&array{id: int}
                     */
                    function withId(array $data): array {
                        $id = $data["id"];
                        echo $id + 1;

                        return $data;
                    }

                    $a = withId(["id" => 2, "name" => "x"]);',
                'assertions' => [
                    '$a===' => "array{id: 2, name: 'x'}",
                ],
            ],
            'propertyOfTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     */
                    final class Holder {
                        /** @var T&array{id: int} */
                        public array $v;

                        /** @param T&array{id: int} $v */
                        public function __construct(array $v) {
                            $this->v = $v;
                        }

                        public function id(): int {
                            return $this->v["id"];
                        }
                    }

                    $a = (new Holder(["id" => 1, "n" => "x"]))->v;

                    /** @var Holder<array{z: bool}> $holder */
                    $holder = new Holder(["id" => 1, "z" => true]);
                    $b = $holder->v;',
                'assertions' => [
                    '$a===' => "array{id: 1, n: 'x'}",
                    '$b===' => 'array{id: int, z: bool}',
                ],
            ],
            'docblockVarOfTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @param list<T> $list
                     * @return Generator<int, int>
                     */
                    function ids(array $data, array $list): Generator {
                        /** @var T&array{id: int} $data */
                        $a = $data;
                        yield $a["id"];

                        /** @var T&array{id: int} $item */
                        foreach ($list as $item) {
                            yield $item["id"];
                        }

                        /** @var T&array{id: int} $b */
                        $b = $data;
                        yield $b["id"];
                    }

                    /**
                     * @template T of array
                     * @param T $data
                     */
                    function id(array $data): int {
                        /** @var T&array{id: int} $data */
                        return $data["id"];
                    }',
            ],
            'nestedTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param list<T&array{id: int}> $rows
                     */
                    function firstId(array $rows): int {
                        return $rows[0]["id"] ?? 0;
                    }

                    /**
                     * @template T of array
                     */
                    final class Rows {
                        /** @var array<array-key, T&array{id: int}> */
                        public array $rows = [];

                        public function firstId(): int {
                            foreach ($this->rows as $row) {
                                return $row["id"];
                            }

                            return 0;
                        }
                    }',
            ],
            'classTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     */
                    final class Row {
                        /** @param T $values */
                        public function __construct(private array $values) {}

                        /** @return T&array{id: int} */
                        public function withId(): array {
                            throw new RuntimeException();
                        }

                        public function id(): int {
                            return $this->withId()["id"];
                        }
                    }

                    $a = (new Row(["name" => "x"]))->withId();',
                'assertions' => [
                    '$a===' => "array{id: int, name: 'x'}",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonFirstGenericMemberInIntersection' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrap($x): mixed {
                        return $x->get();
                    }

                    /** @return Marker&Box<int> */
                    function bm(): Box {
                        throw new RuntimeException();
                    }

                    $a = unwrap(bm());',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'reversedIntersectionOrdersBetweenParamAndArgument' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrapMarkerFirst($x): mixed {
                        return $x->get();
                    }

                    /**
                     * @template TV
                     * @param Box<TV>&Marker $x
                     * @return TV
                     */
                    function unwrapBoxFirst($x): mixed {
                        return $x->get();
                    }

                    /** @return Box<int>&Marker */
                    function boxFirst(): Box {
                        throw new RuntimeException();
                    }

                    /** @return Marker&Box<string> */
                    function markerFirst(): Box {
                        throw new RuntimeException();
                    }

                    $a = unwrapMarkerFirst(boxFirst());
                    $b = unwrapBoxFirst(markerFirst());',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'concreteAndInheritedClassesInIntersectedGenericParam' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /** @implements Box<int> */
                    final class IntBox implements Marker, Box {
                        public function get(): int {
                            return 1;
                        }
                    }

                    /** @implements Box<string> */
                    final class StringBox implements Box {
                        public function get(): string {
                            return "x";
                        }
                    }

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrap($x): mixed {
                        return $x->get();
                    }

                    /** @return Marker&StringBox */
                    function markerAndSub(): StringBox {
                        throw new RuntimeException();
                    }

                    /** @return StringBox&Marker */
                    function subAndMarker(): StringBox {
                        throw new RuntimeException();
                    }

                    $a = unwrap(new IntBox());
                    $b = unwrap(markerAndSub());
                    $c = unwrap(subAndMarker());',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'multipleGenericMembersInIntersectionInAnyOrder' => [
                'code' => '<?php
                    /** @template T */
                    interface BoxA {
                        /** @return T */
                        public function getA(): mixed;
                    }
                    /** @template T */
                    interface BoxB {
                        /** @return T */
                        public function getB(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TA
                     * @template TB
                     * @param BoxA<TA>&BoxB<TB> $x
                     * @return array{TA, TB}
                     */
                    function pair($x): array {
                        return [$x->getA(), $x->getB()];
                    }

                    /**
                     * @template TA
                     * @template TB
                     * @param Marker&BoxA<TA>&BoxB<TB> $x
                     * @return array{TA, TB}
                     */
                    function markedPair($x): array {
                        return [$x->getA(), $x->getB()];
                    }

                    /** @return BoxB<string>&BoxA<int> */
                    function ba(): BoxA {
                        throw new RuntimeException();
                    }

                    /** @return BoxB<bool>&Marker&BoxA<float> */
                    function mba(): BoxA {
                        throw new RuntimeException();
                    }

                    $a = pair(ba());
                    $b = markedPair(mba());',
                'assertions' => [
                    '$a===' => 'list{int, string}',
                    '$b===' => 'list{float, bool}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nonFirstIterableObjectWithPropertiesAndTemplateInIntersection' => [
                'code' => '<?php
                    interface Marker {}

                    /**
                     * @template TK
                     * @template TV
                     * @param Marker&iterable<TK, TV> $x
                     * @return array{TK, TV}
                     */
                    function firstEntry($x): array {
                        foreach ($x as $k => $v) {
                            return [$k, $v];
                        }
                        throw new RuntimeException();
                    }

                    /**
                     * @template TV
                     * @param Marker&object{value: TV} $x
                     * @return TV
                     */
                    function getProp(object $x): mixed {
                        return $x->value;
                    }

                    /**
                     * @template T of object
                     * @template TV
                     * @param T&Box<TV> $x
                     * @return list{T, TV}
                     */
                    function withBox(object $x): array {
                        return [$x, $x->get()];
                    }

                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }

                    /** @return Marker&ArrayObject<string, int> */
                    function ma(): ArrayObject {
                        throw new RuntimeException();
                    }

                    /** @return Marker&object{value: bool} */
                    function mo(): object {
                        throw new RuntimeException();
                    }

                    /** @return Marker&Box<int> */
                    function mb(): Box {
                        throw new RuntimeException();
                    }

                    $a = firstEntry(ma());
                    $b = getProp(mo());
                    $c = withBox(mb())[1];',
                'assertions' => [
                    '$a===' => 'list{string, int}',
                    '$b===' => 'bool',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nestedUnionAndBoundedIntersectionsInferTemplate' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /** @template T */
                    final class Outer {}

                    /**
                     * @template TV
                     * @param Outer<Marker&Box<TV>> $x
                     * @return TV
                     */
                    function unwrapOuter(Outer $x): mixed {
                        throw new RuntimeException();
                    }

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return Marker&Box<TV>
                     */
                    function identity($x): Box {
                        return $x;
                    }

                    /**
                     * @template TV
                     * @template TBox of Marker&Box<TV>
                     * @param TBox $x
                     * @return TV
                     */
                    function unwrapBounded($x): mixed {
                        return $x->get();
                    }

                    /** @return Outer<Box<int>&Marker> */
                    function outerBox(): Outer {
                        throw new RuntimeException();
                    }

                    /** @return (Marker&Box<int>)|(Marker&Box<string>) */
                    function unionBox(): Box {
                        throw new RuntimeException();
                    }

                    /** @return Marker&Box<float> */
                    function floatBox(): Box {
                        throw new RuntimeException();
                    }

                    $a = unwrapOuter(outerBox());
                    $b = identity(unionBox());
                    $c = unwrapBounded(floatBox());',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'Marker&Box<int|string>',
                    '$c===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'rawBaseInIntersectionDoesNotLeakUnboundClassTemplates' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template T
                     */
                    interface Selectable {}

                    /**
                     * @template TKey of array-key
                     * @template T
                     * @extends Selectable<TKey, T>
                     */
                    interface Collection extends Selectable {}

                    /**
                     * @template TKey of array-key
                     * @template T
                     * @implements Collection<TKey, T>
                     * @implements Selectable<TKey, T>
                     */
                    final class ArrayCollection implements Collection, Selectable {
                        /** @param array<TKey, T> $elements */
                        public function __construct(array $elements = []) {}
                    }

                    /**
                     * @template TKey of array-key
                     * @template T
                     * @implements Collection<TKey, T>
                     * @implements Selectable<TKey, T>
                     */
                    final class PersistentCollection implements Collection, Selectable {
                        /** @param Collection<TKey, T>&Selectable<TKey, T> $coll */
                        public function __construct(Collection $coll) {}
                    }

                    /**
                     * @param array<mixed> $items
                     * @param (Collection&Selectable)|null $existing
                     */
                    function wrapCollection(?Collection $existing, array $items): void {
                        $value = $existing ?? new ArrayCollection($items);

                        $p = new PersistentCollection($value);
                        /** @psalm-check-type-exact $p = PersistentCollection<array-key, mixed> */
                        $x = $p;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
        ];
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'destructuringATemplateBoundedByAnInt' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $m
                     */
                    function f(int $m): void {
                        [$a] = $m;
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'destructuringATemplateBoundedByACallable' => [
                'code' => '<?php
                    /**
                     * @template T of callable
                     * @param T $handler
                     */
                    function f(callable $handler): void {
                        [$class, $method] = $handler;
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
            ],
            'closureBeforeTheArgumentBindingItsParamTemplateIsChecked' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param callable(T): U $c
                     * @param list<T> $a
                     * @return list<U>
                     */
                    function map(callable $c, array $a): array {
                        return array_map($c, $a);
                    }

                    /** @var list<int> $ints */
                    $ints = [];

                    map(fn($i) => $i->foo(), $ints);',
                'error_message' => 'InvalidMethodCall',
            ],
            'closureBeforeSeveralArgumentsBindingItsParamTemplateIsChecked' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $callback
                     * @param T $first
                     * @param T $second
                     */
                    function both(callable $callback, $first, $second): void {
                        $callback($first);
                        $callback($second);
                    }

                    both(function ($x): void { echo strlen($x); }, "a", [1]);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:60',
            ],
            'closureGivenToAConstructorBeforeSeveralArgumentsBindingItsClassTemplateIsChecked' => [
                'code' => '<?php
                    /** @template T */
                    final class Both {
                        /**
                         * @param callable(T): void $callback
                         * @param T $first
                         * @param T $second
                         */
                        public function __construct(callable $callback, $first, $second) {
                            $callback($first);
                            $callback($second);
                        }
                    }

                    new Both(function ($x): void { echo strlen($x); }, "a", [1]);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'closureGivenToAConstructorBeforeTheArgumentBindingItsClassTemplateIsChecked' => [
                'code' => '<?php
                    /** @template T */
                    class Each {
                        /**
                         * @param callable(T): void $callback
                         * @param list<T> $items
                         */
                        public function __construct(callable $callback, array $items) {
                            foreach ($items as $item) {
                                $callback($item);
                            }
                        }
                    }

                    new Each(function ($x): void { $x->foo(); }, [1]);',
                'error_message' => 'InvalidMethodCall',
            ],
            'offsetOfATemplateWithoutOffsetsIsStillPossiblyInvalidOutsideOfIsset' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T|string $s
                     */
                    function boundNumber($s): string {
                        return $s[0];
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'offsetOfATemplateBoundedByAnObjectWithoutOffsetsIsStillPossiblyInvalidInIsset' => [
                'code' => '<?php
                    /**
                     * @template T of int|stdClass
                     * @param T|string $s
                     */
                    function boundObject($s): bool {
                        return isset($s[0]);
                    }',
                'error_message' => 'PossiblyInvalidArrayAccess',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'iterableCheckOfATemplateWhoseBoundIsNotIterable' => [
                'code' => '<?php
                    /**
                     * @template I of int
                     * @param I $i
                     */
                    function f($i): void {
                        if (is_iterable($i)) {
                            echo "iterable";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'isFloatNarrowsTheBoundOfAnIntOrFloatTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int|float
                     * @param T $i
                     */
                    function f($i): void {
                        if (is_float($i)) {
                            if (is_int($i)) {
                                echo "never";
                            }
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - Docblock-defined type T:fn-f as float for $i is never int',
            ],
            'isFloatOfATemplateBoundByIntIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     */
                    function f($i): void {
                        if (is_float($i)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Docblock-defined type T:fn-f as int for $i is never float',
            ],
            'isNumericOfATemplateBoundByBoolIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of bool
                     * @param T $i
                     */
                    function f($i): void {
                        if (is_numeric($i)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Docblock-defined type T:fn-f as bool for $i is never numeric',
            ],
            'notNullOfATemplateBoundByNullIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of null
                     * @param T $i
                     */
                    function f($i): void {
                        if (!is_null($i)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:30 - Docblock-defined type T:fn-f as null for $i is always null',
            ],
            'nullCheckOfATemplateIntersectedWithAClassIsAContradiction' => [
                'code' => '<?php
                    final class C {}

                    /**
                     * @template V of C|null
                     * @param V&C $value
                     */
                    function f(mixed $value): void {
                        if ($value === null) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallComparedWithATemplateWithANullableBoundIntersectedWithAnUnboundedOneIsPossiblyNull' => [
                'code' => '<?php
                    interface I {}
                    final class Holder {
                        public function name(): string {
                            return "x";
                        }
                    }

                    /**
                     * @template T of I|null
                     * @template U
                     * @param T&U $x
                     */
                    function f(?Holder $h, mixed $x): string {
                        if ($h?->name() === $x) {
                            return $h->name();
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallComparedWithUnboundedTemplatesIntersectedWithEachOtherIsPossiblyNull' => [
                'code' => '<?php
                    interface I {}
                    final class Holder {
                        public function name(): string {
                            return "x";
                        }
                    }

                    /**
                     * @template T
                     * @template U
                     * @param T&U $x
                     */
                    function f(?Holder $h, mixed $x): string {
                        if ($h?->name() === $x) {
                            return $h->name();
                        }

                        return "";
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundByAClassOrNullIsPossiblyNull' => [
                'code' => '<?php
                    final class C {
                        public function c(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template V of C|null
                     * @param V $value
                     */
                    function f(mixed $value): int {
                        return $value->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'selfBoundedTemplateRejectsAnObjectWhoseClassTemplatesAreSwappedInWhatItComparesTo' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    interface Currency {}
                    final class Eur implements Currency {}
                    final class Usd implements Currency {}

                    /**
                     * @template A of Currency
                     * @template B of Currency
                     * @implements Comparable<Pair<B, A>>
                     */
                    final class Pair implements Comparable {}

                    /**
                     * @template U of Comparable<U>
                     * @param U $a
                     * @return U
                     */
                    function f(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    /** @param Pair<Eur, Usd> $pair */
                    function g(Pair $pair): void
                    {
                        f($pair);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:27 - Argument 1 of f expects Comparable<Pair<Eur, Usd>>, but Pair<Eur, Usd> provided',
            ],
            'classStringOfAMethodTemplateReturnedWithAContravariantTemplateInItsBound' => [
                'code' => '<?php
                    /** @template-contravariant V */
                    interface Sink {}

                    /** @template-contravariant T */
                    interface Registry {
                        /**
                         * @template U of Sink<T>
                         * @return class-string<U>
                         */
                        public function pick(): string;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Template param T of Registry is marked contravariant and cannot be used here',
            ],
            'functionTemplateBoundedByAClassWhoseTemplateHasAnotherSelfBound' => [
                'code' => '<?php
                    /** @template T of Model<T> */
                    abstract class Model {}

                    /** @template T of Model<T> */
                    abstract class Other {}

                    /**
                     * @template Q of Other<Q>
                     * @param Q $x
                     */
                    function bad(Other $x): void {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'intOffsetOfATemplateBoundToAListShapeStillChecksTheOffset' => [
                'code' => '<?php
                    /**
                     * @template S of array{string, int}
                     * @param S $s
                     */
                    function tpl(array $s): void {
                        echo $s[2];
                    }',
                'error_message' => 'InvalidArrayOffset',
            ],
            'closureWithAnotherParamTypeGivenToAConstructorAfterTheArgumentBindingItsClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Events {
                        /**
                         * @param T $value
                         * @param Closure(T): void $listener
                         */
                        public function __construct(public mixed $value, Closure $listener) {
                            $listener($value);
                        }
                    }

                    new Events("a", function (int $value): void {
                        echo $value;
                    });',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['PossiblyUnusedProperty'],
                'php_version' => '8.1',
            ],
            'typeCheckOfATemplateBoundedByAUnionWithAnotherTemplateThatCannotHold' => [
                'code' => '<?php
                    /**
                     * @template I of int|string
                     * @template P of list<I>|I|null
                     * @param P $p
                     */
                    function f($p): void {
                        if (is_object($p)) {
                            echo "object";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'genericObjectsWithTemplatesOfDisjointBoundsAsTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template TInt of int
                     * @template TString of string
                     * @param Box<TInt> $first
                     * @param Box<TString> $second
                     */
                    function isSameBox(Box $first, Box $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericObjectsIntersectedWithClassesNoObjectIsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}
                    final class Left {}
                    final class Right {}

                    /**
                     * @template T
                     * @template U
                     * @param Box<T>&Left $a
                     * @param Box<U>&Right $b
                     */
                    function boxes($a, $b): bool {
                        return $a === $b;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericObjectsWithATemplateRepeatedWhereTheOtherHasTemplatesOfDisjointBoundsCannotBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B
                     */
                    final class Pair {}

                    /**
                     * @template T of int|string
                     * @template U of int
                     * @template V of string
                     * @param Pair<T, T> $p
                     * @param Pair<U, V> $q
                     */
                    function pairs($p, $q): bool {
                        return $p === $q;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericObjectsWithDifferentTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @param Box<int> $first
                     * @param Box<string> $second
                     */
                    function isSameBox(Box $first, Box $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericInterfaceAndUnrelatedFinalClassCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @param Producer<int> $first
                     * @param Box<string> $second
                     */
                    function isSame(Producer $first, Box $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'finalClassAndUnrelatedGenericInterfaceCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @param Box<string> $first
                     * @param Producer<int> $second
                     */
                    function isSame(Box $first, Producer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unrelatedGenericClassesCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    class Bag {}

                    /** @template T */
                    class Box {}

                    /**
                     * @param Bag<int> $first
                     * @param Box<string> $second
                     */
                    function isSame(Bag $first, Box $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'sameGenericInterfaceOfDifferentTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /**
                     * @param Producer<int> $first
                     * @param Producer<string> $second
                     */
                    function isSame(Producer $first, Producer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericInterfacesOfDifferentArgumentsForTheirSharedParentCannotBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @extends IteratorAggregate<int, T>
                     */
                    interface Producer extends IteratorAggregate {}

                    /**
                     * @template T
                     * @extends IteratorAggregate<int, T>
                     */
                    interface Consumer extends IteratorAggregate {}

                    /**
                     * @param Producer<int> $first
                     * @param Consumer<string> $second
                     */
                    function isSame(Producer $first, Consumer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'genericInterfaceAndItsChildOfDifferentTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /**
                     * @template T
                     * @extends Producer<T>
                     */
                    interface NamedProducer extends Producer {}

                    /**
                     * @param Producer<int> $first
                     * @param NamedProducer<string> $second
                     */
                    function isSame(Producer $first, NamedProducer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'childAndItsGenericInterfaceOfDifferentTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /**
                     * @template T
                     * @extends Producer<T>
                     */
                    interface NamedProducer extends Producer {}

                    /**
                     * @param NamedProducer<string> $first
                     * @param Producer<int> $second
                     */
                    function isSame(NamedProducer $first, Producer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intersectionWithAGenericInterfaceOfDifferentTypeArgumentsCannotBeIdentical' => [
                'code' => '<?php
                    /** @template T */
                    interface Producer {}

                    /** @template T */
                    interface Consumer {}

                    /**
                     * @param Producer<int>&Consumer<int> $first
                     * @param Consumer<string> $second
                     */
                    function isSame(Producer $first, Consumer $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templateBoundedByATemplateGivenMixedIsMixed' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param T $a
                     * @param U $b
                     * @return U
                     */
                    function second(mixed $a, mixed $b): mixed { return $b; }

                    function f(mixed $m): void {
                        $r = second($m, $m);
                    }',
                'error_message' => 'MixedAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'concatenatingATemplateBoundByStringableInAPureFunctionIsImpure' => [
                'code' => '<?php
                    /**
                     * @template T as Stringable
                     * @param T $n
                     * @psalm-pure
                     */
                    function f($n): string {
                        return $n . "x";
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'concatenatingATemplateBoundByAnObjectIsInvalid' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @param T $n
                     */
                    function f($n): string {
                        return $n . "x";
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isResourceOfATemplateBoundByIntIsImpossible' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     */
                    function f($i): void {
                        if (is_resource($i)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'classStringAndInvariantParamsOfDifferentClassesAreIncompatible' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @template T */
                    final class Box {}

                    /**
                     * @template T
                     * @param class-string<T> $class
                     * @param Box<T> $box
                     */
                    function inv(string $class, Box $box): void {}

                    /** @var Box<A> $box */
                    $box = new Box();
                    inv(B::class, $box);',
                'error_message' => 'InvalidArgument',
            ],
            'namedFunctionInsideATemplatedFunctionDoesNotSeeItsTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function outer($x): void {
                        /** @param T $v */
                        function inner($v): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36',
            ],
            'closureInsideANamedFunctionInsideATemplatedFunctionDoesNotSeeItsTemplates' => [
                'code' => '<?php
                    /** @template T */
                    function outer(): void {
                        function inner(): void {
                            $c = /** @param T $v */ function ($v): void {};
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:45',
            ],
            'closureInsideAMethodOfAClassDeclaredInATemplatedFunctionDoesNotSeeItsTemplates' => [
                'code' => '<?php
                    /** @template T */
                    function outer(): void {
                        final class Inside {
                            public function m(): void {
                                $c = /** @param T $w */ function ($w): void {};
                            }
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:49',
            ],
            'callableOfATemplateOfTheCallerStillChecksItsArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $xs
                     * @param callable(T): void $cb
                     */
                    function each(array $xs, callable $cb): void {}

                    /**
                     * @template U of string
                     * @param U $u
                     */
                    function g($u): void {
                        /** @param U $x */
                        $f = function ($x): void {};
                        each([1, 2], $f);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['UnusedParam', 'UnusedClosureParam'],
                'php_version' => '8.2',
            ],
            'closureParamRejectsAnObjectBoundToAnIntersectedTemplate' => [
                'code' => '<?php
                    final class C implements Countable {
                        public function count(): int {
                            return 0;
                        }
                    }

                    final class D implements Countable {
                        public function count(): int {
                            return 0;
                        }
                    }

                    /**
                     * @template T
                     * @param T&Countable $x
                     * @param callable(T&Countable):void $f
                     */
                    function apply($x, callable $f): void {
                        $f($x);
                    }

                    apply(new C(), function (D $d): void {});',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['UnusedClosureParam'],
                'php_version' => '8.0',
            ],
            'callableOfAListOfATemplateOfTheCallerStillChecksItsArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $xs
                     * @param callable(T): void $cb
                     */
                    function each(array $xs, callable $cb): void {}

                    /**
                     * @template U of string
                     * @param U $u
                     */
                    function g($u): void {
                        /** @param list<U> $x */
                        $f2 = function (array $x): void {};
                        each([[1]], $f2);
                    }',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => ['UnusedParam', 'UnusedClosureParam'],
                'php_version' => '8.2',
            ],
            'callableParamTypedWithATemplateOfTheCallerIsCheckedAgainstTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $xs
                     * @param callable(T): void $cb
                     */
                    function eachOf(array $xs, callable $cb): void {}

                    /**
                     * @template U of string
                     * @param U $u
                     */
                    function g($u): void {
                        /** @param U $x */
                        $f = function ($x): void {};
                        eachOf([1, 2], $f);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'callableParamTypedWithAListOfATemplateOfTheCallerIsCheckedAgainstTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $xs
                     * @param callable(T): void $cb
                     */
                    function eachOf(array $xs, callable $cb): void {}

                    /**
                     * @template U of string
                     * @param U $u
                     */
                    function g($u): void {
                        /** @param list<U> $x */
                        $f = function (array $x): void {};
                        eachOf([[1]], $f);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'typeCheckOfATemplateWhoseBoundCantHoldTheTypeIsStillAContradiction' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $s
                     */
                    function f($s): void {
                        if (is_int($s)) {
                            echo $s;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isCallableOfATemplateOfAFinalClassWithoutInvoke' => [
                'code' => '<?php
                    final class Failure {}

                    /**
                     * @template E of Failure
                     * @param E $exception
                     */
                    function check($exception): void {
                        if (is_callable($exception)) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'returnedClosureReturningNullForClosureReturningAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return Closure(): T */
                        public function empty(): Closure {
                            return fn() => null;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
            ],
            'returnedClosureReturningNullForCallableReturningAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @param K $key
                     * @return callable(): K
                     */
                    function lazy($key): callable {
                        return function () {
                            return null;
                        };
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'nullInAListOfAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @return list<T>
                     */
                    function listOfNull($x): array {
                        return [null];
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'arrayKeyInAListOfAFunctionTemplateBoundedByArrayKey' => [
                'code' => '<?php
                    /** @return array-key */
                    function getArrayKey() {
                        return 1;
                    }

                    /**
                     * @template Tk of array-key
                     * @param iterable<Tk, mixed> $_iterable
                     * @return list<Tk>
                     */
                    function keys(iterable $_iterable): array {
                        return [getArrayKey()];
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
            ],
            'returnedClosureYieldingNullForGeneratorOfAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return Closure(): Generator<int, T> */
                        public function values(): Closure {
                            return function () {
                                yield null;
                            };
                        }
                    }',
                'error_message' => 'InvalidReturnType - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36',
            ],
            'returnedClosureReturningNullInAnIterableOfAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @return Closure(): iterable<T> */
                        public function values(): Closure {
                            return fn() => [null];
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:44',
            ],
            'closureReturningNullForCallableReturningAFunctionTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Source {
                        /** @param callable(): T $f */
                        public function __construct(private $f) {}

                        /** @param callable(): T $f */
                        public function replace(callable $f): void {
                            $this->f = $f;
                        }

                        /** @return T */
                        public function get(): mixed {
                            return ($this->f)();
                        }
                    }

                    /**
                     * @template X
                     * @param Source<X> $s
                     */
                    function reset_(Source $s): void {
                        $s->replace(fn() => null);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:37',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureReturningNullForCallableReturningAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Source {
                        /** @param callable(): T $f */
                        public function replace(callable $f): void {}

                        public function clear(): void {
                            $this->replace(fn() => null);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:44',
            ],
            'closurePossiblyReturningNullForCallableReturningAFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     * @param callable(callable(): T): void $use
                     */
                    function f($x, callable $use): void {
                        $use(fn() => rand(0, 1) ? $x : null);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:30',
            ],
            'functionReturningNullForCallableReturningAFunctionTemplate' => [
                'code' => '<?php
                    /** @return null */
                    function nothing() {
                        return null;
                    }

                    /**
                     * @template T
                     * @param callable(callable(): T): void $use
                     */
                    function f(callable $use): void {
                        $use(nothing(...));
                        $use(\'nothing\');
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:30',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodTemplateBoundStillReportsTheClassStringOfANonFinalClassThatWasExcluded' => [
                'code' => '<?php
                    interface StampInterface {}

                    class Envelope {}

                    final class Box {
                        /**
                         * @template TStamp of StampInterface
                         * @param class-string<TStamp> $stampFqcn
                         * @return TStamp|null
                         */
                        public function last(string $stampFqcn): ?StampInterface {
                            return null;
                        }
                    }

                    /** @param class-string<Envelope|StampInterface> $class */
                    function handle(Box $box, string $class): void {
                        if (Envelope::class !== $class) {
                            $box->last($class);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'literalOutsideTheBoundOfATemplateIdenticalToIt' => [
                'code' => '<?php
                    /**
                     * @template T of "a"|"b"
                     * @param T $a
                     */
                    function run(string $a): void {
                        if ($a === "c") {}
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'literalTemplateIdenticalToItsBound' => [
                'code' => '<?php
                    /**
                     * @template T of "a"
                     * @param T $a
                     */
                    function run(string $a): void {
                        if ($a === "a") {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType',
            ],
            'otherTemplateIdenticalToALiteralIsNotTheReturnedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @template U of string
                     * @param T|U $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === "a") {
                            return $a;
                        }

                        throw new Exception();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'otherIntTemplateIdenticalToALiteralIsNotTheReturnedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @template U of int
                     * @param T|U $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === 5) {
                            return $a;
                        }

                        throw new Exception();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'stringNextToATemplateIdenticalToALiteralIsNotTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T|string $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === "a") {
                            return $a;
                        }

                        throw new Exception();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36',
            ],
            'intNextToAnUnboundedTemplateIdenticalToALiteralIsNotTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|int $a
                     * @return T
                     */
                    function run($a) {
                        if ($a === 5) {
                            return $a;
                        }

                        throw new Exception();
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36',
            ],
            'templateOfWhichOnlyOneBoundPartFitsAUnionWithAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @template U of object
                     * @param T $t
                     * @param U $u
                     * @return int|U
                     */
                    function run($t, $u) {
                        return $t;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32',
            ],
            'templateOfWhichOnlyOneBoundPartFitsAUnionWithStatic' => [
                'code' => '<?php
                    class Bar {}
                    class Foo {
                        /**
                         * @template T of int|Bar
                         * @param T $t
                         * @return Bar|static
                         */
                        public function run($t) {
                            return $t;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36',
            ],
            'templateOfWhichOnlyOneBoundPartFitsAnIntersectedIterable' => [
                'code' => '<?php
                    /**
                     * @template T of ArrayObject<int, int>|int
                     * @param T $t
                     * @return iterable<mixed, mixed>&Countable
                     */
                    function run($t) {
                        return $t;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'templateOfWhichOnlyOneBoundPartFitsAShapeIntersectedWithIt' => [
                'code' => '<?php
                    abstract class Shape implements Countable {
                        public int $a = 1;
                    }

                    final class Other {}

                    /**
                     * @template T of Shape|Other
                     * @param T $t
                     * @return object{a: int}&T
                     */
                    function run($t) {
                        return $t;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:32',
            ],
            'templateOfWhichOnlyOneBoundPartFitsAnInterfaceIntersectedWithItAndAShape' => [
                'code' => '<?php
                    abstract class Shape implements Countable {
                        public int $a = 1;
                    }

                    final class OtherShape {
                        public int $a = 1;
                    }

                    /**
                     * @template T of Shape|OtherShape
                     * @param T $t
                     * @return object{a: int}&T&Countable
                     */
                    function run($t) {
                        return $t;
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:32',
            ],
            'templateWhereStaticIntersectedWithAnInterfaceIsExpected' => [
                'code' => '<?php
                    interface Named {}

                    abstract class Q {
                        /**
                         * @template T of Q
                         * @param T $t
                         * @return static&Named
                         */
                        public function run($t) {
                            return $t;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36',
            ],
            'templateOfAClassOrAnIntWhereStaticOrAnIntIsExpected' => [
                'code' => '<?php
                    abstract class Q {
                        /**
                         * @template T of Q|int
                         * @param T $t
                         * @return static|int
                         */
                        public function run($t) {
                            return $t;
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36',
            ],
            'typePredicateImpossibleForATemplateBoundedByATemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @template U of T
                     * @param U $v
                     */
                    function f($v): void {
                        if (is_int($v)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'templateBoundedByMixedIsBoundedByMixedAgainAfterABranchNarrowingIt' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @template I
                     * @param I $foo
                     */
                    function bar($foo): void {
                        if (!is_string($foo)) {}
                        if (is_int($foo)) {}
                        takesInt($foo);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34 - Argument 1 of takesInt expects int, but parent type I:fn-bar as mixed provided',
            ],
            'templateBoundedByAUnionIsBoundedByItAgainAfterABranchNarrowingIt' => [
                'code' => '<?php
                    function takesInt(int $i): void {}

                    /**
                     * @template T of int|string
                     * @param T $value
                     */
                    function baz($value): void {
                        if (is_string($value)) {}
                        if (is_int($value)) {}
                        takesInt($value);
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:34 - Argument 1 of takesInt expects int, but T:fn-baz as int|string provided',
            ],
            'instanceofInterfaceKeepsTemplateBoundedByUnion' => [
                'code' => '<?php
                    interface HasName { public function getName(): string; }
                    class Plain {}
                    final class Named implements HasName {
                        public function getName(): string { return "named"; }
                    }

                    /**
                     * @template T of Plain|Named
                     * @param T $value
                     */
                    function narrow($value): void {
                        if ($value instanceof HasName) {
                            /** @psalm-trace $value */
                            echo $value->getName();
                        }
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - $value: T:fn-narrow as HasName&Plain|Named',
            ],
            'instanceofInterfaceDropsFinalClassFromTemplateBoundedByUnion' => [
                'code' => '<?php
                    interface HasName {}
                    final class Anonymous {}
                    final class Named implements HasName {}

                    /**
                     * @template T of Anonymous|Named
                     * @param T $value
                     */
                    function narrow($value): void {
                        if ($value instanceof HasName) {
                            /** @psalm-trace $value */
                            echo "named";
                        }
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - $value: T:fn-narrow as Named',
            ],
            'instanceofInterfaceOnTemplateBoundedByUnionStillReportsMethodOfOneClass' => [
                'code' => '<?php
                    interface HasName {}
                    class Plain {
                        public function plain(): void {}
                    }
                    final class Named implements HasName {}

                    /**
                     * @template T of Plain|Named
                     * @param T $value
                     */
                    function narrow($value): void {
                        if ($value instanceof HasName) {
                            $value->plain();
                        }
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:37 - Method Named::plain does not exist',
            ],
            'instanceofChildOfEachTypeOfTheUnionBoundOfTemplate' => [
                'code' => '<?php
                    /** @template V */
                    interface A {}

                    /** @template V */
                    interface B {}

                    /**
                     * @template U of int|string
                     * @implements A<U>
                     * @implements B<U>
                     */
                    final class Child implements A, B {}

                    /**
                     * @template T of A<int>|B<string>
                     * @param T $x
                     */
                    function unionBound($x): void
                    {
                        if ($x instanceof Child) {
                            /** @psalm-trace $x */
                            echo 1;
                        }
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:29 - $x: T:fn-unionbound as Child<int>|Child<string',
            ],
            'assertedTypeArgumentsOutsideThoseOfTheGenericBoundOfATemplate' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /**
                     * @template U
                     * @implements Box<U>
                     */
                    class ChildBox implements Box {}

                    /** @psalm-assert-if-true ChildBox<string> $x */
                    function isStringBox(object $x): bool
                    {
                        return $x instanceof ChildBox;
                    }

                    /**
                     * @template T of Box<int>
                     * @param T $x
                     */
                    function narrow($x): void
                    {
                        if (isStringBox($x)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:29 - Cannot resolve types for $x - docblock-defined type T:fn-narrow as Box<int> does not contain ChildBox<string',
            ],
            'instanceofChildWithOtherTypeArgumentsThanTheGenericBoundOfATemplate' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /** @implements Box<string> */
                    class StringBox implements Box {}

                    /**
                     * @template T of Box<int>
                     * @param T $x
                     */
                    function narrow($x): void
                    {
                        if ($x instanceof StringBox) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:29 - Cannot resolve types for $x - docblock-defined type T:fn-narrow as Box<int> does not contain StringBox',
            ],
            'instanceofClassUnrelatedToAnotherClassOfTheGenericBoundOfATemplate' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /**
                     * @template U
                     * @implements Box<U>
                     */
                    class ChildBox implements Box {}

                    /** @implements Box<int> */
                    class Sibling implements Box {}

                    /**
                     * @template T of Box<int>&Sibling
                     * @param T $x
                     */
                    function narrow($x): void
                    {
                        if ($x instanceof ChildBox) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:29 - Cannot resolve types for $x - docblock-defined type T:fn-narrow as Box<int>&Sibling does not contain ChildBox',
            ],
            'instanceofClassUnrelatedToTheClassATemplateIsIntersectedWith' => [
                'code' => '<?php
                    class Animal {}
                    class Cat extends Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @param T&Cat $x
                     */
                    function narrow($x): void
                    {
                        if ($x instanceof Dog) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - Cannot resolve types for $x - docblock-defined type (T:fn-narrow as Animal)&Cat does not contain Dog',
            ],
            'narrowNestedInvariantTypeArgumentToADisjointOne' => [
                'code' => '<?php
                    /** @template V */
                    interface Box {}

                    /** @psalm-assert-if-true array{c: Box<string>} $x */
                    function isOther(array $x): bool
                    {
                        return isset($x["c"]);
                    }

                    /** @param array{c: Box<int>} $x */
                    function narrow(array $x): void
                    {
                        if (isOther($x)) {
                            echo 1;
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'instanceofClassThatMayNotExistOfATemplateBoundedByAFinalGenericClass' => [
                'code' => '<?php
                    /** @template V */
                    final class FinalBox {}

                    /**
                     * @template T of FinalBox<int>
                     * @param T $x
                     */
                    function narrow($x): void
                    {
                        if (class_exists("OptionalBox") && $x instanceof OptionalBox) {
                            echo 1;
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - Cannot resolve types for $x - docblock-defined type T:fn-narrow as FinalBox<int> does not contain OptionalBox',
            ],
            'invalidTemplatedType' => [
                'code' => '<?php
                    namespace FooFoo;

                    /**
                     * @template T
                     * @param T $x
                     * @return T
                     */
                    function foo($x) {
                        return $x;
                    }

                    function bar(string $a): void { }

                    bar(foo(4));',
                'error_message' => 'InvalidScalarArgument',
            ],
            'invalidTemplatedStaticMethodType' => [
                'code' => '<?php
                    namespace FooFoo;

                    class A {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public static function foo($x) {
                            return $x;
                        }
                    }

                    function bar(string $a): void { }

                    bar(A::foo(4));',
                'error_message' => 'InvalidScalarArgument',
            ],
            'callableOfARecursiveCallTakesTheTemplateBoundOnce' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @param callable(T):void $f
                         */
                        public static function each(array $e, callable $f): void {
                            self::each([$e], function (int $_x): void {});
                        }
                    }',
                'error_message' => 'Type list<T:fn-vec::each as mixed> should be a subtype of int',
            ],
            'callableOfARecursiveCallTakesAMixedTemplateBound' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @param callable(T):void $f
                         */
                        public static function each(array $e, callable $f): void {
                            self::each([$e, 1], function (string $_x): void {});
                        }
                    }',
                'error_message' => 'Type 1|(list<T:fn-vec::each as mixed>) should be a subtype of string',
            ],
            'callableOfARecursiveCallTakesTheTemplateItself' => [
                'code' => '<?php
                    final class Vec {
                        /**
                         * @template T
                         * @param list<T> $e
                         * @param callable(T):void $f
                         */
                        public static function each(array $e, callable $f): void {
                            self::each($e, function (int $_x): void {});
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'recursiveCallGivenConflictingInvariantArguments' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    final class Utils {
                        /**
                         * @template T
                         * @param Inv<T> $a
                         * @param Inv<T> $b
                         * @param Inv<list<T>> $c
                         */
                        public static function pair(Inv $a, Inv $b, Inv $c): void {
                            self::pair($a, $c, $c);
                        }
                    }',
                'error_message' => 'Incompatible types found for T',
            ],
            'invariantListArgumentWithoutATemplateGivenAShape' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    /**
                     * @template T
                     * @param Inv<list<int>> $a
                     * @param T $b
                     */
                    function take(Inv $a, $b): void {}

                    /** @param Inv<list{int, int}> $a */
                    function give(Inv $a): void {
                        take($a, 1);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'invariantNonEmptyListArgumentWithoutATemplateGivenAShape' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    /**
                     * @template T
                     * @param Inv<non-empty-list<int>> $a
                     * @param T $b
                     */
                    function take(Inv $a, $b): void {}

                    /** @param Inv<list{int, int}> $a */
                    function give(Inv $a): void {
                        take($a, 1);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'invariantListOfAClassTemplateArgumentGivenAShape' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    /** @template T */
                    final class Repo {
                        /** @param Inv<list<T>> $a */
                        public function take(Inv $a): void {}
                    }

                    /**
                     * @param Repo<string> $repo
                     * @param Inv<list{string, string}> $a
                     */
                    function give(Repo $repo, Inv $a): void {
                        $repo->take($a);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'recursiveCallGivenAConflictingReference' => [
                'code' => '<?php
                    /** @template T */
                    interface Inv {}

                    final class Utils {
                        /**
                         * @template T
                         * @param T $a
                         * @param Inv<T> $b
                         * @param Inv<string> $c
                         */
                        public static function set($a, Inv &$b, Inv $c): void {
                            self::set($a, $c, $c);
                        }
                    }',
                'error_message' => 'Incompatible types found for T',
            ],
            'receiverBindingAClassTemplateToAListOfItselfChecksTheArgument' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}

                        /** @param T $v */
                        public function set(mixed $v): void {
                            $this->v = $v;
                        }

                        /** @param Box<list<T>> $b */
                        public function putInto(Box $b): void {
                            $b->set($this->v);
                        }
                    }',
                'error_message' => 'Argument 1 of Box::set expects list',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'invalidTemplatedInstanceMethodType' => [
                'code' => '<?php
                    namespace FooFoo;

                    class A {
                        /**
                         * @template T
                         * @param T $x
                         * @return T
                         */
                        public function foo($x) {
                            return $x;
                        }
                    }

                    function bar(string $a): void { }

                    bar((new A())->foo(4));',
                'error_message' => 'InvalidScalarArgument',
            ],
            'replaceChildTypeNoHint' => [
                'code' => '<?php
                    /**
                     * @template TKey as array-key
                     * @template TValue
                     * @param Traversable<TKey, TValue> $t
                     * @return array<TKey, TValue>
                     */
                    function f(Traversable $t): array {
                        $ret = [];
                        foreach ($t as $k => $v) $ret[$k] = $v;
                        return $ret;
                    }

                    function g():Generator { yield new stdClass; }

                    takesArrayOfStdClass(f(g()));

                    /** @param array<stdClass> $p */
                    function takesArrayOfStdClass(array $p): void {}',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'classTemplateAsIncorrectClass' => [
                'code' => '<?php
                    class Foo {}
                    class NotFoo {}

                    /**
                     * @template T as Foo
                     * @param T $x
                     * @return T
                     */
                    function bar($x) {
                        return $x;
                    }

                    bar(new NotFoo());',
                'error_message' => 'InvalidArgument',
            ],
            'classTemplateAsIncorrectInterface' => [
                'code' => '<?php
                    interface Foo {}
                    interface NotFoo {}

                    /**
                     * @template T as Foo
                     * @param T $x
                     * @return T
                     */
                    function bar($x) {
                        return $x;
                    }

                    function takesNotFoo(NotFoo $f) : void {
                        bar($f);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateFunctionMethodCallWithoutMethod' => [
                'code' => '<?php
                    namespace A\B;

                    class C {}

                    /**
                     * @template T as C
                     * @param T $some_t
                     */
                    function foo($some_t) : void {
                        $some_t->bar();
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'templateFunctionMethodCallWithoutAsType' => [
                'code' => '<?php
                    namespace A\B;

                    /**
                     * @template T
                     * @param T $some_t
                     */
                    function foo($some_t) : void {
                        $some_t->bar();
                    }',
                'error_message' => 'MixedMethodCall',
            ],
            'bindFirstTemplatedClosureParameterInvalidScalar' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param Closure(T):void $t1
                     * @param T $t2
                     */
                    function apply(Closure $t1, $t2) : void
                    {
                        $t1($t2);
                    }

                    apply(function(int $_i) : void {}, "hello");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'bindFirstTemplatedClosureParameterTypeCoercion' => [
                'code' => '<?php
                    /**
                     * @template T
                     *
                     * @param Closure(T):void $t1
                     * @param T $t2
                     */
                    function apply(Closure $t1, $t2) : void
                    {
                        $t1($t2);
                    }

                    class A {}
                    class AChild extends A {}

                    apply(function(AChild $_i) : void {}, new A());',
                'error_message' => 'ArgumentTypeCoercion',
            ],

            'callableDoesNotReturnItself' => [
                'code' => '<?php
                    $b =
                      /**
                       * @param callable():int $s
                       * @return string
                       */
                      function(callable $s) {
                        return "#" . $s();
                      };

                    /**
                     * @template T1
                     * @param callable(callable():T1):T1 $s
                     * @return void
                     */
                    function takesReturnTCallable(callable $s) {}

                    takesReturnTCallable($b);',
                'error_message' => 'InvalidArgument',
            ],
            'multipleArgConstraintWithMoreRestrictiveFirstArg' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @template T
                     * @param callable(T):void $c1
                     * @param callable(T):void $c2
                     * @param T $a
                     */
                    function foo(callable $c1, callable $c2, $a): void {
                      $c1($a);
                      $c2($a);
                    }

                    foo(
                      function(AChild $_a) : void {},
                      function(A $_a) : void {},
                      new A()
                    );',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'multipleArgConstraintWithMoreRestrictiveSecondArg' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @template T
                     * @param callable(T):void $c1
                     * @param callable(T):void $c2
                     * @param T $a
                     */
                    function foo(callable $c1, callable $c2, $a): void {
                      $c1($a);
                      $c2($a);
                    }

                    foo(
                      function(A $_a) : void {},
                      function(AChild $_a) : void {},
                      new A()
                    );',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'multipleArgConstraintWithLessRestrictiveThirdArg' => [
                'code' => '<?php
                    class A {}
                    class AChild extends A {}

                    /**
                     * @template T
                     * @param callable(T):void $c1
                     * @param callable(T):void $c2
                     * @param T $a
                     */
                    function foo(callable $c1, callable $c2, $a): void {
                      $c1($a);
                      $c2($a);
                    }

                    foo(
                      function(AChild $_a) : void {},
                      function(AChild $_a) : void {},
                      new A()
                    );',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'possiblyInvalidArgumentWithUnionFirstArg' => [
                'code' => '<?php

                    /**
                     * @template T
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function foo($a, $b) {
                      return rand(0, 1) ? $a : $b;
                    }

                    echo foo([], "hello");',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'possiblyInvalidArgumentWithUnionSecondArg' => [
                'code' => '<?php

                    /**
                     * @template T
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function foo($a, $b) {
                      return rand(0, 1) ? $a : $b;
                    }

                    echo foo("hello", []);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'preventTemplateTypeAsBeingUsedInsideFunction' => [
                'code' => '<?php
                    /**
                     * @template T of DateTime
                     * @param callable(T) $callable
                     */
                    function foo(callable $callable) : void {
                        $callable(new \DateTime());
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'preventWrongTemplateBeingPassed' => [
                'code' => '<?php
                    /**
                     * @template T of DateTime
                     * @template T2 of DateTime
                     * @param callable(T): T $parameter
                     * @param T2 $value
                     * @return T
                     */
                    function foo(callable $parameter, $value)
                    {
                        return $parameter($value);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'carryOfATypedClosureReturningAnotherType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    iterate(0, fn(int $x): string => "a");',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21' . ' - Type \'a\'|0 should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'carryOfAnUntypedClosureThatCannotTakeWhatItReturns' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    iterate(0, fn($x) => "a" . (string) ($x + 1));',
                'error_message' => 'PossiblyInvalidOperand - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:58',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'carryStartingAtAValueTheClosureDoesNotTake' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $init
                     * @param callable(T): T $f
                     * @return T
                     */
                    function iterate(mixed $init, callable $f): mixed {
                        return $f($init);
                    }

                    iterate("a", fn(int $x): int => $x);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:21' . ' - Type \'a\'|int should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByItselfRejectsAnObjectOfTheBoundOfAnother' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @implements Comparable<Version> */
                    final class Other implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @return T
                     */
                    function one(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    one(new Other());',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:25 - Argument 1 of one expects Comparable<Other>, but Other provided',
            ],
            'templateBoundedByItselfReportsANullableArgumentAsPossiblyNull' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @return T
                     */
                    function one(Comparable $a): Comparable
                    {
                        return $a;
                    }

                    function f(?Version $version): void
                    {
                        one($version);
                    }',
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:29 - Argument 1 of one cannot be null',
            ],
            'templateBoundedByItselfRejectsArgumentsOfDifferentTypes' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @implements Comparable<Build> */
                    final class Build implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function latest(Comparable $a, Comparable $b): Comparable
                    {
                        return $a;
                    }

                    latest(new Version(), new Build());',
                'error_message' => 'Incompatible types found for T (must have only one of Version, Build',
            ],
            'unionOfGenericObjectsForAMethodTakingOnlyTheInvariantInterfaceIsInvalid' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    interface Adder {
                        /**
                         * @template TKey
                         * @template TValue
                         * @param Arrayable<TKey, TValue> $items
                         */
                        public function add(Arrayable $items): void;
                    }

                    /** @param Arrayable<int, bool>|Arrayable<int, string> $items */
                    function test(Adder $adder, Arrayable $items): void {
                        $adder->add($items);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:33 - Incompatible types found for TValue',
            ],
            'unionOfGenericObjectsForGenericObjectOrArrayStillInvalid' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements IteratorAggregate<int, T>
                     */
                    final class Bag implements IteratorAggregate
                    {
                        /** @var list<T> */
                        private array $items;

                        /** @param list<T> $items */
                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        /** @return Iterator<int, T> */
                        public function getIterator(): Iterator
                        {
                            return new ArrayIterator($this->items);
                        }
                    }

                    /**
                     * @template T
                     * @param Bag<T>|array<T> $values
                     * @return list<T>
                     */
                    function fromBagOrArray($values): array
                    {
                        return is_array($values) ? array_values($values) : iterator_to_array($values, false);
                    }

                    /**
                     * @param Bag<int|string> $mixed
                     * @param Bag<string> $strings
                     * @return list<int|string>
                     */
                    function choose(Bag $mixed, Bag $strings, bool $all): array
                    {
                        $bag = $all ? $mixed : $strings;
                        return fromBagOrArray($bag);
                    }',
                'error_message' => 'Incompatible types found for T',
            ],
            'invariantGenericOrBareTemplateKeepsEqualityBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }

                    /**
                     * @template T
                     * @param Box<T>|T $a
                     * @param Box<T> $b
                     */
                    function pick(mixed $a, Box $b): void {}

                    /**
                     * @param Box<int>|int $a
                     * @param Box<int|string> $b
                     */
                    function useIt(Box|int $a, Box $b): void {
                        pick($a, $b);
                    }',
                'error_message' => 'Incompatible types found for T',
                'php_version' => '8.0',
            ],
            'invariantGenericOrBareTemplateInAListKeepsEqualityBound' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /**
                     * @template T
                     * @param list<Box<T>|T> $items
                     */
                    function run(array $items): void {}

                    /** @param Box<string> $box */
                    function test(Box $box): void {
                        run([$box, 12]);
                    }',
                'error_message' => 'Incompatible types found for T (12 is not in string',
                'php_version' => '8.0',
            ],
            'invariantNonIterableGenericOrIterableKeepsEqualityBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }

                    /**
                     * @template T
                     * @param Box<T>|iterable<T> $a
                     * @param Box<T> $b
                     */
                    function pick2(mixed $a, Box $b): void {}

                    /**
                     * @param Box<int>|list<int> $a
                     * @param Box<int|string> $b
                     */
                    function useIt3(Box|array $a, Box $b): void {
                        pick2($a, $b);
                    }',
                'error_message' => 'Incompatible types found for T',
                'php_version' => '8.0',
            ],
            'unionOfGenericObjectsForGenericObjectOrIterableWithDifferentKeyType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @implements IteratorAggregate<int, T>
                     */
                    final class Bag implements IteratorAggregate
                    {
                        /** @var list<T> */
                        private array $items;

                        /** @param list<T> $items */
                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        /** @return Iterator<int, T> */
                        public function getIterator(): Iterator
                        {
                            return new ArrayIterator($this->items);
                        }
                    }

                    /**
                     * @template T
                     * @param Bag<T>|iterable<string, T> $values
                     * @return list<T>
                     */
                    function fromBagOrStringIterable(iterable $values): array
                    {
                        return is_array($values) ? array_values($values) : iterator_to_array($values, false);
                    }

                    /**
                     * @param Bag<int|string> $mixed
                     * @param Bag<string> $strings
                     * @return list<int|string>
                     */
                    function choose(Bag $mixed, Bag $strings, bool $all): array
                    {
                        $bag = $all ? $mixed : $strings;
                        return fromBagOrStringIterable($bag);
                    }',
                'error_message' => 'Incompatible types found for T',
            ],
            'unionOfGenericObjectsForIterableOfIntersectedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}
                    interface Foo {}
                    interface Bar {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     * @param Arrayable<TKey, TValue>|iterable<TKey, TValue&Foo> $items
                     */
                    function own($items): void {}

                    /** @param Coll<int, Bar>|Coll<array-key, Bar> $items */
                    function test(Coll $items): void {
                        own($items);
                    }',
                'error_message' => 'Incompatible types found for TKey (must have only one of int, array-key',
            ],
            'unionOfGenericObjectsWithValuesOutsideTheBoundOfIterable' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @template TString of string
                     * @param Arrayable<TKey, TValue>|iterable<TKey, TString> $items
                     */
                    function own($items): void {}

                    /** @param Coll<int, object>|Coll<array-key, object> $items */
                    function test(Coll $items): void {
                        own($items);
                    }',
                'error_message' => 'Incompatible types found for TKey (must have only one of int, array-key',
            ],
            'unionOfGenericObjectsWithValuesPartlyMixedOutsideTheBoundOfIterable' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @param Arrayable<TKey, TValue>|iterable<TKey, iterable<int, object>> $items
                     */
                    function own($items): void {}

                    /** @param Coll<int, array<string, mixed>>|Coll<array-key, array<string, mixed>> $items */
                    function test(Coll $items): void {
                        own($items);
                    }',
                'error_message' => 'Incompatible types found for TKey (must have only one of int, array-key',
            ],
            'genericObjectWithMixedValuesForBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @implements Arrayable<TKey, TValue>
                     * @implements IteratorAggregate<TKey, TValue>
                     */
                    abstract class Base implements Arrayable, IteratorAggregate {
                        /** @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items */
                        final public function __construct($items) {}
                    }

                    /**
                     * @template TKey
                     * @template TModel of object
                     * @extends Base<TKey, TModel>
                     */
                    abstract class Models extends Base {
                        /** @param Models<int, TModel> $models */
                        abstract public function load(Models $models): void;

                        /** @param Base<int, mixed> $items */
                        public function test(Base $items): void {
                            $this->load(new static($items));
                        }
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'genericObjectWithMixedInValuesItsClassGivesForBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /** @template-covariant T */
                    interface Box {}

                    /**
                     * @extends Arrayable<int, Box<mixed>>
                     * @extends IteratorAggregate<int, Box<mixed>>
                     */
                    interface Boxes extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue of Box<object>
                     */
                    final class Coll {
                        /** @param Arrayable<TKey, TValue>|iterable<TKey, TValue> $items */
                        public function __construct($items) {}
                    }

                    /** @param Coll<int, Box<Exception>> $coll */
                    function take(Coll $coll): void {}

                    function test(Boxes $boxes): void {
                        take(new Coll($boxes));
                    }',
                'error_message' => 'Argument 1 of take expects Coll<int, Box<Exception>>, but parent type '
                    . 'Coll<int, Box<mixed>> provided',
            ],
            'genericObjectWithMixedValuesOrValueForBoundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Base extends Arrayable, IteratorAggregate {}

                    /**
                     * @template TKey
                     * @template TValue of object
                     */
                    final class Coll {
                        /** @param TValue|Arrayable<TKey, TValue>|iterable<TKey, TValue> $items */
                        public function __construct($items) {}
                    }

                    /** @param Coll<int, Exception> $coll */
                    function take(Coll $coll): void {}

                    /** @param Base<int, mixed>|Exception $items */
                    function test(object $items): void {
                        take(new Coll($items));
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'unionOfGenericObjectsForIterableOfTheTemplateOfTheClass' => [
                'code' => '<?php
                    /**
                     * @template TKey
                     * @template TValue
                     */
                    interface Arrayable {}

                    /**
                     * @template TKey
                     * @template TValue
                     * @extends Arrayable<TKey, TValue>
                     * @extends IteratorAggregate<TKey, TValue>
                     */
                    interface Coll extends Arrayable, IteratorAggregate {}

                    /** @template T */
                    final class Repository {
                        /**
                         * @template TKey
                         * @param Arrayable<TKey, string>|iterable<TKey, T> $items
                         */
                        public function own($items): void {}

                        /** @param Coll<int, string>|Coll<array-key, string> $items */
                        public function test(Coll $items): void {
                            $this->own(...)($items);
                        }
                    }',
                'error_message' => 'Incompatible types found for TKey (must have only one of int, array-key',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templateBoundedByItselfRejectsACallableOfAnotherType' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    final class Version implements Comparable {}

                    /** @implements Comparable<Build> */
                    final class Build implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param T $a
                     * @param callable(T): void $callback
                     */
                    function apply(Comparable $a, callable $callback): void {}

                    apply(new Version(), function (Build $build): void {});',
                'error_message' => 'Type Version should be a subtype of Build',
            ],
            'covariantTemplateBoundedByItselfRejectsACallableOfAnotherType' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Node {}

                    /** @implements Node<Leaf> */
                    final class Leaf implements Node {}

                    /** @implements Node<Leaf> */
                    final class Branch implements Node {}

                    /**
                     * @template T of Node<T>
                     * @param T $node
                     * @param callable(T): void $callback
                     */
                    function walk(Node $node, callable $callback): void {}

                    walk(new Leaf(), function (Branch $branch): void {});',
                'error_message' => 'Argument 2 of walk expects callable[impure](Node<Branch>):void, but parent type Closure[pure](Branch):void provided',
            ],
            'arrayTemplateBoundedByItselfRejectsACallableOfOtherScalars' => [
                'code' => '<?php
                    /**
                     * @template T of int|string|array<T>
                     * @param T $tree
                     * @param callable(T): void $callback
                     */
                    function walk(int|string|array $tree, callable $callback): void {}

                    /** @param array<string> $tree */
                    function f(array $tree): void
                    {
                        walk($tree, function (int|float $node): void {});
                    }',
                'error_message' => 'Type array<array-key, string>|string should be a subtype of int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classStringOfATemplateBoundedByItselfRejectsAnotherClass' => [
                'code' => '<?php
                    /** @template T */
                    interface Comparable {}

                    /** @implements Comparable<Version> */
                    class Version implements Comparable {}

                    /** @implements Comparable<Version> */
                    final class Other implements Comparable {}

                    /**
                     * @template T of Comparable<T>
                     * @param class-string<T> $class
                     */
                    function make(string $class): void {}

                    make(Other::class);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:26 - Argument 1 of make expects class-string<Comparable<Other>>, but Other::class provided',
            ],
            'preventTemplateTypeReturnMoreGeneral' => [
                'code' => '<?php
                    /**
                     * @template T of DateTimeInterface
                     * @param T $x
                     * @return T
                     */
                    function foo($x)
                    {
                        return new \DateTime();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventReturningArrayKeyForATemplateBoundedByArrayKey' => [
                'code' => '<?php
                    /**
                     * @template T of array-key
                     * @param T $_x
                     * @param array-key $y
                     * @return T
                     */
                    function foo($_x, $y)
                    {
                        return $y;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventPassingArrayKeyToAClassTemplateBoundedByArrayKey' => [
                'code' => '<?php
                    /** @template TKey of array-key */
                    final class Keys {
                        /** @var list<TKey> */
                        private array $keys = [];

                        /** @param TKey $key */
                        public function add($key): void {
                            $this->keys[] = $key;
                        }

                        /** @param array-key $key */
                        public function addAny($key): void {
                            $this->add($key);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:40',
            ],
            'preventReturningString' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-param T $t
                     * @return T
                     */
                    function mirror($t) {
                        return "string";
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'nullReturnedForATemplateBoundedByATemplateOfObject' => [
                'code' => '<?php
                    /**
                     * @template TBase of object
                     * @template T of TBase
                     * @param TBase $base
                     * @param T $value
                     * @return T
                     */
                    function f($base, $value) {
                        return $base === $value ? $value : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'nullReturnedForATemplateIntersectedWithAnInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $value
                     * @return T&Countable
                     */
                    function f($value) {
                        return count($value) > 0 ? $value : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'nullReturnedForATemplateBoundedByNonEmptyMixed' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-mixed
                     * @param T $value
                     * @return T
                     */
                    function f($value, bool $flag) {
                        return $flag ? $value : null;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'unTemplatedVarOnReturn' => [
                'code' => '<?php
                    namespace Ns;

                    class A {}
                    class B {}

                    /**
                     * @template T
                     * @param T $t
                     * @return T
                     */
                    function getAOrB($t) {
                        if ($t instanceof A) {
                            return new A();
                        }

                        return new B();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'templateReturnTypeOfCallableWithIncompatibleType' => [
                'code' => '<?php
                    class A {}

                    class B {
                        public static function returnsObjectOrNull() : ?A {
                            return random_int(0, 1) ? new A() : null;
                        }
                    }


                    /**
                     * @psalm-template T as object
                     * @psalm-param callable() : T $callback
                     * @psalm-return T
                     */
                    function makeResultSet(callable $callback)
                    {
                        return $callback();
                    }

                    makeResultSet([B::class, "returnsObjectOrNull"]);',
                'error_message' => 'InvalidArgument',
            ],
            'templateInvokeArg' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T):void $c
                     * @param T $param
                     */
                    function apply(callable $c, $param):void{
                        call_user_func($c, $param);
                    }

                    class A {
                        public function __toString(){
                            return "a";
                        }
                    }

                    class B {}

                    class Printer{
                        public function __invoke(A $a) : void {
                            echo $a;
                        }
                    }

                    apply(new Printer(), new B());',
                'error_message' => 'InvalidArgument',
            ],
            'invalidTemplateDocblock' => [
                'code' => '<?php
                    /** @template */
                    function f():void {}',
                'error_message' => 'MissingDocblockType',
            ],
            'returnNamedObjectWhereTemplateIsExpected' => [
                'code' => '<?php
                    class Bar {}

                    /**
                     * @template T as object
                     * @param T $t
                     * @return T
                     */
                    function shouldComplain(object $t) {
                        return new Bar();
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'returnIntersectionWhenTemplateIsExpectedForward' => [
                'code' => '<?php
                    interface Baz {}

                    /**
                     * @template T as object
                     * @param T $t
                     * @return T&Baz
                     */
                    function returnsTemplatedIntersection(object $t) {
                        return $t;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'returnIntersectionWhenTemplateIsExpectedBackward' => [
                'code' => '<?php
                    interface Baz {}

                    /**
                     * @template T as object
                     * @param T $t
                     * @return Baz&T
                     */
                    function returnsTemplatedIntersection(object $t) {
                        return $t;
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'bottomTypeInClosureShouldClash' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param class-string<T> $className
                     * @param Closure(T):void $outmaker
                     * @return T
                     */
                    function createProxy(
                        string $className,
                        Closure $outmaker
                    ) : object {
                        /** @psalm-suppress MixedMethodCall */
                        $t = new $className();
                        $outmaker($t);
                        return $t;
                    }

                    class A {
                        public function bar() : void {}
                    }

                    class B {}

                    createProxy(A::class, function(B $o):void {})->bar();',
                'error_message' => 'InvalidArgument',
            ],
            'bottomTypeInNamespacedCallableShouldClash' => [
                'code' => '<?php
                    namespace Ns;

                    /**
                     * @template T
                     * @param class-string<T> $className
                     * @param callable(T):void $outmaker
                     * @return T
                     */
                    function createProxy(
                        string $className,
                        callable $outmaker
                    ) : object {
                        /** @psalm-suppress MixedMethodCall */
                        $t = new $className();
                        $outmaker($t);
                        return $t;
                    }

                    class A {
                        public function bar() : void {}
                    }

                    class B {}

                    function foo(B $o):void {}

                    createProxy(A::class, \'Ns\foo\')->bar();',
                'error_message' => 'InvalidArgument',
            ],
            'preventBadArraySubtyping' => [
                'code' => '<?php
                    /**
                     * @template T as array{a: int}
                     * @return T
                     */
                    function foo() : array {
                        $b = ["a" => 123];
                        return $b;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'modifyTemplatedShape' => [
                'code' => '<?php
                    /**
                     * @template T as array{a: int}
                     * @param T $s
                     * @return T
                     */
                    function foo(array $s) : array {
                        $s["a"] = 123;
                        return $s;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'preventArrayOverwriting' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @return T
                     */
                    function foo(array $b) : array {
                        return $b;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'catchIssueInTemplatedFunctionInsideClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface Container {
                        /** @param T $value */
                        public function take($value): void;
                    }

                    class Foo {
                        /**
                         * @template T
                         * @param Container<T> $c
                         */
                        function jsonFromEntityCollection(Container $c): void {
                            $c->take("foo");
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'templateNarrowedWithinABoundHoldingAnotherTemplateIsNotAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template U of float
                     * @template T of U|int
                     * @template V of U|int
                     * @param T $i
                     * @param V $_v
                     * @return V
                     */
                    function notFloat($i, $_v) {
                        if (is_float($i)) {
                            throw new RuntimeException();
                        }

                        return $i;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'catchInvalidTemplateTypeWithNestedTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    interface AType {}

                    /**
                     * @template T
                     * @template B of AType<T>
                     */
                    final class BType {}

                    /**
                     * @param BType<string, AType<int>> $_value
                     */
                    function test1(BType $_value): void {}

                    /**
                     * @param BType<int, AType<string>> $_value
                     */
                    function test2(BType $_value): void {}',
                'error_message' => 'InvalidTemplateParam',
            ],
            'functionTemplateDefaultOutsideBoundNamingEarlierTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @template U of T = stdClass
                     * @param T $t
                     * @return U
                     */
                    function pick(object $t): object {
                        throw new Exception();
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:24 - The default stdClass of template U is not within its bound T:fn-pick as object',
            ],
            'methodTemplateDefaultUsingLaterTemplate' => [
                'code' => '<?php
                    final class C {
                        /**
                         * @template T of int = U
                         * @template U of int = int
                         * @return T
                         */
                        public function m(): int {
                            throw new Exception();
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:28 - The default of template T uses template U, which is not declared before it, in docblock for C::m',
            ],
            'templateDefaultUsingKeyOfALaterTemplate' => [
                'code' => '<?php
                    /**
                     * @template K = key-of<U>
                     * @template U of array = array{x: int}
                     * @return K
                     */
                    function f(): mixed {
                        throw new Exception();
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:24 - The default of template K uses template U, which is not declared before it, in docblock for f',
            ],
            'indexedAccessOfATemplateTakesOneOffset' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of key-of<T>
                     * @template L of key-of<T>
                     * @param T $a
                     * @return T[K, L]
                     */
                    function f(array $a) {
                        throw new Exception();
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21 - A template takes one offset in brackets, as T[K] in docblock for f',
            ],
            'namedClassInFunctionCannotUseFunctionTemplate' => [
                'code' => '<?php
                    /**
                     * @template TF
                     * @param TF $x
                     */
                    function outer($x): void {
                        final class Nested {
                            /** @param TF $v */
                            public function n($v): void {}
                        }
                    }',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'offsetAccessInAUnionIsReadAtTheBoundInTheFunction' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @param array{a: "x", b: "y"}[K]|string $v
                     */
                    function read(string $k, $v): void {
                        if (is_string($v)) {}
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Docblock-defined type string for $v is always string',
            ],
            'offsetAccessOfAShapeWithoutTheOffset' => [
                'code' => '<?php
                    /** @return array{a: int}["b"] */
                    function missing() {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:33 - array{a: int} has no offset \'b',
            ],
            'offsetAccessOfAPropertyWithoutTheOffset' => [
                'code' => '<?php
                    final class A {
                        /** @var array{id: int}["missing"] */
                        public $value = 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:34 - array{id: int} has no offset \'missing',
            ],
            'offsetAccessOfATypeThatIsNoArray' => [
                'code' => '<?php
                    /** @param (int)["a"] $p */
                    function nonArray($p): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - int has no offset \'a',
            ],
            'offsetAccessOfAListByAString' => [
                'code' => '<?php
                    /** @var list<int>["x"] $x */
                    $x = 1;',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - list<int> has no offset \'x',
            ],
            'offsetAccessTakesOneOffset' => [
                'code' => '<?php
                    /** @return array{a: int, b: int}["a", "b"] */
                    function f() {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - A type takes one offset in brackets, as array{a: int}[\'a\'] in docblock for f',
            ],
            'offsetAccessOfAClassIsReadAsPurity' => [
                'code' => '<?php
                    /** @return stdClass["a"] */
                    function f() {
                        return 1;
                    }',
                'error_message' => 'an offset is read from a template, a type alias or an array type',
            ],
            'offsetAccessParamIsCheckedAgainstTheOffsetOfTheCall' => [
                'code' => '<?php
                    /**
                     * @template K of "id"|"name"
                     * @param K $k
                     * @param array{id: int, name: string}[K] $v
                     */
                    function set(string $k, $v): void {}

                    set("name", 5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Argument 2 of set expects string, but 5 provided',
            ],
            'offsetAccessParamOfAMethodIsCheckedAgainstTheOffsetOfTheCall' => [
                'code' => '<?php
                    final class Setter {
                        /**
                         * @template K of "id"|"name"
                         * @param K $k
                         * @param array{id: int, name: string}[K] $v
                         */
                        public function set(string $k, $v): void {}
                    }

                    (new Setter())->set("name", 5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:49 - Argument 2 of Setter::set expects string, but 5 provided',
            ],
            'offsetAccessParamOfAStaticMethodIsCheckedAgainstTheOffsetOfTheCall' => [
                'code' => '<?php
                    final class Setter {
                        /**
                         * @template K of "id"|"name"
                         * @param K $k
                         * @param array{id: int, name: string}[K] $v
                         */
                        public static function set(string $k, $v): void {}
                    }

                    Setter::set("name", 5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:41 - Argument 2 of Setter::set expects string, but 5 provided',
            ],
            'offsetAccessParamOfAClassTemplateIsCheckedAgainstTheBindingOfTheObject' => [
                'code' => '<?php
                    /** @template T of array{fixed: int|string} */
                    final class Holder {
                        /** @param (T|null)["fixed"] $v */
                        public function set($v): void {}
                    }

                    /** @param Holder<array{fixed: string}> $h */
                    function f(Holder $h): void {
                        $h->set(1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33 - Argument 1 of Holder::set expects null|string, but 1 provided',
            ],
            'offsetAccessParamOfAPseudoMethodIsChecked' => [
                'code' => '<?php
                    /**
                     * @method void set(array{id: int, name: string}["name"] $v, array $opts = ["x", "y"])
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    (new Magic())->set(5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:40 - Argument 1 of set expects string, but 5 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessInTheVarOfAReturnIsReadAtTheBound' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     */
                    function f(string $k, array $row): int {
                        /** @var array{a: int, b: string}[K] */
                        return $row[$k];
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - The inferred type \'int|string\' does not match the declared return type \'int\' for f',
            ],
            'offsetAccessOfAUnionOfShapesByATemplateChecksTheReturnAtTheBound' => [
                'code' => '<?php
                    /**
                     * @template K of "a"|"b"
                     * @param K $k
                     * @return (array{a: int, b: string}|array{a: float, b: bool})[K]
                     */
                    function fromUnion(string $k) {
                        return [];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'indexedAccessOfATemplateCannotUseTheTemplateOfACallable' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $a
                     * @param Closure<K of array-key>(K): T[K] $f
                     */
                    function f(array $a, Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:31 - An indexed access cannot use the template of a callable type in docblock for f',
            ],
            'indexedAccessOfAClassTemplateInAPseudoMethodKeepsEveryLiteralOfTheOffset' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @method void accept(T["a"|"b"|"c"|"d"] $v)
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int, b: string, c: int, d: int, e: float}> $box */
                    function f(Box $box): void {
                        $box->accept(1.5);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfATemplateCannotUseTheTemplateOfACallableNamedLikeAClass' => [
                'code' => '<?php
                    namespace NS;

                    final class K {}

                    /**
                     * @template T of array
                     * @param T $a
                     * @param \Closure<K of array-key>(K): T[K] $f
                     */
                    function f(array $a, \Closure $f): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:31 - An indexed access cannot use the template of a callable type in docblock for NS\f',
            ],
            'indexedAccessOfAClassTemplateInPseudoMethodArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @method void accept(T["a"] $entry)
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int}> $box */
                    function f(Box $box): void {
                        $box->accept("x");
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfAClassTemplateInAPseudoMethodOfAnObjectBuiltFromAnArrayChecksTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @method void set(T["a"] $v)
                     */
                    class Rows {
                        /** @param T $r */
                        public function __construct(array $r) {}

                        /** @param T $r */
                        public function replace(array $r): void {}

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $rows = new Rows(["a" => 1]);
                    $rows->replace(["a" => 2]);
                    $rows->set("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:32 - Argument 1 of set expects 1|2, but \'x\' provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'indexedAccessOfAClassTemplateInPseudoMethodsKeepsAClassStringMapTemplate' => [
                'code' => '<?php
                    final class A {}
                    /**
                     * @template T of A
                     * @method void withList(class-string-map<T, T> $map, T[] $list)
                     * @method T["a"] withOffset(class-string-map<T, T> $map)
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<A> $box */
                    function f(Box $box): void {
                        $box->withOffset([]);
                        $box->withList([], ["x"]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:44 - Argument 2 of withList expects array<array-key, A>, but list{\'x\'} provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'classTemplatesInTheOffsetOfAPseudoMethodIndexedAccessChecksTheArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @template K of array-key
                     * @method void pick(T[K|"b"] $v)
                     */
                    class Box {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    /** @param Box<array{a: int, b: string, c: float}, "a"> $box */
                    function f(Box $box): void {
                        $box->pick(1.5);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateDefaultNamingAnUndefinedClass' => [
                'code' => '<?php
                    /**
                     * @template T = Missing
                     * @return T
                     */
                    function f(): mixed {
                        throw new Exception();
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:24 - Class, interface or enum named Missing does not exist',
            ],
            'argumentOutsideNativeTypeOfUnboundedTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(int|string $value): int|string {
                        return $value;
                    }

                    id(1.5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentOutsideNullableNativeTypeOfUnboundedTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(?int $value = null): ?int {
                        return $value;
                    }

                    id("x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
            ],
            'argumentOutsideNativeTypeOfUnboundedTemplatePsalmParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param int|string $value
                     * @psalm-param T $value
                     * @return T
                     */
                    function id(int|string $value): int|string {
                        return $value;
                    }

                    id(1.5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unboundedTemplateOfCallerPassedToTemplateParamWithNativeType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(int $value): int {
                        return $value;
                    }

                    /**
                     * @template U
                     * @param U $value
                     */
                    function caller($value): void {
                        id($value);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
                'error_levels' => [],
            ],
            'mixedArgumentForUnboundedTemplateParamWithNativeType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(int $value): int {
                        return $value;
                    }

                    function f(mixed $m): void {
                        id($m);
                    }',
                'error_message' => 'MixedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentOutsideNativeTypeOfUnboundedVariadicTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T ...$values
                     * @return list<T>
                     */
                    function ids(int ...$values): array {
                        return array_values($values);
                    }

                    ids(1, 1.5);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
            ],
            'unpackedArgumentOutsideTheClassTemplateTheReceiverBinds' => [
                'code' => '<?php
                    /** @template T */
                    final class Collection {
                        /**
                         * @param T $first
                         * @param T ...$rest
                         */
                        public function add(mixed $first, mixed ...$rest): void {}
                    }

                    /**
                     * @param Collection<int> $ints
                     * @param list<string> $strings
                     */
                    function add(Collection $ints, array $strings): void {
                        $ints->add(0, ...$strings);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedArgumentOutsideTheBoundOfAMethodTemplate' => [
                'code' => '<?php
                    final class Num {
                        /**
                         * @template T of int
                         * @param T $first
                         * @param T ...$rest
                         */
                        public static function sum(int $first, int ...$rest): void {}
                    }

                    /** @param list<string> $strings */
                    function sum(array $strings): void {
                        Num::sum(0, ...$strings);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectOutsideTheBoundOfATemplateBesideAStringIsStillCastToAString' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            return "a";
                        }
                    }

                    /**
                     * @template T of int
                     * @param T|string $v
                     */
                    function intOrString($v): void {}

                    /** @param int|Name $v */
                    function run($v): void {
                        intOrString($v);
                    }',
                'error_message' => 'ImplicitToStringCast',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByTemplateBoundedByNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U of T
                     * @param T $a
                     * @param U $b
                     * @return U
                     */
                    function second(int $a, $b) {
                        return $b;
                    }

                    second(1, "x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
            ],
            'explicitTemplateBoundIsKeptOverNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $value
                     * @return T
                     */
                    function id(int|string $value): int|string {
                        return $value;
                    }

                    id("x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'explicitMixedTemplateBoundIsKeptOverNativeParamType' => [
                'code' => '<?php
                    /**
                     * @template T of non-empty-mixed
                     * @param T $value
                     * @return T
                     */
                    function id(int $value): int {
                        return $value;
                    }

                    id(0);',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
            ],
            'classStringOutsideNativeReturnTypeOfUnboundedTemplate' => [
                'code' => '<?php
                    interface Shape {}
                    final class Car {}

                    /**
                     * @template T
                     * @param class-string<T> $class
                     * @return T
                     */
                    function create(string $class): Shape {
                        return new $class();
                    }

                    create(Car::class);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
            ],
            'argumentOutsideNativeReturnTypeOfUnboundedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param non-empty-array<T> $values
                     * @return T
                     */
                    function first(array $values): int {
                        return reset($values);
                    }

                    first(["x"]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
            ],
            'nativeParamTypeBoundsTemplateBeforeNativeReturnType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function id(int $value): int|string {
                        return $value;
                    }

                    id("x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateBoundAfterTheClassStringOfAFinalClassWasExcluded' => [
                'code' => '<?php
                    interface StampInterface {}

                    final class Envelope {
                        /**
                         * @template TStamp of StampInterface
                         * @param class-string<TStamp> $stampFqcn
                         * @return TStamp|null
                         */
                        public function last(string $stampFqcn): ?StampInterface {
                            return null;
                        }
                    }

                    /** @param class-string<Envelope|StampInterface> $class */
                    function handle(Envelope $envelope, string $class): void {
                        if (Envelope::class !== $class) {
                            $envelope->last($class);
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodClassStringTemplateRejectsAClassOutsideItsBound' => [
                'code' => '<?php
                    interface Vehicle {}

                    class Garage {
                        /**
                         * @template U of Vehicle
                         * @param class-string<U> $class
                         * @return list<U>
                         */
                        public function find(string $class): array { return []; }
                    }

                    (new Garage)->find(Countable::class);',
                'error_message' => 'InvalidArgument',
            ],
            'methodOfAGenericClassClassStringTemplateRejectsAClassOutsideItsBound' => [
                'code' => '<?php
                    interface Vehicle {}

                    /** @template T */
                    class Garage {
                        /**
                         * @template U of Vehicle
                         * @param class-string<U> $class
                         * @return list<U>
                         */
                        public function find(string $class): array { return []; }
                    }

                    (new Garage)->find(Countable::class);',
                'error_message' => 'InvalidArgument',
            ],
            'methodTemplateRejectsAnArgumentWiderThanItsBound' => [
                'code' => '<?php
                    final class Ints {
                        /**
                         * @template T of int
                         * @param T $x
                         * @return T
                         */
                        public function get($x) {
                            return $x;
                        }
                    }

                    /** @param array-key $key */
                    function f($key): void {
                        (new Ints)->get($key);
                    }',
                'error_message' => 'Argument 1 of Ints::get expects int, but parent type array-key provided',
            ],
            'methodTemplateRejectsACallerTemplateWiderThanItsBound' => [
                'code' => '<?php
                    final class Ints {
                        /**
                         * @template T of int
                         * @param T $x
                         * @return T
                         */
                        public function get($x) {
                            return $x;
                        }
                    }

                    /**
                     * @template U
                     * @param U $u
                     */
                    function f($u): void {
                        (new Ints)->get($u);
                    }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'methodClassStringTemplateRejectsAClassStringWiderThanItsBound' => [
                'code' => '<?php
                    interface I {}

                    final class Factory {
                        /**
                         * @template T of I
                         * @param class-string<T> $class
                         */
                        public function make(string $class): void {}
                    }

                    function f(object $o): void {
                        (new Factory)->make(get_class($o));
                    }',
                'error_message' => 'Argument 1 of Factory::make expects class-string<I>, but parent type'
                    . ' class-string provided',
            ],
            'methodTemplateBoundRejectsAConstructedGenericOutsideIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}
                    }
                    class A {}
                    final class B extends A {}

                    final class Taker {
                        /**
                         * @template TB of B
                         * @param Coll<TB> $coll
                         */
                        public function take(Coll $coll): void {}
                    }

                    (new Taker)->take(new Coll([new A()]));',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateBoundRejectsATypeVariableFilledOutsideIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        public array $items = [];
                        /** @param T $x */
                        public function add($x): void { $this->items[] = $x; }
                    }

                    final class Taker {
                        /**
                         * @template TX of int
                         * @param Box<TX> $box
                         */
                        public function take(Box $box): void {}
                    }

                    $box = new Box();
                    $box->add("x");
                    (new Taker)->take($box);',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodTemplateBoundRejectsATypeVariableFilledOutsideItLater' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var list<T> */
                        public array $items = [];
                        /** @param T $x */
                        public function add($x): void { $this->items[] = $x; }
                    }

                    final class Taker {
                        /**
                         * @template TX of int
                         * @param Box<TX> $box
                         */
                        public function take(Box $box): void {}
                    }

                    $box = new Box();
                    (new Taker)->take($box);
                    $box->add("x");',
                'error_message' => 'IncompatibleTypeParameters',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overridingMethodTemplateBoundRejectsAConstructedGenericOutsideIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}
                    }
                    class A {}
                    final class B extends A {}

                    /** @template T of A */
                    class Foo {
                        /**
                         * @template TSub of T
                         * @param Coll<TSub> $coll
                         */
                        public function take(Coll $coll): void {}
                    }

                    /** @extends Foo<B> */
                    final class Bar extends Foo {
                        /**
                         * @template TSub of B
                         * @param Coll<TSub> $coll
                         */
                        public function take(Coll $coll): void {}
                    }

                    (new Bar)->take(new Coll([new A()]));',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedMethodTemplateBoundByAClassTemplateRejectsAConstructedGenericOutsideIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Coll {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}
                    }
                    class A {}
                    final class B extends A {}

                    /** @template T of A */
                    class Foo {
                        /**
                         * @template TSub of T
                         * @param Coll<TSub> $coll
                         */
                        public function take(Coll $coll): void {}
                    }

                    /** @extends Foo<B> */
                    final class Bar extends Foo {
                        public function take($coll): void {}
                    }

                    (new Bar)->take(new Coll([new A()]));',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateBoundedByIntCannotBeIdenticalToAString' => [
                'code' => '<?php
                    /**
                     * @template T of int
                     * @param T $t
                     */
                    function f($t, string $s): void {
                        if ($t === $s) {
                            echo "never";
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'templatesWithDisjointBoundsCannotBeIdentical' => [
                'code' => '<?php
                    /**
                     * @template TFirst of int
                     * @template TSecond of string
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isSame($first, $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'templatesBoundByTwoFinalClassesCannotBeIdentical' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /**
                     * @template TFirst of A
                     * @template TSecond of B
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function isSame($first, $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'templatesIntersectedWithUnrelatedClassesCannotBeIdentical' => [
                'code' => '<?php
                    interface HasId {}
                    class User {}
                    class Order {}

                    /**
                     * @template TFirst of HasId
                     * @template TSecond of HasId
                     * @param TFirst&User $first
                     * @param TSecond&Order $second
                     */
                    function isSame($first, $second): bool {
                        return $first === $second;
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'writeThroughAnObjectOfAnotherTemplateChangesThePropertyRead' => [
                'code' => '<?php
                    final class Item {
                        public ?string $name = null;
                    }

                    /**
                     * @template TFirst of Item
                     * @template TSecond of Item
                     * @param TFirst $first
                     * @param TSecond $second
                     */
                    function nameOf($first, $second, bool $condition): string {
                        if ($first->name === null && $condition) {
                            return "";
                        }

                        $second->name = null;

                        return $condition ? $first->name : "";
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'templatesIntersectedWithTwoFinalClassesCannotBeAssertedIdentical' => [
                'code' => '<?php
                    final class User {}
                    final class Order {}

                    /**
                     * @template TExpected
                     * @param TExpected $expected
                     * @param mixed $actual
                     * @psalm-assert =TExpected $actual
                     */
                    function assertSame($expected, $actual): void {
                        if ($expected !== $actual) {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template TFirst of User|Order
                     * @template TSecond of User|Order
                     * @param TFirst&User $first
                     * @param TSecond&Order $second
                     */
                    function check($first, $second): void {
                        assertSame($first, $second);
                    }',
                'error_message' => 'DocblockTypeContradiction',
            ],
            'returnTemplateWithoutIntersectedArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T $data
                     * @return T&array{id: int}
                     */
                    function withId(array $data): array {
                        return $data;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'argumentWithoutKeyOfIntersectedArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of array
                     * @param T&array{id: int} $data
                     * @return T
                     */
                    function withId(array $data): array {
                        return $data;
                    }

                    withId(["name" => "x"]);',
                'error_message' => 'InvalidArgument',
            ],
            'scalarArgumentOfTemplateIntersectedWithAnInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $x
                     */
                    function countIt(mixed $x): int {
                        return count($x);
                    }

                    countIt(1);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectArgumentOfTemplateIntersectedWithAnInterface' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Countable $x
                     */
                    function countIt(mixed $x): int {
                        return count($x);
                    }

                    countIt(new stdClass());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectTemplateIntersectedWithArrayShape' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $o
                     * @return T&array{id: int}
                     */
                    function withId(object $o): array {
                        throw new RuntimeException();
                    }',
                'error_message' => 'No value has all the types of the intersection',
            ],
            'nonFirstGenericIntersectionMissingMarker' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrap($x): mixed {
                        return $x->get();
                    }

                    /** @return Box<int> */
                    function boxOnly(): Box {
                        throw new RuntimeException();
                    }

                    unwrap(boxOnly());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nonFirstGenericIntersectionMissingBox' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TV
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrap($x): mixed {
                        return $x->get();
                    }

                    /** @return Marker */
                    function markerOnly(): Marker {
                        throw new RuntimeException();
                    }

                    unwrap(markerOnly());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nonFirstGenericIntersectionViolatesTemplateConstraint' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {
                        /** @return T */
                        public function get(): mixed;
                    }
                    interface Marker {}

                    /**
                     * @template TV of int
                     * @param Marker&Box<TV> $x
                     * @return TV
                     */
                    function unwrapInt($x): int {
                        return $x->get();
                    }

                    /** @return Marker&Box<string> */
                    function stringBox(): Box {
                        throw new RuntimeException();
                    }

                    unwrapInt(stringBox());',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'docblockTypeOfANativeParamOfATemplatedFunctionStaysNative' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param string $s
                     * @return T
                     */
                    function f($t, string $s) {
                        if (is_string($s)) {}
                        return $t;
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:',
            ],
            'argumentOfANativeParamOfATemplatedFunctionIsCheckedAgainstTheNativeType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $t
                     * @param string $s
                     * @return T
                     */
                    function f($t, string $s) {
                        return $t;
                    }

                    /** @param numeric $n */
                    function g($n): void {
                        f(1, $n);
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'templatedDocblockTypeOfANativeParamStaysADocblockType' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param array<T> $list
                     * @return list<T>
                     */
                    function f(array $list) {
                        if (is_array($list)) {}
                        return array_values($list);
                    }',
                'error_message' => 'RedundantConditionGivenDocblockType - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:',
            ],
        ];
    }
}

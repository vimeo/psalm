<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_column;
use function explode;
use function sort;
use function str_repeat;
use function substr;

use const DIRECTORY_SEPARATOR;

final class ArgTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testRequiredParameterNoUnpackedArrayGives(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function foo(int $a, string $b, float $c): void {
                    echo $a, $b, $c;
                }

                foo(...["a" => 0], ...["b" => "b"], ...["b" => "c"]);',
        );

        $this->analyzeFile($file_path, new Context());

        $types = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type');
        sort($types);

        self::assertSame(['InvalidNamedArgument', 'TooFewArguments'], $types);
    }

    public function testArgumentMismatchHasNoReasonsThatWouldNotSayWhyItFails(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        // two literals whose ids read the same: an id cuts a literal after 80 characters
        $long = str_repeat('a', 81);

        $this->addFile(
            $file_path,
            '<?php
                /** @template-covariant T */
                class Box {}

                /** @template-covariant T */
                final class Other {}

                interface HasId {}

                /** @template-covariant T */
                class Shelf {}

                /** @extends Shelf<int> */
                final class IntShelf extends Shelf {}

                interface Handler {
                    public function __invoke(int $i): void;
                }

                /** @param Shelf<int> $x */
                function takesShelf(Shelf $x): void {}

                /** @param callable(int): void $x */
                function takesCallable(callable $x): void {}

                /** @param callable(int): void|Handler $x */
                function takesCallableOrHandler(callable|Handler $x): void {}

                /** @param iterable<string, int>|list<string> $x */
                function takesIterableOrList(iterable $x): void {}

                /** @param array{a: int}|class-string<Box<int>> $x */
                function takesShapeOrClass(array|string $x): void {}

                /** @param array{a: Box<int>}|ArrayObject<string, Box<int>> $x */
                function takesShapeOrMap(array|ArrayObject $x): void {}

                /** @param Box<int>|Other<int> $x */
                function takesBoxOrOther(object $x): void {}

                /** @param Box<int>|HasId $x */
                function takesBoxOrHasId(object $x): void {}

                /** @param Box<int>|Box<float> $x */
                function takesBoxes(Box $x): void {}

                /** @param Box<int>&HasId $x */
                function takesBoxAndHasId(Box $x): void {}

                /** @param callable(int): void|array{a: int} $x */
                function takesCallableOrShape($x): void {}

                /** @param callable(int): void|string $x */
                function takesCallableOrString($x): void {}

                /** @param Closure(int): void $x */
                function takesClosure(Closure $x): void {}

                /** @param callable(int, int=): void $x */
                function takesOptional(callable $x): void {}

                /** @param non-empty-array<string, int> $x */
                function takesNonEmpty(array $x): void {}

                /**
                 * @template A
                 * @template B
                 */
                final class Pair {}

                /** @param Pair<int, mixed> $x */
                function takesPair(Pair $x): void {}

                /** @param iterable[pure]<int, int> $x */
                function takesPureIterable(iterable $x): void {}

                /** @template V of Box<int> */
                final class D {
                    /** @param V $v */
                    public function takesTemplate(Box $v): void {}

                    /** @param Box<string> $b */
                    public function f(Box $b): void {
                        $this->takesTemplate($b);
                    }
                }

                /** @param array{type: "a", a: int}|array{type: "b", b: string} $x */
                function takesDisjoint(array $x): void {}

                /** @param array{a: int, b: string} $x */
                function takesAB(array $x): void {}

                /** @param array{a: int} $x */
                function takesA(array $x): void {}

                /** @param iterable<string, int>|array{id: int, name: string} $x */
                function takesIterableOrShape(iterable $x): void {}

                /** @param array{x: "' . $long . 'A"} $x */
                function takesLongLiteral(array $x): void {}

                /** @param array{a: int, x: "' . $long . 'A"}|array{b: int, x: "' . $long . 'B"} $x */
                function takesLongLiterals(array $x): void {}

                /** @param array{x: "' . $long . 'A", y: int} $x */
                function takesLongLiteralAndInt(array $x): void {}

                /**
                 * @template T as array{a: int}|iterable<string, string>
                 * @param T $x
                 * @return T
                 */
                function returnsTemplate($x): iterable {
                    return ["a" => "no"];
                }

                /** @template T of int|string */
                final class K {
                    /** @param (T is int ? array{a: int} : array{b: string}) $x */
                    public function takesConditional(array $x): void {}

                    public function f(): void {
                        $this->takesConditional(["c" => 1]);
                    }
                }

                /** @template U of array{a: int} */
                final class C {
                    /** @param U $u */
                    public function takesTemplate(array $u): void {}

                    public function f(): void {
                        $this->takesTemplate(["a" => "x"]);
                    }
                }

                /** @param callable|list{class-string} $x */
                function takesCallableOrList($x): void {}

                /** @param array{x: "' . $long . 'A", y: "' . $long . 'B"} $x */
                function takesTwoLongLiterals(array $x): void {}

                /** @param array{id: int, ...<class-string, int>} $x */
                function takesClassKeys(array $x): void {}

                /** @param array{b: int} $x */
                function takesB(array $x): void {}

                /** @param array{t: string, a: int} $x */
                function takesTA(array $x): void {}

                /**
                 * @param Box<string> $box
                 * @param Box<string>&HasId $box_with_id
                 * @param callable(string): void $cb
                 * @param callable(int, int): void $two
                 * @param callable(int, int, int): void $three
                 * @param Shelf<string>|IntShelf $shelves
                 * @param Closure(int): string|Closure(string): void $closures
                 * @param iterable<int, string> $strings_by_int
                 * @param class-string<Box<string>> $box_class
                 * @param array{a: Box<string>}|ArrayObject<string, Box<int>> $shape_or_map
                 * @param array{0: string, 2?: string} $maybe_list
                 * @param array<string, string> $strings
                 * @param non-empty-array<string, string> $non_empty
                 * @param Pair<string, *> $pair
                 * @param iterable<int, string> $impure
                 * @param array{a: string}|int $u
                 * @param array{a: string, ...<string, string>} $unsealed
                 * @param array{a: int}|array{b: string} $shapes
                 * @param array{id: int, Foo::class: int} $class_key
                 * @param array{t: "x", b: string}|array{b?: int} $split
                 * @param array{t: "x", a: int}|array{t: "y", a: string} $partly
                 */
                function f(
                    Box $box,
                    Box $box_with_id,
                    callable $cb,
                    callable $two,
                    callable $three,
                    Shelf $shelves,
                    Closure $closures,
                    iterable $strings_by_int,
                    string $box_class,
                    array|ArrayObject $shape_or_map,
                    array $maybe_list,
                    array $strings,
                    array $non_empty,
                    Pair $pair,
                    iterable $impure,
                    array|int $u,
                    array $unsealed,
                    array $shapes,
                    array $class_key,
                    array $split,
                    array $partly,
                ): void {
                    takesBoxOrOther($box);
                    takesBoxOrHasId($box);
                    takesBoxes($box);
                    takesBoxAndHasId($box_with_id);
                    takesCallableOrShape($cb);
                    takesCallableOrString($cb);
                    takesClosure($cb);
                    takesOptional($two);
                    takesOptional($three);
                    takesShelf($shelves);
                    takesCallable($closures);
                    if (is_object($cb)) {
                        takesCallableOrHandler($cb);
                    }
                    takesIterableOrList($strings_by_int);
                    takesShapeOrClass($box_class);
                    takesShapeOrMap($shape_or_map);
                    takesIterableOrList($maybe_list);
                    takesNonEmpty($strings);
                    takesAB($non_empty);
                    takesPair($pair);
                    takesPureIterable($impure);
                    takesDisjoint(["type" => "a", "a" => "1"]);
                    takesAB($u);
                    takesA($unsealed);
                    takesIterableOrShape(["id" => 1, "name" => 2, "extra" => null]);
                    takesLongLiteral(["x" => "' . $long . 'B"]);
                    takesLongLiterals(["a" => 1, "x" => "wrong"]);
                    takesLongLiteralAndInt(["x" => "' . $long . 'B", "y" => "no"]);
                    takesCallableOrList([Foo::class, "typo"]);
                    takesAB($shapes);
                    takesTwoLongLiterals(["x" => "wrong", "y" => "wrong"]);
                    takesClassKeys($class_key);
                    takesB($split);
                    takesTA($partly);
                }

                final class Foo {}',
        );

        $this->analyzeFile($file_path, new Context());

        $issues = [];

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issues[] = $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from . ' ' . $issue->message;
        }

        $cut = substr($long, 0, 80) . '...';

        self::assertSame(
            [
                'InvalidReturnStatement 115:28 The inferred type \'array{a: \'no\'}\' does not match the declared'
                    . ' return type \'T:fn-returnstemplate as array{a: int}|iterable<string, string>\' for'
                    . ' returnsTemplate',
                'InvalidReturnType 112:28 The declared return type \'T:fn-returnstemplate as array{a:'
                    . ' int}|iterable<string, string>\' for returnsTemplate is incorrect, got \'array{a: \'no\'}\'',
                'InvalidArgument 199:37 Argument 1 of takesBoxOrOther expects Box<int>|Other<int>, but Box<string>'
                    . ' provided',
                'InvalidArgument 200:37 Argument 1 of takesBoxOrHasId expects Box<int>|HasId, but Box<string> provided',
                'InvalidArgument 201:32 Argument 1 of takesBoxes expects Box<float>|Box<int>, but Box<string> provided',
                'InvalidArgument 202:38 Argument 1 of takesBoxAndHasId expects Box<int>&HasId, but Box<string>&HasId'
                    . ' provided',
                'InvalidArgument 203:42 Argument 1 of takesCallableOrShape expects array{a:'
                    . ' int}|callable[impure](int):void, but callable[impure](string):void provided',
                'InvalidArgument 204:43 Argument 1 of takesCallableOrString expects'
                    . ' callable[impure](int):void|string, but callable[impure](string):void provided',
                'InvalidArgument 205:34 Argument 1 of takesClosure expects Closure[impure](int):void, but'
                    . ' callable[impure](string):void provided',
                'PossiblyInvalidArgument 206:35 Argument 1 of takesOptional expects callable[impure](int, int=):void,'
                    . ' but possibly different type callable[impure](int, int):void provided',
                'InvalidArgument 207:35 Argument 1 of takesOptional expects callable[impure](int, int=):void, but'
                    . ' callable[impure](int, int, int):void provided',
                'PossiblyInvalidArgument 208:32 Argument 1 of takesShelf expects Shelf<int>, but possibly different'
                    . ' type IntShelf|Shelf<string> provided',
                'PossiblyInvalidArgument 209:35 Argument 1 of takesCallable expects callable[impure](int):void, but'
                    . ' possibly different type Closure[impure](int):string|Closure[impure](string):void provided',
                'ArgumentTypeCoercion 211:48 Argument 1 of takesCallableOrHandler expects'
                    . ' Handler|callable[impure](int):void, but parent type callable-object(string):void provided',
                'InvalidArgument 213:41 Argument 1 of takesIterableOrList expects iterable<string, int>|list<string>,'
                    . ' but iterable<int, string> provided',
                'InvalidArgument 214:39 Argument 1 of takesShapeOrClass expects array{a: int}|class-string<Box<int>>,'
                    . ' but class-string<Box<string>> provided',
                'PossiblyInvalidArgument 215:37 Argument 1 of takesShapeOrMap expects ArrayObject<string,'
                    . ' Box<int>>|array{a: Box<int>}, but possibly different type ArrayObject<string,'
                    . ' Box<int>>|array{a: Box<string>} provided'
                    // within a union of several types, an entry is named with its types in full
                    . "\n  offset 'a' expects Box<int>, Box<string> provided",
                'ArgumentTypeCoercion 216:41 Argument 1 of takesIterableOrList expects iterable<string,'
                    . ' int>|list<string>, but parent type array{0: string, 2?: string} provided',
                'InvalidArgument 217:35 Argument 1 of takesNonEmpty expects non-empty-array<string, int>, but'
                    . ' array<string, string> provided',
                'ArgumentTypeCoercion 218:29 Argument 1 of takesAB expects array{a: int, b: string}, but parent type'
                    . ' non-empty-array<string, string> provided',
                'InvalidArgument 219:31 Argument 1 of takesPair expects Pair<int, mixed>, but Pair<string, *> provided',
                'InvalidArgument 220:39 Argument 1 of takesPureIterable expects iterable[pure]<int, int>, but'
                    . ' iterable<int, string> provided',
                'InvalidArgument 221:35 Argument 1 of takesDisjoint expects array{a: int, type: \'a\'}|array{b:'
                    . ' string, type: \'b\'}, but array{a: \'1\', type: \'a\'} provided',
                'InvalidArgument 222:29 Argument 1 of takesAB expects array{a: int, b: string}, but array{a:'
                    . ' string}|int provided',
                'InvalidArgument 223:28 Argument 1 of takesA expects array{a: int}, but array{a: string, ...<string,'
                    . ' string>} provided',
                'InvalidArgument 224:42 Argument 1 of takesIterableOrShape expects array{id: int, name:'
                    . ' string}|iterable<string, int>, but array{extra: null, id: 1, name: 2} provided',
                'InvalidArgument 225:38 Argument 1 of takesLongLiteral expects array{x: \'' . $cut . '\'}, but'
                    . ' array{x: \'' . $cut . '\'} provided',
                'InvalidArgument 226:39 Argument 1 of takesLongLiterals expects array{a: int, x:'
                    . ' \'' . $cut . '\'}|array{b: int, x: \'' . $cut . '\'}, but array{a: 1, x: \'wrong\'} provided',
                'InvalidArgument 227:44 Argument 1 of takesLongLiteralAndInt expects array{x: \'' . $cut . '\', y:'
                    . ' int}, but array{x: \'' . $cut . '\', y: \'no\'} provided',
                'InvalidArgument 228:41 Argument 1 of takesCallableOrList expects'
                    . ' callable[impure]|list{class-string}, but list{Foo::class, \'typo\'} provided',
                'InvalidArgument 229:29 Argument 1 of takesAB expects array{a: int, b: string}, but array{a:'
                    . ' int}|array{b: string} provided',
                'InvalidArgument 230:42 Argument 1 of takesTwoLongLiterals expects array{x: \'' . $cut . '\', y:'
                    . ' \'' . $cut . '\'}, but array{x: \'wrong\', y: \'wrong\'} provided',
                'ArgumentTypeCoercion 231:36 Argument 1 of takesClassKeys expects array{id: int, ...<class-string,'
                    . ' int>}, but parent type array{Foo::class: int, id: int} provided',
                'InvalidArgument 232:28 Argument 1 of takesB expects array{b: int}, but array{b: string, t:'
                    . ' \'x\'}|array{b?: int} provided',
                'ArgumentTypeCoercion 233:29 Argument 1 of takesTA expects array{a: int, t: string}, but parent type'
                    . ' array{a: int, t: \'x\'}|array{a: string, t: \'y\'} provided',
                'InvalidScalarArgument 84:46 Argument 1 of D::takesTemplate expects V:D as Box<int>, but Box<string>'
                    . ' provided',
                'InvalidArgument 124:49 Argument 1 of K::takesConditional expects (T is int ? array{a: int} :'
                    . ' array{b: string}), but array{c: 1} provided',
                'InvalidScalarArgument 134:46 Argument 1 of C::takesTemplate expects U:C as array{a: int}, but'
                    . ' array{a: \'x\'} provided',
            ],
            $issues,
        );
    }

    public function testAKeyAFallbackKeyTypeMayAllowIsNotNamedAsAnExtraKey(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->getConfig()->max_string_length = 20;

        $file_path = self::$src_dir_path . 'somefile.php';
        // the type of a key as long as the literal limit is no literal
        $long = str_repeat('a', 20);

        $this->addFile(
            $file_path,
            '<?php
                class A {}

                /** @param array{id: int, ...<class-string<A>, int>} $x */
                function takesClassKeys(array $x): void {}

                /** @param array{id: int, ...<lowercase-string, int>} $x */
                function takesLowercaseKeys(array $x): void {}

                /** @param array{id: int, A::class: int} $c */
                function f(array $c): void {
                    takesClassKeys($c);
                    takesLowercaseKeys(["id" => 1, "' . $long . '" => 1]);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $messages = array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message');

        self::assertCount(2, $messages);

        foreach ($messages as $message) {
            self::assertStringNotContainsString("\n", $message);
        }
    }

    public function testShapeMismatchReasonsAreTheLinesAfterTheFirstOne(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Foo {}

                /** @param array{a: int, b: int, c: int, d: int, e: int, f: int, g: string, h: string} $x */
                function many(array $x): void {}

                /** @param array{user: array{zip: int, city: string}, tags: list<string>} $x */
                function nested(array $x): void {}

                /** @param array{zeta: int, b?: int, b0: int, "a b": int, Foo::class: int} $x */
                function ordered(array $x): void {}

                /** @param array{a: int, b: int, c: int, d: int, e: int, f: int, g: int} $x */
                function sevenInts(array $x): void {}

                /** @param array{a: int, b: int} $x */
                function ab(array $x): void {}

                /** @param array{id: int, ...<int, int>} $x */
                function idAndIntKeys(array $x): void {}

                /** @param array{Foo::class: int} $x */
                function fooKey(array $x): void {}

                /** @param array{t: string, a: int, b: int} $x */
                function tab(array $x): void {}

                /** @param array{5: int} $x */
                function fiveKey(array $x): void {}

                /**
                 * @param array{a: string, b: string, c: string, d: float, e: bool, f: null, g: int, i: int} $m
                 * @param array{user: array{zip: string, city: string, extra: int}, tags: list<int>} $n
                 * @param array{a: string, b: string, c: string, d: string, e: string, f: string, g: string} $s
                 * @param list{int}|array{a: string} $u
                 * @param array{id: string, typo: int} $t
                 * @param array{x: int, ...<int, int>} $i
                 * @param array{id: int, typo: string} $v
                 * @param array{t: "x", a: int, b: int}|array{t: "y", a: int} $p
                 * @param array{x: int, ...<string, int>} $k
                 * @param array{x: int, ...<non-decimal-int-string, int>} $d
                 */
                function f(
                    array $m,
                    array $n,
                    array $s,
                    array $u,
                    array $t,
                    array $i,
                    array $v,
                    array $p,
                    array $k,
                    array $d,
                ): void {
                    many($m);
                    nested($n);
                    ordered(["zeta" => "s", "b" => "s", "b0" => "s", "a b" => "s", Foo::class => "s"]);
                    sevenInts($s);
                    ab($u);
                    idAndIntKeys($t);
                    fooKey($i);
                    idAndIntKeys($v);
                    tab($p);
                    fiveKey($k);
                    fiveKey($d);
                }

                function viaAssignment(string $s): void {
                    $v = ["x" => 1];
                    $v[$s] = 2;
                    fiveKey($v);
                }',
        );

        $this->analyzeFile($file_path, new Context());

        self::assertSame(
            [
                'Argument 1 of many expects array{a: int, b: int, c: int, d: int, e: int, f: int, g: string, h: string},'
                    . ' but array{a: string, b: string, c: string, d: float, e: bool, f: null, g: int, i: int} provided'
                    . "\n  key 'h' is missing"
                    . "\n  offsets 'a', 'b', 'c' expect int, string provided"
                    . "\n  offset 'd' expects int, float provided"
                    . "\n  offset 'e' expects int, bool provided"
                    . "\n  offset 'f' expects int, null provided"
                    . "\n  …and 2 more",
                'Argument 1 of nested expects array{tags: list<string>, user: array{city: string, zip: int}},'
                    . ' but array{tags: list<int>, user: array{city: string, extra: int, zip: string}} provided'
                    . "\n  offset 'tags' expects list<string>, list<int> provided"
                    . "\n  offset ['user']['zip'] expects int, string provided"
                    . "\n  extra key ['user']['extra']",
                'Argument 1 of ordered expects array{\'a b\': int, Foo::class: int, b0: int, b?: int, zeta: int},'
                    . ' but array{\'a b\': \'s\', Foo::class: \'s\', b0: \'s\', b: \'s\', zeta: \'s\'} provided'
                    . "\n  offsets 'a b', Foo::class, 'b0', 'b', 'zeta' expect int, 's' provided",
                'Argument 1 of sevenInts expects array{a: int, b: int, c: int, d: int, e: int, f: int, g: int},'
                    . ' but array{a: string, b: string, c: string, d: string, e: string, f: string, g: string} provided'
                    . "\n  offsets 'a', 'b', 'c', 'd', 'e' and 2 more expect int, string provided",
                // only what every shape of the union lacks
                'Argument 1 of ab expects array{a: int, b: int}, but array{a: string}|list{int} provided'
                    . "\n  key 'b' is missing",
                'Argument 1 of idAndIntKeys expects array{id: int, ...<int, int>},'
                    . ' but array{id: string, typo: int} provided'
                    . "\n  offset 'id' expects int, string provided"
                    . "\n  extra key 'typo'",
                'Argument 1 of fooKey expects array{Foo::class: int}, but array{x: int, ...<int, int>} provided'
                    . "\n  key Foo::class is missing"
                    . "\n  extra key 'x'",
                // a key the fallback rules out, whatever its value
                'Argument 1 of idAndIntKeys expects array{id: int, ...<int, int>},'
                    . ' but array{id: int, typo: string} provided'
                    . "\n  extra key 'typo'",
                // the shape that fits has the key
                'Argument 1 of tab expects array{a: int, b: int, t: string},'
                    . ' but array{a: int, b: int, t: \'x\'}|array{a: int, t: \'y\'} provided'
                    . "\n  key 'b' is possibly undefined",
                // the key '5' is stored as 5
                'Argument 1 of fiveKey expects array{5: int}, but array{x: int, ...<string, int>} provided'
                    . "\n  key 5 is possibly undefined"
                    . "\n  extra key 'x'",
                'Argument 1 of fiveKey expects array{5: int},'
                    . ' but array{x: int, ...<non-decimal-int-string, int>} provided'
                    . "\n  key 5 is missing"
                    . "\n  extra key 'x'",
                'Argument 1 of fiveKey expects array{5: int}, but array{x: 1|2, ...<string, 2>} provided'
                    . "\n  key 5 is possibly undefined"
                    . "\n  extra key 'x'",
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );

        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue_data) {
            self::assertSame(explode("\n", $issue_data->message)[0], $issue_data->headline);
        }
    }

    public function testGenericAndCallableMismatchReasonsNameTheParamsThatDoNotFit(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class User {}

                /** @template-covariant T */
                final class Box {}

                /** @template T */
                final class Cell {}

                /** @template-contravariant T */
                interface Sink {}

                /** @param Box<User> $b */
                function box(Box $b): void {}

                /** @param Cell<int> $c */
                function cell(Cell $c): void {}

                /** @param Sink<int> $s */
                function sink(Sink $s): void {}

                /** @param Sink<positive-int> $s */
                function sinkOfPositive(Sink $s): void {}

                /** @param Box<array{a: int, b: int, c: int, d: int, e: int, f: int, g: int}> $b */
                function boxOfShape(Box $b): void {}

                /** @param array{box: Box<int>} $x */
                function shapeOfBox(array $x): void {}

                /** @param list{Box<int>} $x */
                function boxTuple(array $x): void {}

                /** @param array{0: callable(int): void} $x */
                function callableTuple(array $x): void {}

                /** @param list{array<string, int>} $x */
                function mapTuple(array $x): void {}

                /** @param array{outer: array{a: Box<int>}|ArrayObject<string, Box<int>>} $x */
                function shapeOrMapInShape(array $x): void {}

                /** @param array{t: "a", a: int, box: Box<int>}|array{t: "b", b: int, box: Box<int>} $x */
                function taggedBox(array $x): void {}

                /** @param array{t: string, a?: int, b?: int, box: Box<int>} $x */
                function oneTaggedBox(array $x): void {}

                /** @param array<string, int> $x */
                function map(array $x): void {}

                /** @param array{tags: list<string>, a: string} $x */
                function tagged(array $x): void {}

                /** @param iterable<string, int> $x */
                function iter(iterable $x): void {}

                /** @param callable(int, string): void $c */
                function takesIntAndString(callable $c): void {}

                /** @param callable(int, float): void $c */
                function takesIntAndFloat(callable $c): void {}

                /** @param callable(array{a: int}): void $c */
                function takesShape(callable $c): void {}

                /** @param callable(): array{a: int} $c */
                function returnsShape(callable $c): void {}

                /** @param callable(int): void $c */
                function takesInt(callable $c): void {}

                /** @param array{cb: callable(int): int} $x */
                function shapeOfCallable(array $x): void {}

                /** @param callable(int, int, int, int, int, int): void $c */
                function takesSix(callable $c): void {}

                /** @template-covariant T */
                class Base {}

                /** @extends Base<string> */
                final class StringBase extends Base {}

                /**
                 * @template A
                 * @template B
                 */
                class Pair {}

                /**
                 * @template X
                 * @template Y
                 * @extends Pair<Y, X>
                 */
                final class Flipped extends Pair {}

                /** @param Base<int> $b */
                function base(Base $b): void {}

                /** @param Pair<int, string> $p */
                function pair(Pair $p): void {}

                /** @param Generator<int, int, mixed, void> $g */
                function generator(Generator $g): void {}

                abstract class Named {
                    /** @no-named-arguments */
                    abstract public function call(string $base): void;
                }

                final class Actual extends Named {
                    public function call(string $actual): void {}
                }

                function takesString(string $s): void {}

                enum Exact {
                    case One;

                    public function call(string $enum_param): void {}
                }

                /** @param callable(int, int=): void $c */
                function takesOneOrTwo(callable $c): void {}

                /** @param array{cb: callable(int, int=): void} $x */
                function shapeOfOneOrTwo(array $x): void {}

                /** @param callable(array{id: int}): void $c */
                function takesRow(callable $c): void {}

                /**
                 * @param callable(array{id: int}, array{id: int}, array{id: int}, array{id: int}, array{id: int}, array{id: int}): void $c
                 */
                function takesSixRows(callable $c): void {}

                /**
                 * @param Box<string> $b
                 * @param Cell<positive-int> $c
                 * @param Sink<string> $s
                 * @param Sink<positive-int> $p
                 * @param Sink<int> $si
                 * @param Box<array{a: string, b: string, c: string, d: string, e: string, f: string, g: string}> $bs
                 * @param Box<string> $sb
                 * @param array{a: Box<string>}|ArrayObject<string, Box<int>> $shape_or_map
                 * @param array{t: "a", a: int, box: Box<string>}|array{t: "b", b: int, box: Box<string>} $tagged
                 * @param array<int, string> $m
                 * @param array{tags: list<int>, a: int} $t
                 * @param array<int, string> $i
                 * @param Closure(array{a: string}): void $ts
                 * @param Closure(): array{a: string} $rs
                 * @param Flipped<int, string> $flipped
                 * @param callable(int, int, int): void $three
                 * @param Generator<int, int, mixed, int> $returning
                 * @param Closure(string $one): void|Closure(string $two): void $one_or_two
                 * @param Closure(string $two): void|Closure(string $one): void $two_or_one
                 */
                function f(
                    Box $b,
                    Cell $c,
                    Sink $s,
                    Sink $p,
                    Sink $si,
                    Box $bs,
                    Box $sb,
                    array|ArrayObject $shape_or_map,
                    array $tagged,
                    array $m,
                    array $t,
                    array $i,
                    Closure $ts,
                    Closure $rs,
                    StringBase $string_base,
                    Flipped $flipped,
                    callable $three,
                    Generator $returning,
                    Closure $one_or_two,
                    Closure $two_or_one,
                    Named $named,
                    Actual $actual,
                ): void {
                    box($b);
                    cell($c);
                    sink($s);
                    sink($p);
                    sinkOfPositive($si);
                    boxOfShape($bs);
                    shapeOfBox(["box" => $sb]);
                    boxTuple([$sb]);
                    callableTuple([function (string $s): void {}]);
                    mapTuple([$m]);
                    shapeOrMapInShape(["outer" => $shape_or_map]);
                    taggedBox(["t" => "a", "a" => 1, "box" => $sb]);
                    oneTaggedBox($tagged);
                    map($m);
                    tagged($t);
                    iter($i);
                    takesIntAndString(function (string $s, int $i): void {});
                    takesIntAndFloat(function (string ...$s): void {});
                    takesShape($ts);
                    returnsShape($rs);
                    takesInt(fn (int $a, int $b): int => $a + $b);
                    shapeOfCallable(["cb" => fn (int $a): string => "s"]);
                    takesSix(function (string $a, string $b, string $c, string $d, string $e, string $f): void {});
                    base($string_base);
                    pair($flipped);
                    generator($returning);
                    takesInt($one_or_two);
                    takesInt($two_or_one);
                    takesInt($named->call(...));
                    takesInt($actual->call(...));
                    takesInt(takesString(...));
                    takesInt(Exact::One->call(...));
                    takesInt(function (int $a, int $b, int $c): void {});
                    takesOneOrTwo(function (int $a, int $b, int $c): void {});
                    shapeOfOneOrTwo(["cb" => $three]);
                    takesRow(
                        /** @param array{id: string} ...$rows */
                        function (array ...$rows): void {},
                    );
                    takesSixRows(
                        /** @param array{id: string} ...$rows */
                        function (array ...$rows): void {},
                    );
                }

                class StaticBase {
                    private static function shadow(string $private_name): void {}

                    public static function probe(): void {
                        takesInt(static::shadow(...));
                        takesInt(self::shadow(...));
                    }
                }

                final class StaticActual extends StaticBase {
                    public static function shadow(string $shadow_actual): void {}
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $takes_string = 'Argument 1 of takesInt expects callable[impure](int):void,'
            . ' but Closure[impure](string):void provided'
            . "\n  parameter 1 of the callable must accept int, takes string";

        self::assertSame(
            [
                'Argument 1 of box expects Box<User>, but Box<string> provided'
                    . "\n  @template T expects User, string provided",
                'Argument 1 of cell expects Cell<int>, but Cell<int<1, max>> provided'
                    . "\n  @template T expects exactly int, int<1, max> provided",
                'Argument 1 of sink expects Sink<int>, but Sink<string> provided'
                    . "\n  @template T must accept int, string provided",
                // a contravariant param fits the other way round only: a Sink<int> is a Sink<positive-int>
                'Argument 1 of sink expects Sink<int>, but parent type Sink<int<1, max>> provided'
                    . "\n  @template T must accept int, int<1, max> provided",
                // a type param is named with its types in full
                'Argument 1 of boxOfShape expects Box<array{a: int, b: int, c: int, d: int, e: int, f: int, g: int}>,'
                    . ' but Box<array{a: string, b: string, c: string, d: string, e: string, f: string, g: string}>'
                    . ' provided'
                    . "\n  @template T expects array{a: int, b: int, c: int, d: int, e: int, f: int, g: int},"
                    . ' array{a: string, b: string, c: string, d: string, e: string, f: string, g: string} provided',
                'Argument 1 of shapeOfBox expects array{box: Box<int>}, but array{box: Box<string>} provided'
                    . "\n  @template T of offset 'box' expects int, string provided",
                // the path of a part at an int offset
                'Argument 1 of boxTuple expects list{Box<int>}, but list{Box<string>} provided'
                    . "\n  @template T of offset 0 expects int, string provided",
                'Argument 1 of callableTuple expects array{0: callable[impure](int):void},'
                    . ' but list{Closure[pure](string):void} provided'
                    . "\n  parameter 1 of the callable at offset 0 must accept int, takes string",
                'Argument 1 of mapTuple expects list{array<string, int>}, but list{array<int, string>} provided'
                    . "\n  keys of offset 0 expect string, int provided"
                    . "\n  offset [0][*] expects int, string provided",
                // within a union of several types, an entry is named with its types in full
                'Argument 1 of shapeOrMapInShape expects array{outer: ArrayObject<string, Box<int>>|array{a: Box<int>}},'
                    . ' but array{outer: ArrayObject<string, Box<int>>|array{a: Box<string>}} provided'
                    . "\n  offset ['outer']['a'] expects Box<int>, Box<string> provided",
                // as for a union of shapes the expected type or the value is
                'Argument 1 of taggedBox expects array{a: int, box: Box<int>, t: \'a\'}|array{b: int, box: Box<int>, t: \'b\'},'
                    . ' but array{a: 1, box: Box<string>, t: \'a\'} provided'
                    . "\n  offset 'box' expects Box<int>, Box<string> provided",
                'Argument 1 of oneTaggedBox expects array{a?: int, b?: int, box: Box<int>, t: string},'
                    . ' but array{a: int, box: Box<string>, t: \'a\'}|array{b: int, box: Box<string>, t: \'b\'} provided'
                    . "\n  offset 'box' expects Box<int>, Box<string> provided",
                'Argument 1 of map expects array<string, int>, but array<int, string> provided'
                    . "\n  keys expect string, int provided"
                    . "\n  values expect int, string provided",
                // a list is named in full
                'Argument 1 of tagged expects array{a: string, tags: list<string>},'
                    . ' but array{a: int, tags: list<int>} provided'
                    . "\n  offset 'a' expects string, int provided"
                    . "\n  offset 'tags' expects list<string>, list<int> provided",
                'Argument 1 of iter expects iterable<string, int>, but array<int, string> provided'
                    . "\n  keys expect string, int provided"
                    . "\n  values expect int, string provided",
                'Argument 1 of takesIntAndString expects callable[impure](int, string):void,'
                    . ' but Closure[pure](string, int):void provided'
                    . "\n  parameter 1 of the callable must accept int, takes string"
                    . "\n  parameter 2 of the callable must accept string, takes int",
                // a variadic param, for each argument passed to it
                'Argument 1 of takesIntAndFloat expects callable[impure](int, float):void,'
                    . ' but Closure[pure](string...):void provided'
                    . "\n  parameter 1 of the callable must accept int, takes string"
                    . "\n  parameter 1 of the callable must accept float, takes string",
                'Argument 1 of takesShape expects callable[impure](array{a: int}):void,'
                    . ' but Closure[impure](array{a: string}):void provided'
                    . "\n  parameter 1 of the callable must accept array{a: int}, takes array{a: string}",
                'Argument 1 of returnsShape expects callable[impure]():array{a: int},'
                    . ' but Closure[impure]():array{a: string} provided'
                    . "\n  the callable returns array{a: string}, array{a: int} expected",
                'Argument 1 of takesInt expects callable[impure](int):void, but Closure[pure](int, int):int provided'
                    . "\n  parameter 2 of the callable is required, but the expected callable passes no argument for it",
                'Argument 1 of shapeOfCallable expects array{cb: callable[impure](int):int},'
                    . ' but array{cb: Closure[pure](int):\'s\'} provided'
                    . "\n  the callable at offset 'cb' returns 's', int expected",
                'Argument 1 of takesSix expects callable[impure](int, int, int, int, int, int):void,'
                    . ' but Closure[pure](string, string, string, string, string, string):void provided'
                    . "\n  parameter 1 of the callable must accept int, takes string"
                    . "\n  parameter 2 of the callable must accept int, takes string"
                    . "\n  parameter 3 of the callable must accept int, takes string"
                    . "\n  parameter 4 of the callable must accept int, takes string"
                    . "\n  parameter 5 of the callable must accept int, takes string"
                    . "\n  …and 1 more",
                // the template of the class expected, whichever params of its own the class given maps to it
                'Argument 1 of base expects Base<int>, but StringBase provided'
                    . "\n  @template T expects int, string provided",
                'Argument 1 of pair expects Pair<int, string>, but Flipped<int, string> provided'
                    . "\n  @template A expects int, string provided"
                    . "\n  @template B expects string, int provided",
                // the return type of the generator as written, not the null it also accepts for void
                'Argument 1 of generator expects Generator<int, int, mixed, void>,'
                    . ' but Generator<int, int, mixed, int> provided'
                    . "\n  @template TReturn expects void, int provided",
                // a union of closures, and closures of methods and functions
                $takes_string,
                $takes_string,
                $takes_string,
                $takes_string,
                $takes_string,
                $takes_string,
                'Argument 1 of takesInt expects callable[impure](int):void,'
                    . ' but Closure[pure](int, int, int):void provided'
                    . "\n  parameter 2 of the callable is required, but the expected callable passes no argument for it"
                    . "\n  parameter 3 of the callable is required, but the expected callable passes no argument for it",
                'Argument 1 of takesOneOrTwo expects callable[impure](int, int=):void,'
                    . ' but Closure[pure](int, int, int):void provided'
                    . "\n  parameter 3 of the callable is required, but the expected callable passes no argument for it",
                // param 2 is required where the expected callable may leave it out: the arity is not named
                'Argument 1 of shapeOfOneOrTwo expects array{cb: callable[impure](int, int=):void},'
                    . ' but array{cb: callable[impure](int, int, int):void} provided'
                    . "\n  offset 'cb' expects callable[impure](int, int=):void, callable[impure](int, int, int):void"
                    . ' provided',
                // a variadic param is named once for the arguments passed to it
                'Argument 1 of takesRow expects callable[impure](array{id: int}):void,'
                    . ' but Closure[pure](array{id: string}...):void provided'
                    . "\n  parameter 1 of the callable must accept array{id: int}, takes array{id: string}",
                'Argument 1 of takesSixRows expects callable[impure](array{id: int}, array{id: int}, array{id: int},'
                    . ' array{id: int}, array{id: int}, array{id: int}):void,'
                    . ' but Closure[pure](array{id: string}...):void provided'
                    . "\n  parameter 1 of the callable must accept array{id: int}, takes array{id: string}",
                $takes_string,
                $takes_string,
            ],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'message'),
        );
    }

    public function testPseudoPropertyOfAClassWithoutAMagicGetterIsReadableWithTheConfigOption(): void
    {
        $this->project_analyzer->getConfig()->use_phpdoc_property_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @property int $id */
                class Thing {}

                /** @param object{id: int} $object */
                function takesObject(object $object): int {
                    return $object->id;
                }

                takesObject(new Thing());',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'namedArgumentsOfAVariadicParamOfAUserFunctionOrMethodAreCollected' => [
                'code' => '<?php
                    function collect(int ...$named): int {
                        return count($named);
                    }

                    final class Collector {
                        public function collect(int ...$named): int {
                            return count($named);
                        }
                    }

                    function f(array $a, array $b): array {
                        echo collect(foo: 1, bar: 2) + (new Collector())->collect(x: 1);
                        echo count(array_map(callback: static fn(int $i): int => $i, array: [1]));

                        return array_intersect($a, $b);
                    }

                    final class Named {
                        public function __construct(public int $value = 0) {}

                        public function collect(int ...$named): int {
                            return count($named);
                        }
                    }

                    function native(): void {
                        echo (new ReflectionClass(Named::class))->newInstance(value: 1)->value;
                        echo (int) (new ReflectionMethod(Named::class, "collect"))->invoke(new Named(), x: 1);
                        echo (int) (new ReflectionFunction(static fn(int ...$named): int => count($named)))->invoke(x: 1);
                        $fiber = new Fiber(static function (int ...$named): void {});
                        $fiber->start(x: 1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unsealedShapeWhoseFallbackFitsASealedShapeParam' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array{a: int, ...<"b", string>} $o */
                    function h(array $o): void { g($o); }',
            ],
            'namedArgumentsOfExtensionClassesUseThePhp8Names' => [
                'code' => '<?php
                    function soap(SoapClient $client): void {
                        $client->__call(name: "f", args: []);
                        $client->__soapCall(name: "f", args: [], inputHeaders: null);
                        $client->__setLocation(location: "http://example.com");
                        $client->__setSoapHeaders(headers: null);
                    }

                    function cache(Memcached $cache): void {
                        $cache->get("a", get_flags: 0);
                        $cache->getByKey("s", "a", get_flags: 0);
                        $cache->getMulti(["a"], get_flags: 0);
                        $cache->getMultiByKey("s", ["a"], get_flags: 0);
                        new MemcachedException(message: "x", code: 1);
                    }

                    function rows(PDOStatement $statement): void {
                        $statement->fetchObject(constructorArgs: []);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsOfSplClassesUseThePhp8Names' => [
                'code' => '<?php
                    $fixed = SplFixedArray::fromArray([1, 2], preserveKeys: false);
                    $fixed->offsetSet(index: 0, value: 1);
                    $exists = $fixed->offsetExists(index: 0);
                    $fixed->offsetUnset(index: 0);

                    $list = new SplDoublyLinkedList();
                    $list->add(index: 0, value: 1);
                    $list->offsetSet(index: 0, value: 2);
                    $exists = $list->offsetExists(index: 0);
                    $list->offsetUnset(index: 0);

                    $directory = new DirectoryIterator(directory: ".");
                    $directory->seek(offset: 0);
                    $files = new FilesystemIterator(directory: ".");
                    $recursive = new RecursiveDirectoryIterator(directory: ".");

                    $regex = new RegexIterator(new ArrayIterator([]), pattern: "/a/", pregFlags: 0);
                    $recursiveRegex = new RecursiveRegexIterator(
                        new RecursiveArrayIterator([]),
                        pattern: "/a/",
                        pregFlags: 0,
                    );
                    $tree = new RecursiveTreeIterator(iterator: new RecursiveArrayIterator([]), cachingIteratorFlags: 16);

                    $multiple = new MultipleIterator();
                    $multiple->attachIterator(new ArrayIterator([]), info: "a");

                    $map = new WeakMap();
                    $key = new stdClass();
                    $map->offsetSet(object: $key, value: 1);
                    $exists = $map->offsetExists(object: $key);
                    $map->offsetUnset(object: $key);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsOfArrayObjectAndArrayIteratorUseThePhp8Names' => [
                'code' => '<?php
                    $object = new ArrayObject(array: [3, 1, 2]);
                    $object->uasort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $object->uksort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $object->exchangeArray(array: [1]);
                    $object->setIteratorClass(iteratorClass: ArrayIterator::class);
                    $object->unserialize(data: "");

                    $iterator = new ArrayIterator([1, 2, 3]);
                    $iterator->seek(offset: 1);
                    $iterator->uasort(callback: fn(int $a, int $b): int => $a <=> $b);
                    $iterator->unserialize(data: "");',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'namedArgumentOfSplObjectStorageUnserializeUsesThePhp8Name' => [
                'code' => '<?php
                    $storage = new SplObjectStorage();
                    $storage->unserialize(data: "");',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'arrayIteratorSubclassMayNameTheOffsetParameterLikeArrayAccessOrLikeTheClass' => [
                'code' => '<?php
                    /**
                     * @extends ArrayIterator<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class ByOffset extends ArrayIterator {
                        /** @psalm-mutation-free */
                        #[Override]
                        public function offsetGet(mixed $offset): mixed {
                            return parent::offsetGet($offset);
                        }
                    }

                    /**
                     * @extends ArrayIterator<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class ByKey extends ArrayIterator {
                        /** @psalm-mutation-free */
                        #[Override]
                        public function offsetGet(mixed $key): mixed {
                            return parent::offsetGet($key);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedKeysSplitOverSeveralUnpackedArrays' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["c" => 1.0], ...["a" => 0], ...["b" => "b"]);
                    foo(...["a" => 0, "b" => "b"], ...["c" => 1.0]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectWithPropertiesAcceptsAPseudoPropertyOfAClassThatAllowsDynamicProperties' => [
                'code' => '<?php
                    /** @property int $id */
                    #[AllowDynamicProperties]
                    class Thing {}

                    /** @param object{id: int} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'objectWithPropertiesAcceptsAClassWithPseudoProperties' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{id: int, name: string} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackArrayOrTemplateBoundToTraversable' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /**
                     * @template T of Traversable<int, int>
                     * @param array<int, int>|T $test
                     */
                    function bar($test): void {
                        foo(...$test);
                    }',
            ],
            'unpackArrayOrTraversable' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|Traversable<int, int> $test */
                    $test = [1, 2];
                    foo(...$test);',
            ],
            'namedArgumentWithVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s! Have a nice %s!", "X", args: "weekend");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'unpackedNamedArgumentWithVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s! Have a nice %s!", "X", ...["args" => "weekend"]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentSelectsCallmapOverloadWithThatParameter' => [
                'code' => '<?php
                    setcookie("name", "value", path: "/");
                    setcookie("name", "value", domain: "example.com");
                    setcookie("name", "value", 1, path: "/");',
                'assertions' => [],
                'ignored_issues' => ['InsecureCookie'],
                'php_version' => '8.0',
            ],
            'argumentUnpackingLiteral' => [
                'code' => '<?php
                    function add(int $a, int $b, int $c) : int {
                        return $a + $b + $c;
                    }

                    echo add(1, ...[2, 3]);',
            ],
            'arrayPushArgumentUnpackingWithGoodArg' => [
                'code' => '<?php
                    $a = ["foo"];
                    $b = ["foo", "bar"];

                    array_push($a, ...$b);',
                'assertions' => [
                    '$a' => 'list{string, string, string}',
                ],
            ],
            'arrayMergeArgumentUnpacking' => [
                'code' => '<?php
                    $a = [[1, 2]];
                    $b = array_merge([], ...$a);',
                'assertions' => [
                    '$b===' => 'list{1, 2}',
                ],
            ],
            'preserveTypesWhenUnpacking' => [
                'code' => '<?php
                    /**
                     * @return array<int,array<int,string>>
                     */
                    function getData(): array
                    {
                        return [
                            ["a", "b"],
                            ["c", "d"]
                        ];
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f1(): array
                    {
                        $data = getData();
                        return array_merge($data[0], $data[1]);
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f2(): array
                    {
                        $data = getData();
                        return array_merge(...$data);
                    }

                    /**
                     * @return array<int,string>
                     */
                    function f3(): array
                    {
                        $data = getData();
                        return array_merge([], ...$data);
                    }',
            ],
            'unpackArg' => [
                'code' => '<?php
                    function Foo(string $a, string ...$b) : void {}

                    /** @return array<array-key, string> */
                    function Baz(string ...$c) {
                        Foo(...$c);
                        return $c;
                    }',
            ],
            'unpackByRefArg' => [
                'code' => '<?php
                    function example (int &...$x): void {}
                    $y = 0;
                    example($y);
                    $z = [0];
                    example(...$z);',
                'assertions' => [
                    '$y' => 'int',
                    '$z' => 'array<int, int>',
                ],
            ],
            'callMapClassOptionalArg' => [
                'code' => '<?php
                    class Hello {}
                    $m = new ReflectionMethod(Hello::class, "goodbye");
                    $m->invoke(null, "cool");',
            ],
            'sortFunctions' => [
                'code' => '<?php
                    $a = ["b" => 5, "a" => 8];
                    ksort($a);
                    $b = ["b" => 5, "a" => 8];
                    sort($b);
                    $c = [];
                    sort($c);
                ',
                'assertions' => [
                    '$a' => 'array{a: int, b: int}',
                    '$b' => 'non-empty-list<int>',
                    '$c' => 'array<never, never>',
                ],
            ],
            'arrayModificationFunctions' => [
                'code' => '<?php
                    $a = ["b" => 5, "a" => 8];
                    array_unshift($a, (bool)rand(0, 1));
                    $b = ["b" => 5, "a" => 8];
                    array_push($b, (bool)rand(0, 1));
                ',
                'assertions' => [
                    '$a' => 'non-empty-array<int|string, bool|int>',
                    '$b' => 'array{a: int, b: int, ...<int<0, max>, bool>}',
                ],
            ],
            'byRefArgAssignment' => [
                'code' => '<?php
                    $a = ["hello", "goodbye"];
                    shuffle($a);
                    $a = [0, 1];',
            ],
            'correctOrderValidation' => [
                'code' => '<?php
                    function getString(int $i) : string {
                        return rand(0, 1) ? "hello" : "";
                    }

                    function takesInt(int $i) : void {}

                    $i = rand(0, 10);

                    if (!($i = getString($i))) {}',
            ],
            'allowNullInObjectUnion' => [
                'code' => '<?php
                    /**
                     * @param string|null|object $b
                     */
                    function foo($b) : void {}
                    foo(null);',
            ],
            'allowArrayIntScalarForArrayStringWithArgumentTypeCoercionIgnored' => [
                'code' => '<?php
                    /** @param array<array-key> $arr */
                    function foo(array $arr) : void {
                    }

                    /** @return array<int, scalar> */
                    function bar() : array {
                      return [];
                    }

                    /** @psalm-suppress ArgumentTypeCoercion */
                    foo(bar());',
            ],
            'allowArrayScalarForArrayStringWithArgumentTypeCoercionIgnored' => [
                'code' => '<?php declare(strict_types=1);
                    /** @param array<string> $arr */
                    function foo(array $arr) : void {}

                    /** @return array<int, scalar> */
                    function bar() : array {
                        return [];
                    }

                    /** @psalm-suppress ArgumentTypeCoercion */
                    foo(bar());',
            ],
            'unpackObjectlikeListArgs' => [
                'code' => '<?php
                    $a = [new DateTime(), 1];
                    function f(DateTime $d, int $a): void {}
                    f(...$a);',
            ],
            'unpackWithoutAlteringArray' => [
                'code' => '<?php
                    function takeVariadicInts(int ...$inputs): void {}

                    $a = [3, 5, 7];
                    takeVariadicInts(...$a);',
                'assertions' => [
                    '$a' => 'list{int, int, int}',
                ],
            ],
            'iterableSplat' => [
                'code' => '<?php
                    /** @param iterable<int, mixed> $args */
                    function foo(iterable $args): int {
                        return intval(...$args);
                    }

                    /** @param ArrayIterator<int, mixed> $args */
                    function bar(ArrayIterator $args): int {
                        return intval(...$args);
                    }',
            ],
            'unpackListWithOptional' => [
                'code' => '<?php
                    function foo(string ...$rest):void {}

                    $rest = ["zzz"];

                    if (rand(0,1)) {
                        $rest[] = "xxx";
                    }

                    foo("first", ...$rest);',
            ],
            'useNamedArguments' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            age: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useNamedArgumentsSimple' => [
                'code' => '<?php
                    function takesArguments(string $name, int $age) : void {}

                    takesArguments(name: "hello", age: 5);
                    takesArguments(age: 5, name: "hello");',
            ],
            'useNamedArgumentsSpread' => [
                'code' => '<?php
                    function takesArguments(string $name, int $age) : void {}

                    $args = ["name" => "hello", "age" => 5];
                    takesArguments(...$args);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useNamedVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(age: 5);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'useUnpackedNamedVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(...["age" => 5]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicArgsOptional' => [
                'code' => '<?php
                    bar(...["aaaaa"]);
                    function bar(string $p1, int $p3 = 10) : void {}',
            ],
            'mkdirNamedParameters' => [
                'code' => '<?php declare(strict_types=1);
                    mkdir("/var/test/123", recursive: true);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentWithNoNamedArgumentsIsList' => [
                'code' => '<?php
                    class A {
                        /**
                         * @no-named-arguments
                         * @psalm-return list<int>
                         */
                        public function foo(int ...$values): array
                        {
                            return $values;
                        }
                    }
                ',
            ],
            'SealedAcceptSealed' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    $sealed = ["test" => "str"];
                    a($sealed);
                ',
            ],
            'variadicCallbackArgsCountMatch' => [
                'code' => '<?php
                /**
                 * @param callable(string, string):void $callback
                 * @return void
                 */
                function caller($callback) {}

                /**
                 * @param string ...$bar
                 * @return void
                 */
                function foo(...$bar) {}

                caller("foo");',
            ],
            'variadicCallableArgsCountMatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string, ...int):void $callback
                     * @return void
                     */
                    function var_caller($callback) {}

                    /**
                     * @param string $a
                     * @param int ...$b
                     * @return void
                     */
                    function foo($a, ...$b) {}

                    var_caller("foo");',
            ],
            'mixedNullable' => [
                'code' => '<?php
                    class A {
                        public function __construct(public mixed $default = null) {
                        }
                    }
                    $a = new A;
                    $_v = $a->default;',
                'assertions' => [
                    '$_v===' => 'mixed',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedListBeyondTheDeclaredParametersFitsTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(...[1, 2, 3], ...[4]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'secondUnpackedListStartsAfterTheParametersOfTheFirst' => [
                'code' => '<?php
                    function test(int $a, int $b, array $c): void {
                        echo $a, $b, count($c);
                    }

                    test(...[1, 2], ...[[3]]);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'twoUnpackedShapesPassTheirOwnParameters' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $arg1 = ["a" => "string"];
                    $arg2 = ["b" => 9];

                    test(...$arg1, ...$arg2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'twoUnpackedListsPassTheirOwnParameters' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $list1 = ["string"];
                    $list2 = [9];

                    test(...$list1, ...$list2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeAndNamedArgument' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $args = ["a" => 7];

                    echo add(...$args, b: 8);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unpackedListAndNamedArgument' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $list = [7];

                    echo add(...$list, b: 8);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyScalarParamAcceptsTruthyScalars' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    /**
                     * @param non-empty-scalar $n
                     * @param non-falsy-string $s
                     * @param positive-int $i
                     */
                    function f($n, $s, $i): void {
                        takesNonEmpty("a");
                        takesNonEmpty("00");
                        takesNonEmpty(-1);
                        takesNonEmpty(1.5);
                        takesNonEmpty(true);
                        takesNonEmpty($n);
                        takesNonEmpty($s);
                        takesNonEmpty($i);
                    }',
            ],
            'emptyScalarParamAcceptsFalsyScalars' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesEmpty("");
                        takesEmpty("0");
                        takesEmpty(0);
                        takesEmpty(0.0);
                        takesEmpty(false);
                        takesEmpty($e);
                    }',
            ],
            'scalarParamAcceptsEmptyAndNonEmptyScalars' => [
                'code' => '<?php
                    /** @param scalar $s */
                    function takesScalar($s): void {}

                    /**
                     * @param non-empty-scalar $n
                     * @param empty-scalar $e
                     */
                    function f($n, $e): void {
                        takesScalar($n);
                        takesScalar($e);
                    }',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysThatIsNotAListPassesAsManyArguments' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    /** @param array{2: int, 5: int} $c */
                    function f(array $c): int {
                        return add(...$c);
                    }

                    /** @param array{0: object, 1: string} $c */
                    function g(array $c): bool {
                        return method_exists(...$c);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'neverIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<never, never> $v */
                    function accept($v): void {}
                    /** @param iterable<never, never> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'objectIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<object, int> $v */
                    function accept($v): void {}
                    /** @param iterable<object, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'mixedIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<array-key, int>|Traversable<mixed, int> $v */
                    function accept($v): void {}
                    /** @param iterable<mixed, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'partialIterableKeys' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, int>|Traversable<string|object, int> $v */
                    function accept($v): void {}
                    /** @param iterable<string|object, int> $v */
                    function test(iterable $v): void { accept($v); }
                    PHP,
            ],
            'iterableIntersectionFitsUnion' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, int>|(Traversable<int, int>&Countable) $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
            ],
            'iterableObjectIntersectionFitsTraversable' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param Traversable<int, int>&Countable $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
            ],
            'untypedArgumentToUnboundedTemplateIsNotMixedArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $x
                     */
                    function f($x): void {}
                    /** @template T */
                    class C {
                        /** @param T $x */
                        public function f($x): void {}
                    }
                    class A {}
                    function g(C $c): void {
                        f((new A)->undefined());
                        $c->f((new A)->undefined());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod'],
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
            'arrayUnionPassedToASealedShapeParamIsAMixedCoercion' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'splObjectStorageSubclassKeepingTheLegacyUnserializeParameterNameIsAMismatch' => [
                'code' => '<?php
                    /** @extends SplObjectStorage<object, mixed> */
                    class Storage extends SplObjectStorage
                    {
                        public function unserialize($serialized): void {}
                    }',
                'error_message' => 'ParamNameMismatch',
                'error_levels' => ['ImmutableDependency'],
                'php_version' => '8.0',
            ],
            'unsealedShapeWithAStringKeyedFallbackPassedToASealedShapeParamIsACoercion' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array<string, int> $o */
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedShapePassedToASealedListParamIsACoercion' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param array<array-key, int> $o */
                    function h(array $o): void { g($o + [0 => 1]); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedListWithAnInvalidDeclaredEntryPassedToASealedListParamIsInvalid' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param list{string, ...<int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'unsealedShapeWithAFallbackNoKeyOfASealedShapeParamAcceptsIsInvalid' => [
                'code' => '<?php
                    /** @param array{a?: int, b?: string} $x */
                    function g(array $x): void {}
                    /** @param array<string, object> $o */
                    function h(array $o): void { g($o + ["a" => 1]); }',
                'error_message' => 'InvalidArgument',
            ],
            'numericPassedToAnArrayKeyParamIsInvalid' => [
                'code' => '<?php
                    /** @param array-key $k */
                    function takesKey($k): void {}
                    /** @param numeric $n */
                    function a($n): void { takesKey($n); }',
                'error_message' => 'Argument 1 of takesKey expects array-key, but numeric provided',
            ],
            'numericReturnedAsAnArrayKeyIsInvalid' => [
                'code' => '<?php
                    /**
                     * @param numeric $n
                     * @return array-key
                     */
                    function toKey($n) {
                        return $n;
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'undefinedVariableStaysUndefinedAfterACall' => [
                'code' => '<?php
                    function takesInt(int $_i): void {}

                    function f(): void {
                        /** @psalm-suppress UndefinedVariable */
                        takesInt($a);
                        takesInt($a);
                    }',
                'error_message' => 'UndefinedVariable',
                'error_levels' => ['MixedArgument'],
            ],
            'falseOfAValueDoesNotMakeItPossiblyValidForAScalarParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|int|string|float|bool $b): void {}

                    function f(Foo|false $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateOfFalseDoesNotMakeAValuePossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    /**
                     * @template T of false
                     * @param Foo|T $foo
                     */
                    function f($foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateOfBoolMakesAValuePossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    /**
                     * @template T of bool
                     * @param Foo|T $foo
                     */
                    function f($foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'falseOfAValueDoesNotMakeItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|false $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'boolOfAValueMakesItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|bool $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'trueOfAValueMakesItPossiblyValidForABoolParameter' => [
                'code' => '<?php
                    final class Foo {}
                    final class Bar {}

                    function takes(Bar|bool $b): void {}

                    function f(Foo|true $foo): void {
                        takes($foo);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'arrayObjectNamedArgumentsOfPhp7AreRejected' => [
                'code' => '<?php
                    $o = new ArrayObject([3, 1, 2]);
                    $o->uasort(cmp_function: fn(int $a, int $b): int => $a <=> $b);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedKeyOfUnpackedArrayOfTheWrongType' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["a" => "wrong"], ...["b" => "b"], ...["c" => 1.0]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedKeysOfUnpackedArraysMissingAParameter' => [
                'code' => '<?php
                    function foo(int $a, string $b, float $c): void {
                        echo $a, $b, $c;
                    }

                    foo(...["a" => 0], ...["b" => "b"]);',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectWithPropertiesRejectsAPseudoPropertyOfAClassWithoutAMagicGetter' => [
                'code' => '<?php
                    /** @property int $id */
                    class Thing {}

                    /** @param object{id: int} $object */
                    function takesObject(object $object): int {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAPseudoPropertyOfAnotherType' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{id: string} $object */
                    function takesObject(object $object): string {
                        return $object->id;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWithPropertiesRejectsAMissingPseudoProperty' => [
                'code' => '<?php
                    /**
                     * @property int $id
                     * @property-read string $name
                     */
                    class Thing {
                        public function __get(string $name): mixed {
                            return 1;
                        }
                    }

                    /** @param object{missing: int} $object */
                    function takesObject(object $object): int {
                        return $object->missing;
                    }

                    takesObject(new Thing());',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackClassStringMapOrInt' => [
                'code' => '<?php
                    class A {}

                    /** @var class-string-map<A, A>|int $arr */
                    $arr = [];
                    var_dump(...$arr);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Tried to unpack non-iterable',
            ],
            'unpackArrayOrTemplateBoundToInt' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /**
                     * @template T of int
                     * @param array<int, int>|T $test
                     */
                    function bar($test): void {
                        foo(...$test);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'unpackArrayOrObject' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|object $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|object',
            ],
            'unpackArrayOrInt' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|int $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|int',
            ],
            'unpackArrayOrNull' => [
                'code' => '<?php
                    function foo(int $a, int $b): void {}

                    /** @var array<int, int>|null $test */
                    $test = [1, 2];
                    foo(...$test);',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:28 - Tried to unpack non-iterable array<int, int>|null',
            ],
            'namedArgumentsRepeatingVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {}

                    write("Hi", args: "X", args: "Y");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedKeyRepeatedByNamedVariadicParamName' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {}

                    write("Hi", ...["args" => "X"], args: "Y");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:53',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentUsedTwiceBesideVariadic' => [
                'code' => '<?php
                    function write(string $message, string ...$args): void {
                        printf($message, ...$args);
                    }

                    write("Hello, %s!", message: "Hi", args: "X");',
                'error_message' => 'InvalidNamedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:41',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentNamingTheVariadicParamOfANativeFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect(array: $a, arrays: $b);
                    }',
                'error_message' => 'Parameter $arrays does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unknownNamedArgumentAfterAPositionalOneOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect($a, hello: $b);
                    }',
                'error_message' => 'Parameter $hello does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedUnknownStringKeyOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_intersect($a, ...["hello" => $b]);
                    }',
                'error_message' => 'Parameter $hello does not exist on function array_intersect',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unpackedStringKeyOfANativeVariadicFunction' => [
                'code' => '<?php
                    function f(array $a, array $b): void {
                        array_merge($a, ...["key" => $b]);
                    }',
                'error_message' => 'NamedArgumentNotAllowed - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:44',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'namedArgumentUnknownToEveryCallmapOverload' => [
                'code' => '<?php
                    setcookie("name", "value", nonexistent: "/");',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => ['InsecureCookie'],
                'php_version' => '8.0',
            ],
            'namedArgumentUnknownToEveryCallmapOverloadIsNotTakenByTheVariadicOne' => [
                'code' => '<?php
                    max([1, 2], foo: 3);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'iterableInUnionPassedToArrayParam' => [
                'code' => '<?php
                    function takesArray(array $a): void {}

                    /** @param list<int>|iterable<string> $values */
                    function f(iterable $values): void {
                        takesArray($values);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'arrayPushArgumentUnpackingWithBadArg' => [
                'code' => '<?php
                    $a = [];
                    $b = "hello";

                    $a[] = "foo";

                    array_push($a, ...$b);',
                'error_message' => 'InvalidArgument',
            ],
            'possiblyInvalidArgument' => [
                'code' => '<?php
                    $foo = [
                        "a",
                        ["b"],
                    ];

                    $a = array_map(
                        function (string $uuid): string {
                            return $uuid;
                        },
                        $foo[rand(0, 1)]
                    );',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'possiblyInvalidArgumentWithOverlap' => [
                'code' => '<?php
                    class A {}
                    class B {}
                    class C {}

                    $foo = rand(0, 1) ? new A : new B;

                    /** @param B|C $b */
                    function bar($b) : void {}

                    bar($foo);',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'possiblyInvalidArgumentWithMixed' => [
                'code' => '<?php declare(strict_types=1);
                    /** @psalm-suppress MixedArgument */
                    function foo($a) : void {
                        if (rand(0, 1)) {
                            $a = 0;
                        }

                        echo strlen($a);
                    }',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'expectsNonNullAndPassedPossiblyNull' => [
                'code' => '<?php
                    /**
                     * @param mixed|null $mixed_or_null
                     */
                    function foo($mixed, $mixed_or_null): void {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        new Exception($mixed_or_null);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'useInvalidNamedArgument' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            aage: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'usePositionalArgAfterNamed' => [
                'code' => '<?php
                    final class Person
                    {
                        public function __construct(
                            public string $name,
                            public int $age,
                        ) { }
                    }

                    new Person(name: "", 0);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'useUnpackedInvalidNamedArgument' => [
                'code' => '<?php
                    class CustomerData {
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{aage: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(...$input);
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgsMethod' => [
                'code' => '<?php
                    class CustomerData
                    {
                        /** @no-named-arguments */
                        public function __construct(
                            public string $name,
                            public string $email,
                            public int $age,
                        ) {}
                    }

                    /**
                     * @param array{age: int, name: string, email: string} $input
                     */
                    function foo(array $input) : CustomerData {
                        return new CustomerData(
                            age: $input["age"],
                            name: $input["name"],
                            email: $input["email"],
                        );
                    }',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgsFunction' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function takesArguments(string $name, int $age) : void {}

                    takesArguments(age: 5, name: "hello");',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'arrayWithoutAllNamedParameters' => [
                'code' => '<?php
                    class User {
                        public function __construct(
                            public int $id,
                            public string $name,
                            public int $age
                        ) {}
                    }

                    /**
                     * @param array{id: int, name: string} $data
                     */
                    function processUserDataInvalid(array $data) : User {
                        return new User(...$data);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedArgumentShowsExactParamType' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @param non-empty-string $a
                         */
                        public function f(string $a): void;
                    }

                    function g(I $i, mixed $m): void {
                        $i->f($m);
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31 - Argument 1 of'
                    . ' I::f cannot be mixed, expecting non-empty-string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixedArgumentFromUntypedExpressionShowsExactParamType' => [
                'code' => '<?php
                    /** @param numeric-string $s */
                    function f(string $s): void {}
                    f(eval(\'return "42";\'));',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting numeric-string',
            ],
            'nonNumericStringInListOfScalarsWithNumericString' => [
                'code' => '<?php
                    /** @param list<int|float|bool|numeric-string> $a */
                    function d(array $a): void {}
                    d(["a42"]);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:23 - Argument 1 of d'
                    . ' expects list<bool|float|int|numeric-string>, but list{\'a42\'} provided',
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfGeneratedTemplate' => [
                'code' => '<?php
                    class A {}
                    trim((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:26 - Argument 1 of'
                    . ' trim cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfConditionalParam' => [
                'code' => '<?php
                    /** @return ($s is non-empty-string ? int : bool) */
                    function f(string $s): int|bool {
                        return $s !== "" ? 1 : false;
                    }
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
                'php_version' => '8.0',
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     * @param T $s
                     */
                    function f(string $s): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfClassStringOfTemplate' => [
                'code' => '<?php
                    class A {}
                    /**
                     * @template T of A
                     * @param class-string<T> $c
                     */
                    function f(string $c): void {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting class-string<A',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsValueOfTemplateBoundByPreviousArgument' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @param T $a
                     * @param value-of<T> $v
                     */
                    function f(array $a, int $v): void {}
                    class A {}
                    f(["a" => 1], (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:35 - Argument 2 of'
                    . ' f cannot be mixed, expecting 1',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateTheArgumentWouldWiden' => [
                'code' => '<?php
                    /**
                     * @template T of int|string
                     * @param T $a
                     * @param T $b
                     */
                    function f($a, $b): void {}
                    class A {}
                    f(1, (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:26 - Argument 2 of'
                    . ' f cannot be mixed, expecting int|string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateBoundedByATemplateDeclaredAfter' => [
                'code' => '<?php
                    /**
                     * @template K of key-of<T>
                     * @template T of array<string, int>
                     * @param K $k
                     */
                    function f(string $k): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsBoundOfTemplateBoundedByAnotherTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of array<string, int>
                     * @template K of key-of<T>
                     * @param K $k
                     */
                    function f(string $k): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting string',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionShowsClassTemplateBoundByReceiver' => [
                'code' => '<?php
                    /** @template T */
                    class C {
                        /** @param T $x */
                        public function f($x): void {}
                    }
                    class A {}
                    /** @param C<int> $c */
                    function g(C $c): void {
                        $c->f((new A)->undefined());
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:31 - Argument 1 of'
                    . ' C::f cannot be mixed, expecting int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionToAVariadicTemplateParam' => [
                'code' => '<?php
                    class A {}
                    function f(array $x): array {
                        return array_merge((new A)->undefined(), $x);
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:44 - Argument 1 of'
                    . ' array_merge cannot be mixed, expecting array<array-key, mixed',
                'error_levels' => ['UndefinedMethod', 'MixedReturnTypeCoercion'],
            ],
            'mixedArgumentFromUntypedExpressionAfterTheFirstOfAVariadicTemplateParam' => [
                'code' => '<?php
                    class A {}
                    function f(array $x): array {
                        return array_merge($x, (new A)->undefined());
                    }',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:48 - Argument 2 of'
                    . ' array_merge cannot be mixed, expecting array<array-key, mixed',
                'error_levels' => ['UndefinedMethod', 'MixedReturnTypeCoercion'],
            ],
            'mixedArgumentFromUntypedExpressionShowsTheTypeOfEachArgumentOfAVariadicParam' => [
                'code' => '<?php
                    /** @param list<int> ...$xs */
                    function f(array ...$xs): void {}
                    class A {}
                    f((new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:23 - Argument 1 of'
                    . ' f cannot be mixed, expecting list<int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'mixedArgumentFromUntypedExpressionToAVariadicScalarParam' => [
                'code' => '<?php
                    function f(int ...$xs): void {}
                    class A {}
                    f(1, (new A)->undefined());',
                'error_message' => 'MixedArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:26 - Argument 2 of'
                    . ' f cannot be mixed, expecting int',
                'error_levels' => ['UndefinedMethod'],
            ],
            'arrayWithoutAllNamedParametersSuppressMixed' => [
                'code' => '<?php
                    class User {
                        public function __construct(
                            public int $id,
                            public string $name,
                            public int $age
                        ) {}
                    }

                    /**
                     * @param array{id: int, name: string} $data
                     */
                    function processUserDataInvalid(array $data) : User {
                        /** @psalm-suppress MixedArgument */
                        return new User(...$data);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'wrongTypeVariadicArguments' => [
                'code' => '<?php
                    function takesArguments(int ...$args) : void {}

                    takesArguments(age: "abc");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'byrefVarSetsPossible' => [
                'code' => '<?php
                    /**
                     * @param mixed $a
                     * @psalm-param-out int $a
                     */
                    function takesByRef(&$a) : void {
                        $a = 5;
                    }

                    if (rand(0, 1)) {
                        takesByRef($b);
                    }

                    echo $b;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
            ],
            'overwriteNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(param: 1, param: 2);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteOrderedNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(1, param: 2);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overwriteOrderedWithUnpackedNamedParam' => [
                'code' => '<?php
                    function test(int $param, int $param2): void {
                        echo $param + $param2;
                    }

                    test(1, ...["param" => 2]);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentIsNotList' => [
                'code' => '<?php
                    /** @psalm-return list<int> */
                    function foo(int ...$values): array
                    {
                        return $values;
                    }
                ',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'preventUnpackingPossiblyIterable' => [
                'code' => '<?php
                    function foo(int $arg1, int $arg2): void {}

                    /** @var iterable<int, int>|object */
                    $test = [1, 2];
                    foo(...$test);
                ',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'preventUnpackingPossiblyArray' => [
                'code' => '<?php
                    function foo(int $arg1, int $arg2): void {}

                    /** @var array<int, int>|object */
                    $test = [1, 2];
                    foo(...$test);
                ',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'noNamedArguments' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function foo(int $arg1, int $arg2): void {}

                    foo(arg2: 0, arg1: 1);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'noNamedArgumentsUnpackIterable' => [
                'code' => '<?php
                    /** @no-named-arguments */
                    function foo(int $arg1, int $arg2): void {}

                    /** @var iterable<string, int> */
                    $test = ["arg1" => 1, "arg2" => 2];
                    foo(...$test);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variadicArgumentWithNoNamedArgumentsPreventsPassingArrayWithStringKey' => [
                'code' => '<?php
                    /**
                     * @no-named-arguments
                     * @psalm-return list<int>
                     */
                    function foo(int ...$values): array
                    {
                        return $values;
                    }

                    foo(...["a" => 0]);
                ',
                'error_message' => 'NamedArgumentNotAllowed',
            ],
            'unpackNonArrayKeyIterable' => [
                'code' => '<?php
                    function foo(string ...$args): void {}

                    /** @var Iterator<float, string> */
                    $test = null;
                    foo(...$test);
                ',
                'error_message' => 'InvalidArgument',
            ],
            'numericStringIsNotNonFalsy' => [
                'code' => '<?php
                    /** @param non-falsy-string $arg */
                    function foo(string $arg): string
                    {
                        return $arg;
                    }

                    /** @return numeric-string */
                    function bar(): string
                    {
                        return "0";
                    }

                    foo(bar());
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'objectIsNotObjectWithProperties' => [
                'code' => '<?php

                    function makeObj(): object {
                        return (object)["a" => 42];
                    }

                    /** @param object{hmm:float} $_o */
                    function takesObject($_o): void {}

                    takesObject(makeObj()); // expected: ArgumentTypeCoercion
                ',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'objectRedundantCast' => [
                'code' => '<?php

                    function makeObj(): object {
                        return (object)["a" => 42];
                    }

                    function takesObject(object $_o): void {}

                    takesObject((object)makeObj()); // expected: RedundantCast
                ',
                'error_message' => 'RedundantCast',
            ],
            'MissingMandatoryParamWithNamedParams' => [
                'code' => '<?php
                class User
                {
                    public function __construct(
                        protected string $name,
                        protected string $problematicOne,
                        protected string $id = "",
                    ){}
                }

                new User(
                name: "John",
                id: "asd",
                );
                ',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'SealedCoercesUnsealed' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    /** @var array{test: string, ...} */
                    $unsealed = [];
                    a($unsealed);
                ',
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'listPassedToASealedListParamIsACoercion' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param list<int> $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:5',
            ],
            'unsealedShapeWithAnOptionalKeyPassedToAShapeRequiringItIsACoercion' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function g(array $x): void {}
                    /** @param array{a?: int, ...<string, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'unsealedShapeWithAnInvalidOptionalKeyPassedToAShapeRequiringItIsInvalid' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function g(array $x): void {}
                    /** @param array{a?: string, ...<string, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'unsealedArrayWithAnInvalidDeclaredEntryPassedToASealedListParamIsInvalid' => [
                'code' => '<?php
                    /** @param list{int} $x */
                    function g(array $x): void {}
                    /** @param array{0: string, ...<array-key, int>} $o */
                    function h(array $o): void { g($o); }',
                'error_message' => 'InvalidArgument',
            ],
            'SealedRefuseSealedExtra' => [
                'code' => '<?php
                    /** @param array{test: string} $a */
                    function a(array $a): string {
                        return $a["test"];
                    }

                    $sealedExtraKeys = ["test" => "str", "somethingElse" => "test"];
                    a($sealedExtraKeys);
                ',
                'error_message' => 'InvalidArgument - src'  . DIRECTORY_SEPARATOR . 'somefile.php:8:23 - Argument 1 of a expects array{test: string}, but array{somethingElse: \'test\', test: \'str\'} provided' . "\n"
                    . '  extra key \'somethingElse',
            ],
            'shapeMismatchNamesEachKeyThatDoesNotFit' => [
                'code' => '<?php
                    /**
                     * @param array{id: int, email: string, name: string, plan: string, period: string, expires: string, country: string, ua: string, ip: string, version: string} $context
                     */
                    function report(array $context): void { echo count($context); }

                    /**
                     * @param array{id: string, email: string, name: string, plan: string, expires: string, country: string, ua: ?string, ip: string, version: string} $row
                     */
                    function f(array $row): void {
                        report($row);
                    }',
                'error_message' => 'ua: null|string, version: string} provided' . "\n"
                    . '  key \'period\' is missing' . "\n"
                    . '  offset \'id\' expects int, string provided' . "\n"
                    . '  offset \'ua\' expects string, null|string provided',
            ],
            'shapeMismatchNamesKeysThatArePossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int, b: int, ...<string, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{a?: int, ...<string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  keys \'a\', \'b\' are possibly undefined',
            ],
            'shapeMismatchNamesAKeyTheFallbackOfAnUnsealedArrayRulesOutAsMissing' => [
                'code' => '<?php
                    /** @param array{a: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<int, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'a\' is missing',
            ],
            'shapeMismatchNamesAKeyATemplateFallbackKeyMayAllowAsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{a: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /**
                     * @template TKey of array-key
                     * @param array{x: int, ...<TKey, int>} $v
                     */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'a\' is possibly undefined' . "\n" . '  extra key \'x',
            ],
            'shapeMismatchNamesAClassStringKeyAClassStringFallbackMayHaveAsPossiblyUndefined' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param array{Foo::class: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{x: int, ...<class-string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key Foo::class is possibly undefined' . "\n" . '  extra key \'x',
            ],
            'shapeMismatchNamesAClassStringKeyALiteralFallbackMayHaveAsPossiblyUndefined' => [
                'code' => '<?php
                    final class A {}

                    /** @param array{A::class: int, b: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<"A", int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key A::class is possibly undefined',
            ],
            'shapeMismatchNamesAKeyTooLongForALiteralTypeAsPossiblyUndefined' => [
                'code' => '<?php
                    /** @param array{' . str_repeat('a', 1000) . ': int, b: int, ...<array-key, int>} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{b: int, ...<lowercase-string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'provided' . "\n" . '  key \'' . str_repeat('a', 1000) . '\' is possibly undefined',
            ],
            'shapeMismatchWithAClassStringKeyTooLongForALiteralTypeIsReported' => [
                'code' => '<?php
                    final class A' . str_repeat('a', 999) . ' {}

                    /** @param array{A' . str_repeat('a', 999) . '::class: int, b: int, ...<array-key, int>} $x */
                    function takes($x): void {}

                    /** @param array{b: int, ...<string, int>} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:56 - Argument 1 of takes'
                    . ' expects array{A' . str_repeat('a', 999) . '::class: int, b: int, ...<array-key, int>},'
                    . ' but array{b: int, ...<string, int>} provided' . "\n"
                    . '  key A' . str_repeat('a', 999) . '::class is possibly undefined',
            ],
            'shapeMismatchNamesTheReturnTypeOfTheCallableEntryNotTheKeysOfTheShapeItReturns' => [
                'code' => '<?php
                    /** @param array{cb: callable(): array{a: int}} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param Closure(): array{a: string} $c */
                    function f(Closure $c): void { takes(["cb" => $c]); }',
                // the line would name an offset within the return type of the callable at an offset
                'error_message' => 'provided' . "\n"
                    . '  the callable at offset \'cb\' returns array{a: string}, array{a: int} expected',
            ],
            'shapeCoercionNamesTheKeysOfTheParentType' => [
                'code' => '<?php
                    /** @param array{a: int, b: int} $x */
                    function takes(array $x): void { echo count($x); }

                    /** @param array{a: ?int, b: int} $v */
                    function f(array $v): void { takes($v); }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:56 - Argument 1 of takes expects array{a: int, b: int}, but parent type array{a: int|null, b: int} provided' . "\n"
                    . '  offset \'a\' expects int, int|null provided',
            ],
            'callbackArgsCountMismatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string, string):void $callback
                     * @return void
                     */
                    function caller($callback) {}

                    /**
                     * @param string $a
                     * @return void
                     */
                    function foo($a) {}

                    caller("foo");',
                'error_message' => 'PossiblyInvalidArgument',
            ],
            'callableArgsCountMismatch' => [
                'code' => '<?php
                    /**
                     * @param callable(string):void $callback
                     * @return void
                     */
                    function caller($callback) {}

                    /**
                     * @param string $a
                     * @param string $b
                     * @return void
                     */
                    function foo($a, $b) {}

                    caller("foo");',
                'error_message' => 'InvalidArgument',
            ],
            'unpackedListBeyondTheDeclaredParametersIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(...[1, 2, 3], ...["bad"]);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListAfterPositionalArgumentsBeyondTheParametersIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    function test(int $a, int $b, int ...$rest): void {
                        echo $a, $b, count($rest);
                    }

                    test(1, 2, 3, ...["bad"]);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:38 - Argument 4 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListBeyondTheParametersOfAMethodIsCheckedAgainstTheVariadic' => [
                'code' => '<?php
                    final class C {
                        public function m(int $a, int ...$rest): void {
                            echo $a, count($rest);
                        }
                    }

                    (new C())->m(...[1, 2], ...["bad"]);',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:48 - Argument 3 of C::m expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'secondUnpackedListIsCheckedAgainstTheNextParameter' => [
                'code' => '<?php
                    function test(int $a, int $b, array $c): void {
                        echo $a, $b, count($c);
                    }

                    test(...[1, 2], ...["bad"]);',
                'error_message' => 'Argument 3 of test expects array',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentsAreNumberedByTheirParameter' => [
                'code' => '<?php
                    final class Style {
                        public function __construct(?int $a = null, ?string $b = null, ?bool $c = null) {}
                    }

                    /** @param array<string, mixed> $slots */
                    function f(array $slots): Style {
                        return new Style(
                            c: $slots["c"] ?? null,
                            b: $slots["b"] ?? null,
                        );
                    }',
                'error_message' => 'Argument 3 of Style::__construct cannot be mixed|null, expecting bool|null',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentAfterAPositionalOneIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a, string $b = "", int $c = 0): void {
                        echo $a, $b, $c;
                    }

                    test(1, c: "bad");',
                'error_message' => 'Argument 3 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentCollectedByTheVariadicIsNumberedAfterTheParameters' => [
                'code' => '<?php
                    function test(int $a = 0, int ...$rest): void {
                        echo $a, count($rest);
                    }

                    test(foo: "bad");',
                'error_message' => 'Argument 2 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedNamedValueIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a = 0, string $b = "", int $c = 0): void {
                        echo $a, $b, $c;
                    }

                    test(...["c" => "bad"]);',
                'error_message' => 'Argument 3 of test expects int',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedByRefArgumentOfAFunctionIsNumberedByItsParameter' => [
                'code' => '<?php
                    function test(int $a, ?int &$b): void {
                        $b = $a;
                    }

                    test(b: 1, a: 1);',
                'error_message' => 'Parameter 2 of test expects a variable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'namedByRefArgumentOfAnInternalFunctionMustBeAVariable' => [
                'code' => '<?php
                    preg_match("/a/", matches: [], subject: "a");',
                'error_message' => 'Parameter 3 of preg_match expects a variable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedVariadicIsCheckedNextToANamedArgumentOfTheSameName' => [
                'code' => '<?php
                    function test(int ...$args): void {
                        echo count($args);
                    }

                    test(...["bad"], args: 1);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeStillChecksTheTypeOfItsOwnParameter' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $arg1 = ["a" => 5];
                    $arg2 = ["b" => 9];

                    test(...$arg1, ...$arg2);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedListStillChecksTheTypeOfItsOwnParameter' => [
                'code' => '<?php
                    function test(string $a, int $b): void {
                        echo $a, $b;
                    }

                    $list1 = [5];
                    $list2 = [9];

                    test(...$list1, ...$list2);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedShapeAndNamedArgumentWithBadType' => [
                'code' => '<?php
                    function add(int $a, int $b): int {
                        return $a + $b;
                    }

                    $args = ["a" => 7];

                    echo add(...$args, b: "x");',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unpackedArrayStillChecksTheParamsNotPassedByName' => [
                'code' => '<?php
                    function f(int $a, int $b, int $c): int {
                        return $a + $b + $c;
                    }

                    /** @var array<string, string> $args */
                    $args = [];

                    echo f(...$args, c: 3);',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nonEmptyScalarParamRejectsEmptyString' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    takesNonEmpty("");',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamRejectsZero' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    takesNonEmpty(0);',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesNonEmpty($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nonEmptyScalarParamCoercesScalar' => [
                'code' => '<?php
                    /** @param non-empty-scalar $n */
                    function takesNonEmpty($n): void {}

                    function f(int $i): void {
                        takesNonEmpty($i);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'emptyScalarParamRejectsNonEmptyString' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    takesEmpty("a");',
                'error_message' => 'InvalidArgument',
            ],
            'emptyScalarParamRejectsNonZeroInt' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    takesEmpty(1);',
                'error_message' => 'InvalidArgument',
            ],
            'emptyScalarParamRejectsNonEmptyScalar' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesEmpty($n);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'trueParamRejectsEmptyScalar' => [
                'code' => '<?php
                    function takesTrue(true $t): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesTrue($e);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'positiveIntParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param positive-int $i */
                    function takesPositive(int $i): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesPositive($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'nonFalsyStringParamRejectsEmptyScalar' => [
                'code' => '<?php
                    /** @param non-falsy-string $s */
                    function takesNonFalsy(string $s): void {}

                    /** @param empty-scalar $e */
                    function f($e): void {
                        takesNonFalsy($e);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'zeroRangeParamRejectsNonEmptyScalar' => [
                'code' => '<?php
                    /** @param int<0, 0> $z */
                    function takesZero(int $z): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesZero($n);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'trueParamCoercesNonEmptyScalar' => [
                'code' => '<?php
                    function takesTrue(true $t): void {}

                    /** @param non-empty-scalar $n */
                    function f($n): void {
                        takesTrue($n);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'emptyScalarParamCoercesScalar' => [
                'code' => '<?php
                    /** @param empty-scalar $e */
                    function takesEmpty($e): void {}

                    /** @param scalar $s */
                    function f($s): void {
                        takesEmpty($s);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysPassesTheValuesInTheOrderOfTheShape' => [
                'code' => '<?php
                    /** @param array{1: string, 0: object} $c */
                    function f(array $c): bool {
                        return method_exists(...$c);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'spreadOfAnArrayShapeWithIntegerKeysStillReportsTooFewArguments' => [
                'code' => '<?php
                    function add(int $a, int $b, int $c): int {
                        return $a + $b + $c;
                    }

                    /** @param array{2: int, 5: int} $c */
                    function f(array $c): int {
                        return add(...$c);
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'emptyArrayForANonEmptyArrayOrTraversableParam' => [
                'code' => '<?php
                    /** @param non-empty-array<int, int>|Traversable<int, int> $x */
                    function nonEmpty($x): void {}

                    nonEmpty([]);',
                'error_message' => 'InvalidArgument',
            ],
            'iterableToListOrTraversableParentChildCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param list<ConcreteItem>|Traversable<int, ConcreteItem> $v */
                    function accept($v): void {}
                    /** @param iterable<int, Item> $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'mixedIterableToListOrTraversableCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param list<string>|Traversable<string> $v */
                    function accept($v): void {}
                    /** @param iterable<mixed, mixed> $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'arrayToIterableMixedCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param iterable<string> $v */
                    function accept($v): void {}
                    /** @param array $v */
                    function test($v): void { accept($v); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'mixedIterableReturnToListOrTraversableCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param iterable<mixed, mixed> $v
                     * @return list<string>|Traversable<string>
                     */
                    function f($v) { return $v; }
                    PHP,
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'arrayReturnToIterableMixedCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array $v
                     * @return iterable<string>
                     */
                    function f($v) { return $v; }
                    PHP,
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'iterableParentChildCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    interface Item {}
                    final class ConcreteItem implements Item {}
                    /** @param iterable<array-key, ConcreteItem> $values */
                    function accept(iterable $values): void {}
                    /** @param iterable<array-key, Item> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'mixedIterableArgumentCoercion' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<array-key, string> $values */
                    function accept(iterable $values): void {}
                    /** @param iterable<mixed, mixed> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'MixedArgumentTypeCoercion',
            ],
            'mixedIterableCannotBeArray' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string> $values */
                    function accept(array $values): void {}
                    /** @param iterable<mixed, mixed> $values */
                    function test(iterable $values): void { accept($values); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'incompatibleIterableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param list<int>|Traversable<int, int> $x */
                    function accept($x): void {}
                    /** @param iterable<string, string> $i */
                    function test(iterable $i): void { accept($i); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'nestedTraversableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, Traversable>|int $x */
                    function accept($x): void {}
                    /** @param iterable<string, string> $i */
                    function test(iterable $i): void { accept($i); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'iterableIntersectionPreservesConstraint' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<int, int>|(Traversable<int, int>&Iterator) $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'iterableIntersectionPreservesGenerics' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param array<string, string>|Traversable<string, string> $value */
                    function accept($value): void {}
                    /** @param iterable<int, int>&Countable $value */
                    function test(iterable $value): void { accept($value); }
                    PHP,
                'error_message' => 'InvalidArgument',
            ],
            'hardArrayKeyMismatchArgument' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<string, int> $v */
                    function accept(iterable $v): void {}
                    /** @param array<int, mixed> $v */
                    function test(array $v): void { accept($v); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
            ],
            'hardArrayKeyMismatchReturn' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, mixed> $v
                     * @return iterable<string, int>
                     */
                    function test(array $v): iterable { return $v; }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
            ],
            'hardArrayKeyMismatchArgumentWithMixedSuppressed' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param iterable<string, int> $v */
                    function accept(iterable $v): void {}
                    /** @param array<int, mixed> $v */
                    function test(array $v): void { accept($v); }
                    PHP,
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => ['MixedArgumentTypeCoercion', 'MixedReturnTypeCoercion'],
            ],
            'hardArrayKeyMismatchReturnWithMixedSuppressed' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @param array<int, mixed> $v
                     * @return iterable<string, int>
                     */
                    function test(array $v): iterable { return $v; }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['MixedArgumentTypeCoercion', 'MixedReturnTypeCoercion'],
            ],
        ];
    }
}

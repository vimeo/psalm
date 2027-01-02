<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;

use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function getcwd;
use function preg_match;
use function sort;

use const DIRECTORY_SEPARATOR;

/**
 * The capability model: `@psalm-capabilities`, what each named purity level allows, closure
 * types with a purity, and the operations that require a capability.
 */
final class CapabilitiesTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'writeCachesFunctionWritesGlobalStateCalledWhereGlobalsMayBeWritten' => [
                'code' => '<?php
                    final class Memo {
                        /** @var array<string, string> */
                        private static array $values = [];

                        /** @psalm-capabilities read-globals|write-caches */
                        public static function remember(string $key, string $value): string {
                            return self::$values[$key] ??= $value;
                        }
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function caller(): string {
                        return Memo::remember("k", "v");
                    }',
            ],
            'writeCachesMethodWritesPropertiesCalledWhereNoObjectMayBeWritten' => [
                'code' => '<?php
                    final class Connection {
                        public int $queries = 0;
                    }

                    final class Mapper {
                        private ?Connection $connection = null;

                        /** @var array<string, string> */
                        private array $rows = [];

                        /** @psalm-capabilities read-props|write-caches */
                        public function find(string $id): string {
                            $this->connection ??= new Connection();
                            $this->connection->queries++;
                            return $this->rows[$id] ??= "row " . $id;
                        }
                    }

                    /** @psalm-capabilities read-props|write-caches */
                    function caller(Mapper $mapper): string {
                        return $mapper->find("1");
                    }',
            ],
            'writeCachesOverrideOfWriteGlobalsMethod' => [
                'code' => '<?php
                    interface Store {
                        /** @psalm-capabilities read-globals|write-globals */
                        public function put(string $value): void;
                    }

                    final class Cache implements Store {
                        /** @var list<string> */
                        private static array $values = [];

                        /** @psalm-capabilities read-globals|write-caches */
                        #[Override]
                        public function put(string $value): void {
                            self::$values[] = $value;
                        }
                    }',
            ],
            'unannotatedOverrideOfAContractWithoutWriteRefs' => [
                'code' => '<?php
                    interface Sink {
                        /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                        public function write(string $line): void;
                    }

                    final class FileSink implements Sink {
                        /** @var list<string> */
                        public static array $lines = [];

                        #[Override]
                        public function write(string $line): void {
                            self::$lines[] = $line;
                            echo $line;
                        }
                    }',
            ],
            'conditionalCapabilitiesOfAParameterWithADocblockType' => [
                'code' => '<?php
                    final class Shower {
                        /**
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         * @param scalar|object|null $value
                         */
                        public function show($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                            }
                            return 1;
                        }

                        /**
                         * @param scalar|object|null $value
                         * @return ($value is scalar|null ? 1 : 2)
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public static function showStatic($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                                return 2;
                            }
                            return 1;
                        }
                    }

                    final class Shown {
                        public int $n = 1;

                        /**
                         * @param scalar|object|null $value
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public function __construct($value = null) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                    }

                    /**
                     * @param scalar|object|null $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function show($value = null): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return 1;
                    }

                    /** @psalm-pure */
                    function caller(int $i): int {
                        $shower = new Shower();
                        $shown = new Shown($i);
                        return show() + show($i) + show(value: $i) + show(...["value" => $i]) + $shower->show($i)
                            + Shower::showStatic($i) + $shown->n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesWithTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $other
                     * @param scalar|object|null $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function unrelated($other, $value): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return $other === null ? 1 : 2;
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function own($value): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return 1;
                    }

                    /**
                     * @template T
                     * @param list<T> $values
                     * @psalm-capabilities (T is scalar|null ? pure : io)
                     */
                    function inside(array $values): int {
                        foreach ($values as $value) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                        return 1;
                    }

                    /** @template T */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public readonly mixed $t) {}

                        /**
                         * @param T $value
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public function show($value): int {
                            if (is_object($value)) {
                                echo "object";
                            }
                            return 1;
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param Box<mixed> $mixed
                     */
                    function caller(int $i, Box $mixed): int {
                        $box = new Box($i);
                        return unrelated($i, $i) + unrelated(new stdClass(), $i) + own($i) + inside([$i]) + $box->show($i)
                            + $mixed->show($i);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAVariadicParameter' => [
                'code' => '<?php
                    /**
                     * @param scalar|object|null ...$values
                     * @psalm-capabilities ($values is scalar|null ? pure : io)
                     */
                    function show(...$values): int {
                        foreach ($values as $value) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                        return 1;
                    }

                    final class Shower {
                        /** @psalm-capabilities ($values is scalar|null ? pure : io) */
                        public function show(mixed ...$values): int {
                            foreach ($values as $value) {
                                if (is_object($value)) {
                                    echo "object";
                                }
                            }
                            return 1;
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param list<int> $ints
                     */
                    function caller(array $ints): int {
                        $shower = new Shower();
                        return show() + show(1, "a") + show(...$ints) + $shower->show() + $shower->show(1, null);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnUnpackedNonEmptyList' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    /**
                     * @psalm-pure
                     * @param non-empty-list<int> $seeds
                     * @param array{seed: int} $named
                     */
                    function caller(array $seeds, array $named): int {
                        return makeId(...$seeds) + makeId(...$named);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnOverride' => [
                'code' => '<?php
                    abstract class Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function show(mixed $value = null): int;

                        /**
                         * @template T
                         * @param T $value
                         * @psalm-capabilities (T is null ? pure : io)
                         */
                        abstract public function showOwn($value): int;

                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function showNever(mixed $value): int;

                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function showLess(mixed $value): int;
                    }

                    final class EchoShower extends Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        #[Override]
                        public function show(mixed $value = null): int {
                            if ($value !== null) {
                                echo "value";
                            }
                            return 1;
                        }

                        /**
                         * @template T
                         * @param T $value
                         * @psalm-capabilities (T is null ? pure : io)
                         */
                        #[Override]
                        public function showOwn($value): int {
                            if ($value !== null) {
                                echo "value";
                            }
                            return 1;
                        }

                        /** @psalm-pure */
                        #[Override]
                        public function showNever(mixed $value): int {
                            return $value === null ? 1 : 2;
                        }

                        /** @psalm-capabilities ($value is scalar|null ? pure : io) */
                        #[Override]
                        public function showLess(mixed $value): int {
                            if (!is_scalar($value) && $value !== null) {
                                echo "value";
                            }
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOnAClassTemplateTheOverrideBinds' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Shower {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}

                        /** @psalm-capabilities (T is scalar ? read-props : read-props|io) */
                        abstract public function show(): int;
                    }

                    /** @extends Shower<stdClass> */
                    final class ObjectShower extends Shower {
                        /** @psalm-capabilities read-props|io */
                        #[Override]
                        public function show(): int {
                            echo $this->value::class;
                            return 1;
                        }
                    }

                    /**
                     * @template U
                     * @extends Shower<U>
                     */
                    final class AnyShower extends Shower {
                        /** @psalm-capabilities (U is scalar ? read-props : read-props|io) */
                        #[Override]
                        public function show(): int {
                            if (is_object($this->value)) {
                                echo $this->value::class;
                            }
                            return 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAClosure' => [
                'code' => '<?php
                    function caller(): int {
                        $show = /**
                            * @param scalar|object|null $value
                            * @return ($value is scalar|null ? int : positive-int)
                            * @psalm-capabilities ($value is scalar|null ? pure : io)
                            */
                            function ($value = null): int {
                                if (is_object($value)) {
                                    echo "object";
                                }
                                return 1;
                            };
                        return $show(1) + $show(new stdClass());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readersOfTheClassicDomClassesOnlyReadTheirObject' => [ // #10281
                'code' => '<?php
                    final class D {
                        public function __construct(
                            private DOMDocument $doc,
                            private DOMElement $el,
                            private DOMNodeList $list,
                            private DOMNamedNodeMap $map,
                            private DOMText $text,
                            private DOMAttr $attr,
                        ) {}

                        /** @psalm-capabilities read-props */
                        public function read(): string {
                            $found = $this->doc->getElementsByTagName("a");
                            $byId = $this->doc->getElementById("x");
                            $s = $this->el->getAttribute("x") . $found->length;
                            $s .= $this->el->hasAttribute("y") ? "y" : "n";
                            $s .= $this->el->getAttributeNS("ns", "x");
                            $s .= $this->el->hasChildNodes() ? "1" : "0";
                            $s .= $this->el->isSameNode($this->el) ? "1" : "0";
                            $s .= (string) $this->el->getNodePath() . $this->el->getLineNo();
                            $s .= (string) $this->el->lookupPrefix("ns");
                            $s .= count($this->list) . ($this->list->item(0)?->nodeName ?? "");
                            $s .= count($this->map) . ($this->map->getNamedItem("a")?->nodeName ?? "");
                            $s .= $this->text->isElementContentWhitespace() ? "1" : "0";
                            $s .= $this->attr->isId() ? "1" : "0";
                            $s .= $this->text->substringData(0, 1);
                            $s .= (string) $this->doc->saveXML() . (string) $this->doc->saveHTML();

                            return $s . ($byId?->nodeName ?? "") . $this->el->cloneNode(true)->nodeName;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantNullsafeOperator'],
                'php_version' => '8.0',
            ],
            'closureCallingAStaticMethodWithConditionalCapabilitiesTakesTheBranch' => [
                'code' => '<?php
                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param Closure[pure](): int $make
                     */
                    function call(Closure $make): int {
                        return $make();
                    }

                    /** @psalm-pure */
                    function caller(): int {
                        return call(static fn(): int => Ids::make(1));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableArrayOfMethodWritingItsObjectKeepsUnaffectedGetterOfThis' => [
                'code' => <<<'PHP'
                    <?php
                    final class Owner {
                        public ?string $name = null;
                        /** @psalm-external-mutation-free */
                        public function reset(): void { $this->name = null; }
                    }
                    final class Counter {
                        private ?int $count = null;
                        /** @psalm-mutation-free */
                        public function getCount(): ?int { return $this->count; }
                        public function f(Owner $owner): int {
                            if ($this->getCount() === null) {
                                return 0;
                            }
                            [$owner, 'reset']();
                            return $this->getCount();
                        }
                    }
                    PHP,
            ],
            'closureCallingMethodOfThisKeepsMemoizedGetterOfAnotherObject' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Counter {
                        private int $n = 0;
                        private function bump(): void { $this->n++; }
                        public function f(Owner $owner): Child {
                            $bump = function (): void { $this->bump(); };
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $bump();
                            return $owner->getChild();
                        }
                        public function g(Owner $owner): Child {
                            $bump = fn(): null => $this->bump();
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $bump();
                            return $owner->getChild();
                        }
                    }
                    PHP,
            ],
            'closureCallingNamedFunctionKeepsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    function increment(int $i): int { return $i + 1; }
                    function f(Owner $owner): Child {
                        $next = fn(): int => increment(1);
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $next();
                        return $owner->getChild();
                    }
                    PHP,
            ],
            'closureWritingLocalVariableByReferenceKeepsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    function clear(?Child &$c): void { $c = null; }
                    function f(Owner $owner): Child {
                        $c = function (): void {
                            $local = null;
                            clear($local);
                            $items = [null];
                            clear($items[0]);
                        };
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $c();
                        return $owner->getChild();
                    }
                    PHP,
            ],
            'closureWritingThisKeepsMemoizedGetterOfAnotherObject' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Counter {
                        private int $n = 0;
                        public function f(Owner $owner): Child {
                            $count = function (): void { $this->n++; };
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $count();
                            return $owner->getChild();
                        }
                    }
                    PHP,
            ],
            'pureClosureCallKeepsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    /** @param pure-Closure():void $f */
                    function f(Owner $owner, Closure $f): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $f();
                        return $owner->getChild();
                    }
                    PHP,
            ],
            'closureWritingCapturedReferenceKeepsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    function f(Owner $owner): Child {
                        $calls = 0;
                        $count = function () use (&$calls): void { $calls++; };
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $count();
                        return $owner->getChild();
                    }
                    PHP,
            ],
            'closureCallArgumentKeepsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    /** @param Closure(Child):void $use */
                    function f(Owner $owner, Closure $use): void {
                        if ($owner->getChild() === null) {
                            return;
                        }
                        $use($owner->getChild());
                    }
                    PHP,
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAnImmutableObjectHoldingNone' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Point {
                        public function __construct(public int $x) {}
                        public function getX(): int { return $this->x; }
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                        /** @return T */
                        public function get(): mixed { return $this->value; }
                    }
                    /**
                     * @param Box<int> $box
                     * @return list{1, 1}
                     */
                    function f(Baz $baz, Point $point, Box $box): array {
                        if ($point->getX() !== 1 || $box->get() !== 1) {
                            return [1, 1];
                        }
                        $baz->str = "baz";
                        return [$point->getX(), $box->get()];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAnImmutableInterfaceWhoseImplementorsHoldNone' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    interface HasX {
                        public function getX(): int;
                    }
                    /** @psalm-immutable */
                    final class Point implements HasX {
                        public function __construct(public int $x) {}
                        public function getX(): int { return $this->x; }
                    }
                    /** @return 1 */
                    function f(Baz $baz, HasX $point): int {
                        assert($point->getX() === 1);
                        $baz->str = "baz";
                        return $point->getX();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfATemplatedImmutableObjectHoldingNone' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Point {
                        public function __construct(public int $x) {}
                        public function getX(): int { return $this->x; }
                    }
                    /**
                     * @template T of Point
                     * @param T $point
                     * @return 1
                     */
                    function f(Baz $baz, Point $point): int {
                        if ($point->getX() !== 1) {
                            return 1;
                        }
                        $baz->str = "baz";
                        return $point->getX();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAnItemOfAVariableKeyedByAPropertyKeepsMemoizedResultOfAnImmutableObject' => [
                'code' => <<<'PHP'
                    <?php
                    final class Item {
                        public function __construct(public int $id) {}
                    }
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function getStr(): string { return $this->baz->str; }
                    }
                    /** @return "" */
                    function f(Foobar $foobar, Item $item): string {
                        $by_id = [];
                        if ($foobar->getStr() !== "") {
                            return "";
                        }
                        $by_id[$item->id] = $item;
                        unset($by_id[$item->id]);
                        return $foobar->getStr();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAnImmutableObjectHoldingABoxOfInts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    /** @psalm-immutable */
                    final class Wrap {
                        /** @param Box<int> $box */
                        public function __construct(public Box $box) {}
                        public function get(): int { return $this->box->value; }
                    }
                    /** @return 1 */
                    function f(Baz $baz, Wrap $wrap): int {
                        if ($wrap->get() !== 1) {
                            return 1;
                        }
                        $baz->str = "baz";
                        return $wrap->get();
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAGetterOfAnImmutableObjectHoldingOne' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Event {
                        public function __construct(private ?string $name, private Baz $baz) {}
                        public function getName(): ?string { return $this->name; }
                        public function getBaz(): Baz { return $this->baz; }
                    }
                    function useString(string $_s): void {}
                    function f(Baz $baz, Event $e): void {
                        if ($e->getName() === null) {
                            return;
                        }
                        $baz->str = "x";
                        useString($e->getName());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAnImmutableObjectHoldingADate' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        public int $n = 0;
                    }
                    /** @psalm-immutable */
                    final class Event {
                        public function __construct(private ?string $name, public DateTimeImmutable $at) {}
                        public function label(): ?string { return $this->name === null ? null : $this->name . "!"; }
                    }
                    function useString(string $_s): void {}
                    function f(Counter $c, Event $e): void {
                        if ($e->label() === null) {
                            return;
                        }
                        $c->n = 1;
                        useString($e->label());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAGetterOfANonFinalImmutableClass' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        public int $n = 0;
                    }
                    /** @psalm-immutable */
                    class Event {
                        public function __construct(public ?string $name, public Counter $counter) {}
                        public function getName(): ?string { return $this->name; }
                    }
                    function useString(string $_s): void {}
                    function f(Counter $c, Event $e): void {
                        if ($e->getName() === null) {
                            return;
                        }
                        $c->n = 1;
                        useString($e->getName());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'writeToAMutableObjectKeepsMemoizedResultsOfTwoGettersOfOneProperty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        public int $n = 0;
                    }
                    /** @psalm-immutable */
                    final class Event {
                        public function __construct(private ?string $name, private Counter $counter) {}
                        public function getName(): ?string { return $this->name; }
                        public function name(): ?string { return $this->name; }
                        public function getCounter(): Counter { return $this->counter; }
                    }
                    function useString(string $_s): void {}
                    function f(Counter $c, Event $e): void {
                        if ($e->getName() === null || $e->name() === null) {
                            return;
                        }
                        $c->n = 1;
                        useString($e->getName());
                        useString($e->name());
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectKeepsMemoizedResultOfAnImmutableObjectExtendingABoxOfInts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                        public function isSet(): bool { return $this->value !== null; }
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     * @extends Box<T>
                     */
                    class MidBox extends Box {}
                    /**
                     * @psalm-immutable
                     * @extends Box<int>
                     */
                    final class IntBox extends Box {}
                    /**
                     * @psalm-immutable
                     * @extends MidBox<int>
                     */
                    final class IntMidBox extends MidBox {}
                    /** @return list{true, true} */
                    function f(Baz $baz, IntBox $box, IntMidBox $mid): array {
                        if (!$box->isSet() || !$mid->isSet()) {
                            return [true, true];
                        }
                        $baz->str = "x";
                        return [$box->isSet(), $mid->isSet()];
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'decodingAWaitStatusIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function exitCode(int $status): int|false {
                        return pcntl_wifexited($status) ? pcntl_wexitstatus($status) : false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aSodiumKeyPairFromASeedIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function keyPair(string $seed): string {
                        return sodium_crypto_sign_seed_keypair($seed);
                    }',
            ],
            'parseStrIntoALocalVariableIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function parseQuery(string $query): array {
                        parse_str($query, $result);
                        return $result;
                    }',
            ],
            'mbParseStrIntoALocalVariableIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function parseQuery(string $query): array {
                        mb_parse_str($query, $result);
                        return $result;
                    }',
            ],
            'sodiumIncrementOfALocalVariableIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function nextNonce(string $nonce): string {
                        sodium_increment($nonce);
                        return $nonce;
                    }',
            ],
            'externalMutationFreeCalleesCostWriteRefsOnlyThroughTheirByReferenceArguments' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props|write-refs */
                        public function bump(): void {
                            $this->n++;
                        }

                        /** @psalm-capabilities read-props|write-this-props|write-refs */
                        public function __construct() {}
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props */
                    function caller(Box $b): void {
                        $b->bump();
                        new Box();
                    }',
            ],
            'staticMethodsAndFunctionsWithoutAThisDoNotWriteThatOfTheCaller' => [
                'code' => '<?php
                    final class Names {
                        /**
                         * @param list<string> $names
                         * @psalm-external-mutation-free
                         */
                        public static function join(array $names): string {
                            return implode(", ", $names);
                        }
                    }

                    /** @psalm-external-mutation-free */
                    abstract class Titles {
                        public static function title(string $name): string {
                            return ucfirst($name);
                        }
                    }

                    /** @psalm-external-mutation-free */
                    function shout(string $name): string {
                        return strtoupper($name);
                    }

                    /** @psalm-external-mutation-free */
                    function joinAll(string ...$names): string {
                        return implode(", ", $names);
                    }

                    final class Group {
                        /** @var list<string> */
                        public array $names = [];

                        /** @psalm-mutation-free */
                        public function describe(): string {
                            return Names::join($this->names);
                        }

                        /** @psalm-mutation-free */
                        public function describeFromAnInstance(Names $names): string {
                            return $names->join($this->names);
                        }

                        /** @psalm-mutation-free */
                        public function title(): string {
                            return Titles::title($this->names[0] ?? "");
                        }

                        /** @psalm-mutation-free */
                        public function shout(): string {
                            return shout($this->names[0] ?? "");
                        }

                        /** @psalm-mutation-free */
                        public function joinAll(): string {
                            return joinAll(...$this->names);
                        }

                        /** @psalm-mutation-free */
                        public function shoutByName(): string {
                            return call_user_func("shout", $this->names[0] ?? "");
                        }

                        /** @psalm-mutation-free */
                        public function shoutFromAVariable(): string {
                            $shout = "shout";
                            return $shout($this->names[0] ?? "");
                        }
                    }',
            ],
            'parentCallOfATraitMethodReturnsThisInEveryClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    class FirstBase {
                        /** @return $this */
                        public function f(): static {
                            return $this;
                        }
                    }

                    class SecondBase {
                        /** @return $this */
                        public function f(): static {
                            return $this;
                        }
                    }

                    class ThirdBase {
                        /** @return $this */
                        public function f(): static {
                            return $this;
                        }
                    }

                    trait ForwardsToParent {
                        /** @return $this */
                        public function f(): static {
                            return parent::f();
                        }
                    }

                    final class First extends FirstBase {
                        use ForwardsToParent;
                    }

                    final class Second extends SecondBase {
                        use ForwardsToParent;
                    }

                    final class Third extends ThirdBase {
                        use ForwardsToParent;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callOfATraitMethodReturnsThisWhateverItReturnsInAnotherClassUsingTheTrait' => [
                'code' => <<<'PHP'
                    <?php
                    final class Other {
                        /** @psalm-pure */
                        public function set(): int {
                            return 1;
                        }
                    }

                    /**
                     * @template R
                     * @param callable[read-props](): R $callback
                     * @return R
                     * @psalm-capabilities read-props
                     */
                    function call(callable $callback): mixed {
                        return $callback();
                    }

                    trait SetsWhatFReturns {
                        public int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function callF(): void {
                            $this->f()->set();
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function callFAsACallable(): void {
                            call($this->f(...))->set();
                        }
                    }

                    final class First {
                        use SetsWhatFReturns;

                        /** @psalm-pure */
                        public function f(): Other {
                            return new Other();
                        }
                    }

                    final class Second {
                        use SetsWhatFReturns;

                        /**
                         * @return $this
                         * @psalm-capabilities read-props
                         */
                        public function f(): static {
                            return $this;
                        }

                        /** @psalm-capabilities write-this-props */
                        public function set(): void {
                            $this->n = 1;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentSelfAndStaticCallsOfMethodReturningThisReturnThis' => [
                'code' => <<<'PHP'
                    <?php
                    class Base {
                        /** @return $this */
                        public function f(): static {
                            return $this;
                        }
                    }

                    final class Child extends Base {
                        #[Override]
                        public function f(): static {
                            return parent::f();
                        }

                        /** @return $this */
                        public function viaSelf(): static {
                            return self::f();
                        }

                        /** @return $this */
                        public function viaStatic(): static {
                            return static::f();
                        }

                        /** @return $this */
                        public function chained(): static {
                            return parent::f()->f();
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticReturnOfASubclassOfAPurityTemplatedClassIsTheCalledClass' => [
                'code' => '<?php
                    /**
                     * @psalm-purity-template P
                     * @psalm-purity-template D
                     */
                    abstract class Base {
                        final public static function create(): static {
                            return new static();
                        }

                        final protected function __construct() {}
                    }

                    /**
                     * @psalm-purity-template D
                     * @extends Base[impure, D]
                     */
                    class Block extends Base {
                        public function add(string $child): static {
                            return $this;
                        }
                    }

                    class Page extends Block {}

                    final class AdminPage extends Page {}

                    $page = AdminPage::create()->add("child");',
                'assertions' => [
                    '$page===' => 'AdminPage',
                ],
            ],
            'pureGeneratorWithoutReturn' => [
                'code' => '<?php
                    /**
                     * @return iterable<int, int>
                     * @psalm-pure
                     */
                    function gen() {
                        yield 1;
                    }

                    final class Provider {
                        /**
                         * @return Generator<int, int, mixed, void>
                         * @psalm-pure
                         */
                        public static function gen(): Generator {
                            yield 1;
                        }
                    }',
            ],
            'conditionalCapabilitiesTakeTheBranchTheArgumentsSelect' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function makeStatic(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Id {
                        public int $value;

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function __construct(?int $seed = null) {
                            $this->value = $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function caller(Ids $ids, int $seed): int {
                        $id = new Id($seed);
                        return makeId($seed) + $ids->make($seed) + Ids::makeStatic($seed) + $id->value;
                    }',
            ],
            'mongodbDriverCapabilities' => [
                'code' => '<?php
                    use MongoDB\BSON\ObjectId;
                    use MongoDB\Driver\Cursor;
                    use MongoDB\Driver\Monitoring\Subscriber;
                    use MongoDB\Driver\Server;

                    /** @psalm-pure */
                    function id(string $id): ObjectId {
                        return new ObjectId($id);
                    }

                    /** @psalm-capabilities read-globals|write-globals|io */
                    function newId(?string $id): ObjectId {
                        return new ObjectId($id);
                    }

                    /** @psalm-mutation-free */
                    function tags(Server $server): array {
                        return $server->getTags();
                    }

                    /** @psalm-capabilities write-props|io */
                    function documents(Cursor $cursor): array {
                        return $cursor->toArray();
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function subscribe(Subscriber $subscriber): void {
                        MongoDB\Driver\Monitoring\addSubscriber($subscriber);
                    }',
            ],
            'theLastErrorFunctionsOnlyReadGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function lastErrors(): string {
                        return preg_last_error() . preg_last_error_msg() . json_last_error() . json_last_error_msg();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'splContainersOnlyRequireWritingTheirOwnContents' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function useContainers(): int {
                        $queue = new SplQueue();
                        $queue->enqueue(1);
                        $queue->push(2);
                        $sum = 0;
                        foreach ($queue as $value) {
                            $sum += $value;
                        }
                        $sum += $queue->dequeue() + $queue->count();

                        $fixed = new SplFixedArray(1);
                        $fixed[0] = 3;
                        $sum += $fixed->getSize();

                        $heap = new SplMinHeap();
                        $heap->insert(4);
                        $sum += $heap->count();

                        $object = new ArrayObject([5]);
                        $object->append(6);
                        $object[] = 7;
                        $object->asort();
                        $sum += count($object);

                        $iterator = new ArrayIterator([8]);
                        $iterator[] = 9;
                        $iterator->offsetUnset(0);
                        return $sum + count($iterator);
                    }

                    /**
                     * @param SplQueue<int> $queue
                     * @param ArrayObject<int, int> $object
                     * @psalm-mutation-free
                     */
                    function readContainers(SplQueue $queue, ArrayObject $object): int {
                        return $queue->count() + (int) $queue->isEmpty() + $queue->top() + count($object) + $object[0];
                    }',
            ],
            'weakMapReadsAreMutationFreeAndWritesWriteTheMap' => [
                'code' => '<?php
                    /**
                     * @param WeakMap<stdClass, int> $map
                     * @psalm-mutation-free
                     */
                    function sumMap(WeakMap $map, stdClass $key): int {
                        $sum = count($map) + (isset($map[$key]) ? 1 : 0) + $map[$key];
                        foreach ($map as $value) {
                            $sum += $value;
                        }
                        return $sum;
                    }

                    /**
                     * @param WeakMap<stdClass, int> $map
                     * @psalm-capabilities read-props|write-props
                     */
                    function fillMap(WeakMap $map, stdClass $key): void {
                        $map[$key] = 1;
                        unset($map[new stdClass()]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'splObjectStorageWithVarStillRequiresWritingProps' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-props */
                    function useStorage(): int {
                        // new SplObjectStorage() infers its templates as never, so it needs a @var,
                        // which drops that the object is fresh until
                        // https://github.com/vimeo/psalm/pull/12178
                        /** @var SplObjectStorage<stdClass, int> */
                        $storage = new SplObjectStorage();
                        $key = new stdClass();
                        $storage->attach($key, 1);
                        $storage[$key] = 2;
                        return $storage[$key] + (int) $storage->contains($key);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'mutatingAnSplContainerForgetsWhatItsReadersReturned' => [
                'code' => '<?php
                    /** @param SplQueue<int> $queue */
                    function drainQueue(SplQueue $queue): void {
                        if ($queue->isEmpty()) {
                            return;
                        }
                        $queue->dequeue();
                        if ($queue->isEmpty()) {
                            echo "drained";
                        }
                    }

                    /** @param SplQueue<int> $queue */
                    function fillQueue(SplQueue $queue): void {
                        if ($queue->isEmpty()) {
                            $queue->enqueue(1);
                            if ($queue->isEmpty()) {
                                echo "still empty";
                            }
                        }
                    }

                    /** @param SplMinHeap<int> $heap */
                    function drainHeap(SplMinHeap $heap): void {
                        if ($heap->isEmpty()) {
                            return;
                        }
                        $heap->extract();
                        if ($heap->isEmpty()) {
                            echo "drained";
                        }
                    }

                    /** @param ArrayIterator<int, int> $iterator */
                    function walk(ArrayIterator $iterator): void {
                        if (!$iterator->valid()) {
                            return;
                        }
                        $iterator->next();
                        if (!$iterator->valid()) {
                            echo "done";
                        }
                    }

                    function drainFreshQueue(): void {
                        /** @var SplQueue<int> */
                        $queue = new SplQueue();
                        $queue->enqueue(1);
                        if ($queue->isEmpty()) {
                            return;
                        }
                        $queue->dequeue();
                        if ($queue->isEmpty()) {
                            echo "drained";
                        }
                    }',
            ],
            'iteratingACallersArrayObjectIsMutationFree' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<int, int> $object
                     * @psalm-mutation-free
                     */
                    function sum(ArrayObject $object): int {
                        $sum = 0;
                        foreach ($object as $value) {
                            $sum += $value;
                        }
                        return $sum;
                    }',
            ],
            'itemOfAnIntersectionWithArrayAccessPassedByReference' => [
                'code' => '<?php
                    interface Marker {}

                    /** @param Marker&ArrayAccess<int, int|null> $o */
                    function castFirst(Marker $o): bool {
                        return settype($o[0], "int");
                    }',
            ],
            'itemOfAFreshArrayObjectPassedByReferenceIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function sortFirst(): bool {
                        $object = new ArrayObject([[2, 1]]);
                        return sort($object[0]);
                    }',
            ],
            'splHeapsAndFixedArraysOnlyRequireWritingTheirOwnContents' => [
                'code' => '<?php
                    /**
                     * @extends SplHeap<int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class IntHeap extends SplHeap {
                        /** @psalm-mutation-free */
                        #[Override]
                        protected function compare($value1, $value2): int {
                            return $value1 <=> $value2;
                        }
                    }

                    /** @psalm-capabilities read-props|write-props */
                    function useHeaps(): int {
                        /** @var SplMinHeap<int> */
                        $min = new SplMinHeap();
                        $min->insert(1);
                        /** @var SplMaxHeap<int> */
                        $max = new SplMaxHeap();
                        $max->insert(2);
                        $heap = new IntHeap();
                        $heap->insert(3);
                        return $min->extract() + $max->extract() + $heap->extract();
                    }

                    /** @psalm-capabilities read-props|write-props */
                    function resizeFixedArray(): int {
                        /** @var SplFixedArray<int> */
                        $fixed = new SplFixedArray(1);
                        $fixed->setSize(2);
                        $fixed[1] = 1;
                        $sum = 0;
                        foreach ($fixed->getIterator() as $value) {
                            $sum += $value;
                        }
                        return $sum;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'splWrappingIteratorsRequireWhatTheirInnerIteratorsDo' => [
                'code' => '<?php
                    /**
                     * @param Iterator[pure]<int, string> $inner
                     * @param RecursiveIterator[pure]<int, string> $tree
                     * @psalm-capabilities read-props|write-props
                     */
                    function count_all(Iterator $inner, RecursiveIterator $tree): int {
                        $count = 0;
                        foreach (new CachingIterator($inner) as $_) {
                            $count++;
                        }
                        foreach (new RegexIterator($inner, "/a/") as $_) {
                            $count++;
                        }
                        foreach (new RecursiveIteratorIterator($tree) as $_) {
                            $count++;
                        }
                        foreach (new RecursiveTreeIterator($tree) as $_) {
                            $count++;
                        }
                        foreach (new ParentIterator($tree) as $_) {
                            $count++;
                        }
                        $count += iterator_count(new EmptyIterator());
                        /** @var AppendIterator[pure]<int, string, Iterator[pure]<int, string>> */
                        $append = new AppendIterator();
                        $append->append($inner);
                        foreach ($append as $_) {
                            $count++;
                        }
                        /** @var MultipleIterator[pure]<int, string> */
                        $multiple = new MultipleIterator();
                        $multiple->attachIterator($inner);
                        foreach ($multiple as $_) {
                            $count++;
                        }
                        $cache = new CachingIterator($inner, CachingIterator::FULL_CACHE);
                        foreach ($cache as $_) {}
                        $recursive = new RecursiveIteratorIterator($tree);
                        $recursive->setMaxDepth(2);
                        return $count + count($cache->getCache()) + $recursive->getDepth();
                    }',
            ],
            'splContainersSerializeTheirOwnState' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<int, int> $object
                     * @param SplObjectStorage<object, mixed> $storage
                     * @psalm-capabilities read-props|write-props
                     */
                    function copyContainers(ArrayObject $object, SplObjectStorage $storage): array {
                        $copy = new ArrayObject();
                        $copy->__unserialize($object->__serialize());
                        return $copy->__debugInfo() + $storage->__serialize();
                    }',
            ],
            'splFileInfoPathsAreMutationFree' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function describe(SplFileInfo $file): string {
                        return $file->getPath() . $file->getFilename() . $file->getExtension() . $file->getBasename(".txt");
                    }',
            ],
            'splFilesAndDirectoriesRequireIo' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-props|io */
                    function countLines(string $path): int {
                        $count = 0;
                        foreach (new SplFileObject($path) as $_) {
                            $count++;
                        }
                        foreach (new DirectoryIterator($path) as $entry) {
                            if (!$entry->isDot() && $entry->getMTime() > 0) {
                                $count++;
                            }
                        }
                        $temp = new SplTempFileObject();
                        $temp->fwrite("line");
                        return $count;
                    }',
            ],
            'temporaryFilesRequireIo' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function copyToTemporaryFile(string $path): bool {
                        $source = fopen($path, "r");
                        $temp = tmpfile();
                        if ($source === false || $temp === false) {
                            return false;
                        }

                        return stream_copy_to_stream($source, $temp) !== false && tempnam("/tmp", "x") !== false;
                    }',
            ],
            'splObserverBindingItsPurityIsMutationFree' => [
                'code' => '<?php
                    /** @implements SplObserver[pure] */
                    final class Observer implements SplObserver {
                        public int $updates = 0;

                        /** @psalm-mutation-free */
                        #[Override]
                        public function update(SplSubject $subject): void {}
                    }

                    /** @psalm-mutation-free */
                    function notify(Observer $observer, SplSubject $subject): bool {
                        $observer->update($subject);
                        return true;
                    }',
            ],
            'mutatingAFreshSplContainerIsMutationFree' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function useFreshContainers(): int {
                        $queue = new SplQueue();
                        $queue->enqueue(1);
                        $stack = new SplStack();
                        $stack->push(2);
                        $fixed = new SplFixedArray(1);
                        $fixed[0] = 3;
                        $fixed->setSize(2);
                        $heap = new SplMinHeap();
                        $heap->insert(4);
                        $priority_queue = new SplPriorityQueue();
                        $priority_queue->insert(5, 1);
                        $queue->dequeue();
                        $stack->pop();
                        $heap->extract();
                        return count($queue) + count($stack) + count($heap) + count($fixed) + count($priority_queue);
                    }',
            ],
            'serializeOfScalarsIsPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array<string, list<int|string>> $values
                     */
                    function encode(array $values): string {
                        return serialize($values);
                    }',
            ],
            'copyingAReferenceGivesAValue' => [
                'code' => '<?php
                    /**
                     * @param list<int> $values
                     * @psalm-pure
                     */
                    function anyChanged(array $values): bool {
                        $changed = false;
                        foreach ($values as &$value) {
                            $original = $value;
                            $changed = $changed || $original !== $value;
                        }
                        unset($value);
                        return $changed;
                    }',
            ],
            'igbinarySerializeOfScalarsIsPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array<string, int> $values
                     */
                    function encode(array $values): mixed {
                        return igbinary_serialize($values);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'phpredisCommandsRequireIo' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props|io */
                    function cached(Redis $redis, RedisCluster $cluster, string $key): array {
                        return [$redis->getEx($key, ["EX" => 5]), $cluster->get($key)];
                    }

                    /** @psalm-capabilities write-props|io */
                    function listen(Redis $redis): void {
                        $redis->subscribe(["news"], static function (Redis $redis, string $channel, string $message): void {
                            echo $message;
                        });
                    }',
            ],
            'mutatingAnObjectForgetsWhatItsMutationFreeMethodsReturned' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        private array $items = [1];

                        /** @psalm-mutation-free */
                        public function isEmpty(): bool {
                            return $this->items === [];
                        }

                        public function clear(): void {
                            $this->items = [];
                        }

                        public function reset(): void {
                            $this->clear();
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function pop(): void {
                            array_pop($this->items);
                        }
                    }

                    function clearBox(Box $box): void {
                        if ($box->isEmpty()) {
                            return;
                        }
                        $box->clear();
                        if ($box->isEmpty()) {
                            echo "cleared";
                        }
                    }

                    function popBox(Box $box): void {
                        if ($box->isEmpty()) {
                            return;
                        }
                        $box->pop();
                        if ($box->isEmpty()) {
                            echo "popped";
                        }
                    }

                    function resetBox(Box $box): void {
                        if ($box->isEmpty()) {
                            return;
                        }
                        $box->reset();
                        if ($box->isEmpty()) {
                            echo "reset";
                        }
                    }

                    function clearFreshBox(): void {
                        $box = new Box();
                        if ($box->isEmpty()) {
                            return;
                        }
                        $box->clear();
                        if ($box->isEmpty()) {
                            echo "cleared";
                        }
                    }',
            ],
            'writesToAnotherObjectKeepDirectGettersNarrowedLikeProperties' => [
                'code' => <<<'PHP'
                    <?php
                    final class Other {
                        private int $n = 0;
                        public function touch(): int { return ++$this->n; }
                    }
                    final class Owner {
                        public ?Other $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Other { return $this->child; }
                    }
                    function viaProperty(Owner $o, Other $x): void {
                        if ($o->child !== null) {
                            $x->touch();
                            $o->child->touch();
                        }
                    }
                    function viaGetter(Owner $o, Other $x): void {
                        if ($o->getChild() !== null) {
                            $x->touch();
                            $o->getChild()->touch();
                        }
                    }
                    final class Holder {
                        public function __construct(public Owner $owner) {}
                    }
                    function nestedOwner(Holder $h, Other $x): void {
                        if ($h->owner->getChild() !== null) {
                            $x->touch();
                            $h->owner->getChild()->touch();
                        }
                    }

                    class Entity {
                        protected ?Other $other = null;
                        private int $total = 0;
                        private ?string $label = null;
                        /** @psalm-mutation-free */
                        public function getOther(): ?Other { return $this->other; }
                        public function add(int $amount, ?string $label = null): void {
                            if ($amount < 0) {
                                throw new InvalidArgumentException('negative');
                            }
                            $this->total += $amount;
                            $this->label = $label ?? $this->label;
                        }
                    }
                    function guardedSetterOfNonFinalClasses(Entity $a, Entity $b): void {
                        if ($a->getOther() !== null) {
                            $b->add(1);
                            $a->getOther()->touch();
                        }
                    }

                    final class Tx {
                        /** @psalm-mutation-free */
                        public function getNumber(): int { return 1; }
                        /** @psalm-mutation-free */
                        public function getUuid(): string { return 'x'; }
                    }
                    final class Result {
                        private ?Tx $tx = null;
                        /** @psalm-mutation-free */
                        public function getTx(): ?Tx { return $this->tx; }
                    }
                    final class Response {
                        private int $number = 0;
                        private string $uuid = '';
                        public function setNumber(int $n): void { $this->number = $n; }
                        public function setUuid(string $u): void { $this->uuid = $u; }
                    }
                    function second(Result $result, Response $response): void {
                        if ($result->getTx() !== null) {
                            $response->setNumber($result->getTx()->getNumber());
                            $response->setUuid($result->getTx()->getUuid());
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callsWritingNothingKeepGetterResults' => [
                'code' => <<<'PHP'
                    <?php
                    final class Value {
                        /** @var mixed */
                        private $value;
                        /** @param mixed $value */
                        public function __construct($value) { $this->value = $value; }
                        /** @return mixed */
                        public function getValue() { return $this->value; }
                        public function noop(): void {}
                    }
                    final class Checker {
                        public function check(string $s): bool { return $s !== ''; }
                    }
                    final class Dumper {
                        private function canBe(string $s): bool { return $s !== ''; }
                        private function nothing(): void {}
                        private function ind(string $s): string { return $s; }

                        public function inCondition(Value $value): string {
                            if (is_string($value->getValue()) && $this->canBe($value->getValue())) {
                                return $this->ind($value->getValue());
                            }
                            return '';
                        }
                        public function inStatement(Value $value): string {
                            if (is_string($value->getValue())) {
                                $this->nothing();
                                return $this->ind($value->getValue());
                            }
                            return '';
                        }
                        public function onTheGetterReceiver(Value $value): string {
                            if (is_string($value->getValue())) {
                                $value->noop();
                                return $this->ind($value->getValue());
                            }
                            return '';
                        }
                        public function onAnotherReceiver(Value $value, Checker $checker): string {
                            if (is_string($value->getValue()) && $checker->check($value->getValue())) {
                                return $this->ind($value->getValue());
                            }
                            return '';
                        }
                    }
                    PHP,
            ],
            'stubWithAnEmptyBodyMayWriteItsReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    /** @param ArrayObject<int, int> $ao */
                    function resetFlags(ArrayObject $ao): void {
                        if ($ao->getFlags() === ArrayObject::ARRAY_AS_PROPS) {
                            $ao->setFlags(0);
                            if ($ao->getFlags() === 0) {
                                echo 'reset';
                            }
                        }
                    }
                    PHP,
            ],
            'mutatingAnotherObjectKeepsWhatPureClassMethodsReturned' => [
                'code' => '<?php
                    /** @psalm-pure */
                    final class PureResult {
                        public function getError(): ?string {
                            return null;
                        }
                    }

                    final class Box {
                        /** @var list<int> */
                        private array $items = [1];

                        public function clear(): void {
                            $this->items = [];
                        }
                    }

                    function errorAfterClear(PureResult $result, Box $box): string {
                        if ($result->getError() !== null) {
                            $box->clear();
                            return $result->getError();
                        }
                        return "";
                    }',
            ],
            'movingAWrappingIteratorForgetsWhatValidReturned' => [
                'code' => '<?php
                    /** @param Iterator[pure]<int, int> $inner */
                    function walk(Iterator $inner): void {
                        $iterator = new IteratorIterator($inner);
                        if (!$iterator->valid()) {
                            return;
                        }
                        $iterator->next();
                        if (!$iterator->valid()) {
                            echo "done";
                        }
                    }',
            ],
            'classImplementsOfAnObjectDoesNotAutoload' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function interfaces(object $object, string $class): array {
                        return [class_implements($object), class_parents($class, false)];
                    }',
            ],
            'debugZvalDumpOnlyRequiresIo' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function dump(int $value): void {
                        debug_zval_dump($value);
                    }',
            ],
            'debugBacktraceOnlyReadsGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function callers(): array {
                        return [debug_backtrace(), debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)];
                    }',
            ],
            'debugPrintBacktraceOnlyRequiresIoAndReadGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities io|read-globals */
                    function showCallers(): void {
                        debug_print_backtrace();
                    }',
            ],
            'currentScopeIntrospectionIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function locals(int $value): array {
                        return [get_defined_vars(), func_get_args()];
                    }

                    abstract class Model {
                        /** @psalm-pure */
                        public static function name(): string {
                            return get_called_class();
                        }
                    }',
            ],
            'highlightStringReturningTheMarkupIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function highlight(string $code): string {
                        return highlight_string($code, true);
                    }',
            ],
            'listingTheAutoloadersOnlyReadsGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function autoloaders(): array {
                        return spl_autoload_functions();
                    }',
            ],
            'splObjectStorageOnlyRequiresWritingItsOwnContents' => [
                'code' => '<?php
                    final class Node {
                        /** @var SplObjectStorage<Node, true> */
                        private SplObjectStorage $seen;

                        /** @psalm-capabilities read-props */
                        public function __construct() {
                            /** @var SplObjectStorage<Node, true> $seen */
                            $seen = new SplObjectStorage();
                            $seen[$this] = true;
                            $this->seen = $seen;
                        }

                        /** @psalm-capabilities read-props */
                        public function hasSeen(Node $node): bool {
                            return isset($this->seen[$node]) && $this->seen->contains($node) && count($this->seen) > 0;
                        }
                    }

                    /** @psalm-capabilities pure */
                    function useFreshStorage(stdClass $key): int {
                        /** @var SplObjectStorage<stdClass, int> */
                        $storage = new SplObjectStorage();
                        $storage->attach($key, 1);
                        $storage[$key] = $storage[$key] + 1;
                        /** @var SplObjectStorage<stdClass, int> */
                        $other = new SplObjectStorage();
                        $other->addAll($storage);
                        $other->detach($key);
                        unset($storage[$key]);
                        return count($storage) + count($other);
                    }

                    /**
                     * @param SplObjectStorage<stdClass, int> $storage
                     * @psalm-capabilities read-props|write-props
                     */
                    function addToStorage(SplObjectStorage $storage, stdClass $key): void {
                        $storage[$key] = 1;
                        $storage->attach(new stdClass(), 2);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'pdoStatementSubclassAcceptsImpureGetIterator' => [
                'code' => '<?php
                    /** @extends PDOStatement<array<string, mixed>> */
                    final class Statement extends PDOStatement {}',
                'assertions' => [],
                'ignored_issues' => [],
            ],
            'fillingAFreshSplObjectStorageWithoutATypeIsPure' => [
                'code' => '<?php
                    /** @psalm-capabilities pure */
                    function useFreshStorage(object $key): bool {
                        $storage = new SplObjectStorage();
                        $storage->offsetSet($key, "a");
                        $storage->offsetSet($key, $storage->offsetGet($key) . "a");
                        return $storage->offsetExists($key);
                    }',
            ],
            'mutatingAnSplObjectStorageForgetsWhatItsReadersReturned' => [
                'code' => '<?php
                    /**
                     * @param SplObjectStorage<stdClass, int> $storage
                     * @psalm-capabilities read-props|write-props|io
                     */
                    function attachOnce(SplObjectStorage $storage, stdClass $key): void {
                        if ($storage->contains($key)) {
                            return;
                        }
                        $storage->attach($key, 1);
                        if ($storage->contains($key)) {
                            echo "attached";
                        }
                    }

                    /** @psalm-capabilities io */
                    function detachFresh(stdClass $key): void {
                        /** @var SplObjectStorage<stdClass, int> */
                        $storage = new SplObjectStorage();
                        $storage[$key] = 1;
                        if (!isset($storage[$key])) {
                            return;
                        }
                        unset($storage[$key]);
                        if (!isset($storage[$key])) {
                            echo "detached";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'traversableWithPurityCombinesWithIterable' => [
                'code' => '<?php
                    /**
                     * @param Traversable[pure]<int, int> $b
                     * @param iterable<int, int> $a
                     */
                    function g(bool $c, iterable $a, Traversable $b): iterable {
                        $x = $c ? $b : $a;
                        return $x;
                    }',
                'assertions' => [],
            ],
            'mongoObjectIdReadsAreMutationFree' => [
                'code' => '<?php
                    use MongoDB\\BSON\\ObjectId;
                    use MongoDB\\BSON\\ObjectIdInterface;

                    /** @psalm-capabilities read-props */
                    function idString(ObjectId $id, ObjectIdInterface $other): string {
                        return (string) $id . $id->getTimestamp() . $other->__toString();
                    }',
            ],
            'voidFunctionWithPurityTemplateMayBePure' => [
                'code' => '<?php
                    /**
                     * @param list<int> $items
                     * @param Closure[_](int): void $callback
                     * @psalm-pure
                     */
                    function each(array $items, Closure $callback): void {
                        foreach ($items as $item) {
                            $callback($item);
                        }
                    }',
            ],
            'voidFunctionReturningAfterACallThatMayNotReturnMayBePure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return void|never
                     */
                    function stop(bool $b) {
                        if ($b) {
                            throw new Exception();
                        }
                    }

                    /** @psalm-pure */
                    function withBareReturn(bool $b): void {
                        stop($b);

                        return;
                    }',
            ],
            'explicitCapabilitiesOnOverriddenGetter' => [
                'code' => '<?php
                    interface HasItems {
                        /** @psalm-capabilities read-props|write-this-props */
                        public function items(): array;
                    }

                    abstract class Base implements HasItems {
                        protected array $items = [];

                        /** @psalm-capabilities read-props|write-this-props */
                        #[Override]
                        public function items(): array {
                            return $this->items;
                        }
                    }

                    final class Lazy extends Base {
                        /** @psalm-capabilities read-props|write-this-props */
                        #[Override]
                        public function items(): array {
                            $this->items = [1];
                            return parent::items();
                        }
                    }',
            ],
            'externalMutationFreeAttributeOnOverriddenGetter' => [
                'code' => '<?php
                    namespace Psalm {
                        #[\\Attribute(\\Attribute::TARGET_METHOD)]
                        final class ExternalMutationFree {}
                    }

                    namespace {
                        use Psalm\\ExternalMutationFree;

                        class Counter {
                            private int $count = 0;

                            #[ExternalMutationFree]
                            public function getCount(): int {
                                return $this->count;
                            }
                        }

                        final class FixedCounter extends Counter {
                            #[ExternalMutationFree]
                            #[Override]
                            public function getCount(): int {
                                return 1;
                            }
                        }

                        /** @psalm-capabilities read-props|write-props */
                        function countOf(Counter $counter): int {
                            return $counter->getCount();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'streamWrapperRegistrationRequiresGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals|write-globals */
                    function register(string $class): bool {
                        return stream_wrapper_register("app", $class)
                            && stream_register_wrapper("app2", $class);
                    }',
            ],
            'readGlobals' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-capabilities read-globals */
                    function rg(): int {
                        return S::$n;
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function wg(): int {
                        S::$n = 1;
                        return rg();
                    }',
            ],
            'writeCapabilitiesOnlyWrite' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    final class Obj {
                        public int $x = 0;

                        /** @psalm-capabilities write-this-props */
                        public function set(int $x): self {
                            $this->x = $x;
                            return $this;
                        }
                    }

                    /** @psalm-capabilities write-globals */
                    function wg(): void {
                        S::$n = 1;
                    }

                    /** @psalm-capabilities write-props */
                    function wp(Obj $o): void {
                        $o->x = 1;
                        $o->set(2);
                    }',
            ],
            'ioAllowsBuiltinsWithSideEffects' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function io(): int {
                        echo "x";
                        print "y";
                        return random_int(1, 6);
                    }',
            ],
            'timeAllowsReadingTheClock' => [
                'code' => '<?php
                    /** @psalm-capabilities time */
                    function now(): string {
                        return date("Y") . time() . (string) microtime(true) . (string) hrtime(true)
                            . (string) strtotime("+1 day") . (string) mktime(0, 0, 0) . getdate()["year"];
                    }

                    /** @psalm-capabilities time */
                    function resourceUsageCount(): int {
                        return count(getrusage());
                    }

                    /** @psalm-capabilities time */
                    function today(): DateTimeImmutable {
                        return date_create_immutable("today");
                    }

                    /** @psalm-capabilities io|time */
                    function printNow(): void {
                        echo now();
                    }

                    /**
                     * @param Closure[time](): int $clock
                     * @psalm-capabilities time
                     */
                    function read(Closure $clock): int {
                        return $clock();
                    }

                    /** @psalm-capabilities time */
                    function readTime(): int {
                        return read(fn(): int => time());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dateTimeConstructorsOnlyNeedTime' => [
                'code' => '<?php
                    /** @psalm-capabilities time */
                    function tomorrow(): DateTimeImmutable {
                        return new DateTimeImmutable("tomorrow");
                    }

                    /** @psalm-capabilities time */
                    function mutableNow(): DateTime {
                        return new DateTime();
                    }

                    final class MyDate extends DateTimeImmutable {}

                    /** @psalm-capabilities time */
                    function inherited(): MyDate {
                        return new MyDate();
                    }

                    final class MyDate2 extends DateTimeImmutable {
                        /** @psalm-capabilities time */
                        public function __construct() {
                            parent::__construct("now");
                        }
                    }

                    /** @psalm-capabilities time */
                    function nextDay(): DateTimeImmutable {
                        return (new DateTimeImmutable())->add(new DateInterval("P1D"));
                    }',
            ],
            'dateIntervalConstructorIsPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function interval(): DateInterval {
                        return new DateInterval("P1D");
                    }',
            ],
            'datesOfAGivenTimestampArePure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function year(int $ts): string {
                        return date("Y", $ts) . gmdate("Y", $ts) . idate("Y", $ts) . getdate($ts)["year"]
                            . count(localtime($ts)) . (string) strtotime("+1 day", $ts)
                            . (string) mktime(0, 0, 0, 1, 1, 2000) . (string) checkdate(1, 1, 2000);
                    }',
            ],
            'writePropsOnAnyObject' => [
                'code' => '<?php
                    final class Obj { public int $x = 0; }

                    /** @psalm-capabilities read-props|write-props */
                    function wp(Obj $o): int {
                        $o->x = 1;
                        return $o->x;
                    }

                    final class Self_ {
                        public int $x = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function wtp(): int {
                            $this->x = 1;
                            return $this->x;
                        }
                    }',
            ],
            'severalCapabilities' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-capabilities write-globals, io */
                    function both(): int {
                        echo "x";
                        S::$n = 1;
                        return 1;
                    }

                    /** @psalm-capabilities write-globals|io */
                    function pipes(): int {
                        return both();
                    }

                    /** @psalm-impure */
                    function everything(): int {
                        return both() + pipes();
                    }',
            ],
            'legacyPurityAnnotations' => [
                'code' => '<?php
                    final class Self_ {
                        public int $x = 0;

                        /** @psalm-external-mutation-free */
                        public function emf(): int {
                            $this->x = 1;
                            return $this->mf();
                        }

                        /** @psalm-mutation-free */
                        public function mf(): int {
                            return $this->x;
                        }
                    }',
            ],
            'capabilitiesOnClass' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    final class Logger {
                        public function log(string $s): int {
                            echo $s;
                            return 1;
                        }
                    }

                    /** @psalm-capabilities io */
                    function useLogger(Logger $l): int {
                        return $l->log("x");
                    }',
            ],
            'creatingAnImpureClosureIsNotAnEffect' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return Closure(): void
                     */
                    function factory(): Closure {
                        return function (): void {
                            echo "hi";
                        };
                    }',
            ],
            'closureTypeWithCapabilities' => [
                'code' => '<?php
                    /**
                     * @param Closure[io](): void $f
                     * @psalm-capabilities io
                     */
                    function run(Closure $f): int {
                        $f();
                        return 1;
                    }

                    /** @psalm-capabilities io */
                    function test(): int {
                        return run(function (): void { echo "x"; }) + run(function (): void {});
                    }',
            ],
            'closureTypeWithoutParamsAndCallable' => [
                'code' => '<?php
                    /**
                     * @param Closure[pure] $f
                     * @param callable[read-globals](): int $g
                     * @psalm-capabilities read-globals
                     */
                    function run(Closure $f, callable $g): int {
                        $f();
                        return $g();
                    }',
            ],
            'callableObjectTypeWithPurity' => [
                'code' => '<?php
                    /**
                     * @param object&callable[read-globals](): int $f
                     * @param object&pure-callable(int): int $g
                     * @psalm-capabilities read-globals
                     */
                    function run(object $f, object $g): int {
                        return $f() + $f->__invoke() + $g(1) + $g->__invoke(1);
                    }',
            ],
            'otherMethodOfACallableObjectIntersectionIsNotItsInvoke' => [
                'code' => '<?php
                    interface Sized {
                        /** @psalm-pure */
                        public function size(): int;
                    }

                    /**
                     * @psalm-pure
                     * @param Sized&callable(): string $c
                     */
                    function size(Sized $c): int {
                        $n = $c->size();
                        /** @psalm-check-type-exact $n = int */
                        return $n;
                    }',
            ],
            'throwingAnExceptionIsPure' => [
                'code' => '<?php
                    final class MyException extends Exception {}

                    /** @psalm-pure */
                    function fail(int $i): int {
                        if ($i > 9000) {
                            throw new MyException("too big");
                        }
                        if ($i > 900) {
                            throw new RuntimeException("big");
                        }
                        return $i;
                    }',
            ],
            'cloneWhoseCloneMethodOnlyWritesTheCopyIsFresh' => [
                'code' => '<?php
                    final class Counted {
                        public int $uses = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __clone() {
                            $this->uses = 0;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function use(): void {
                            $this->uses++;
                        }
                    }

                    /** @psalm-pure */
                    function copyCounted(Counted $counted): Counted {
                        $copy = clone $counted;
                        $copy->use();
                        $copy->uses = 1;
                        return $copy;
                    }',
            ],
            'pureClone' => [
                'code' => '<?php
                    final class Point {
                        public int $x = 0;

                        /** @psalm-external-mutation-free */
                        public function __clone() {
                            $this->x = 0;
                        }
                    }

                    /** @psalm-pure */
                    function copyPoint(Point $p): Point {
                        return clone $p;
                    }',
            ],
            'pureToStringInterpolation' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-pure */
                        public function __toString(): string {
                            return "x";
                        }
                    }

                    /** @psalm-pure */
                    function greet(Name $n): string {
                        return "hello $n" . (string) $n;
                    }',
            ],
            'implicitToStringOfThisOrAFreshObjectCostsNoWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function twice(): string {
                            return (string) $this . "$this" . $this . "!" . ("x" == $this ? "" : "");
                        }
                    }

                    /** @psalm-pure */
                    function fresh(): string {
                        return (string) new Counter() . (new Counter() . "!") . (new Counter() == "x" ? "" : "");
                    }',
            ],
            'castCostsAClosureWhatTheExplicitToStringCallCosts' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            return "x";
                        }
                    }

                    $cast = fn(Name $n): string => (string) $n;
                    $call = fn(Name $n): string => $n->__toString();',
                'assertions' => [
                    '$cast===' => 'Closure[write-props|read-globals|write-globals|write-refs|io|time](Name):string',
                    '$call===' => 'Closure[write-props|read-globals|write-globals|write-refs|io|time](Name):string',
                ],
            ],
            'comparisonInfersPurityInAnArrowFunction' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    $compare = fn(Name $n): bool => $n == "x";',
                'assertions' => [
                    '$compare===' => 'Closure[io](Name):bool',
                ],
            ],
            'implicitToStringFollowsTheConditionalCapabilitiesOfAClassTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}

                        /** @psalm-capabilities (T is int ? pure : io) */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /**
                     * @param Box<int> $box
                     * @psalm-pure
                     */
                    function render(Box $box): string {
                        return (string) $box . $box . "$box" . ($box == "x" ? "" : "");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'switchOnACallReturningThisCostsWhatTheComparisonCosts' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }

                        /** @psalm-capabilities read-props */
                        public function pick(int $i): static {
                            return $this;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function check(): bool {
                            switch ($this->pick(1)) {
                                case "x":
                                    return true;
                            }

                            return $this->pick(2) == "y";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'comparisonWithANonStringTemplateCallsNoToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /**
                     * @template T as int
                     * @param T $i
                     * @psalm-pure
                     */
                    function compare(Name $n, $i): bool {
                        return $n == $i || $n < $i || ($n <=> $i) === 0;
                    }',
            ],
            'comparisonWithAnObjectOfAnUnboundedTemplateCallsNoToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /**
                     * @template T
                     * @param T&Countable $c
                     * @psalm-pure
                     */
                    function compare(Name $n, $c): bool {
                        return $n == $c;
                    }',
            ],
            'noToStringInComparisonsWithoutAString' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /** @psalm-pure */
                    function compare(Name $n, Name $other): bool {
                        switch ($n) {
                            case 1:
                                return true;
                        }

                        return $n === "x"
                            || $n !== "x"
                            || $n == 1
                            || $n == null
                            || $n != null
                            || $n == $other
                            || ($n <=> 1) === 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['TypeDoesNotContainType', 'RedundantCondition'],
            ],
            'cachingIteratorToStringOfAPureIterator' => [
                'code' => '<?php
                    /**
                     * @param CachingIterator[pure]<int, int, Iterator[pure]<int, int>> $it
                     * @psalm-pure
                     */
                    function render(CachingIterator $it): string {
                        return (string) $it;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'noToStringInStrictOrNonStringSearch' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<string> $names
                     * @param array<int> $ids
                     * @param list<Name> $known
                     * @return list<array-key>
                     */
                    function find(Name $name, array $names, array $ids, array $known, string $s): array {
                        return in_array($name, $known, true) || in_array($name, $ids, false) || in_array($s, ["name"], false)
                            ? array_keys($names, $name, true)
                            : [];
                    }',
            ],
            'noToStringInLooseSearchAmongClassStringMaps' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    class Foo {}

                    /**
                     * @psalm-pure
                     * @param list<class-string-map<T of Foo, T>> $maps
                     */
                    function has(Name $name, array $maps): bool {
                        return in_array($name, $maps, false);
                    }',
            ],
            'noToStringInLooseSearchAmongConditionalNonStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @template T of bool
                     * @param T $flag
                     * @param list<(T is true ? int : float)> $values
                     */
                    function has(Name $name, bool $flag, array $values): bool {
                        return in_array($name, $values, false);
                    }',
            ],
            'noToStringOfValuesNotComparedAsStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     * @param list<string> $strings
                     * @param list<Name|string> $names_or_strings
                     * @param list<Name|int> $names_or_ints
                     * @param non-empty-list<Name> $some_names
                     */
                    function f(
                        array $names,
                        array $strings,
                        array $names_or_strings,
                        array $names_or_ints,
                        array $some_names,
                        string $s
                    ): bool {
                        $sorted = $names;
                        sort($sorted);
                        rsort($sorted, SORT_NUMERIC);

                        return array_unique($names, SORT_REGULAR) !== []
                            && array_unique($names, SORT_NUMERIC) !== []
                            && in_array($s, $names_or_strings, true)
                            && in_array(1, $names_or_ints, false)
                            && implode(",", $strings) !== ""
                            && array_diff_key($names, ["a"]) !== []
                            && max($some_names) !== min($some_names[0], $some_names[0]);
                    }',
            ],
            'noToStringInArrayMultisortWithAnOrderChosenAtRuntime' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names, bool $desc): array {
                        $order = $desc ? SORT_DESC : SORT_ASC;
                        array_multisort($names, $order);

                        return $names;
                    }',
            ],
            'noToStringOfValuesArrayMultisortAndStrtrDoNotCompareAsStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     * @param list<int> $ints
                     * @param array{string, list<int>} $args
                     */
                    function f(array $names, array $ints, array $args, string $s): string {
                        array_multisort($names, SORT_DESC, SORT_NUMERIC);
                        array_multisort($ints, SORT_STRING, $names);

                        return strtr($s, "a", "b") . implode(...$args);
                    }',
            ],
            'noToStringOfCallbackInArrayDiffUassoc' => [
                'code' => '<?php
                    final class Comparer {
                        public function __toString(): string { return "comparer"; }

                        /** @psalm-pure */
                        public function compare(int|string $a, int|string $b): int {
                            return 0;
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param array<string> $strings
                     */
                    function f(array $strings, Comparer $comparer): array {
                        return array_diff_uassoc($strings, ["a"], [$comparer, "compare"]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pureToStringInStringConversionsOfValues' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-pure */
                        public function __toString(): string {
                            return "name";
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(Name $name, array $names, string $s): bool {
                        return strval($name) !== ""
                            && implode(",", $names) !== ""
                            && array_diff($names, ["a"]) !== []
                            && array_unique($names) !== []
                            && in_array($s, $names, false);
                    }',
            ],
            'pureToStringInEchoPrintAndStringArguments' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-pure */
                        public function __toString(): string {
                            return "name";
                        }
                    }

                    /** @psalm-capabilities io */
                    function show(Name $name, Name|int $maybe): void {
                        echo $name, $maybe;
                        print $name;
                        echo strlen($name), sprintf("%s", $name), in_array($name, ["name"], false) ? "y" : "n";
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImplicitToStringCast'],
                'php_version' => '8.0',
            ],
            'pureInvoke' => [
                'code' => '<?php
                    final class Inc {
                        /** @psalm-pure */
                        public function __invoke(int $i): int {
                            return $i + 1;
                        }
                    }

                    /** @psalm-pure */
                    function inc(Inc $inc): int {
                        return $inc(1);
                    }',
            ],
            'literalCallableStringOfPureFunction' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function len(): int {
                        $f = "strlen";
                        return $f("x") + call_user_func("strlen", "y");
                    }',
            ],
            'defaultValueWithPureConstructor' => [
                'code' => '<?php
                    final class Options {
                        /** @psalm-external-mutation-free */
                        public function __construct(public int $n = 1) {}
                    }

                    /** @psalm-mutation-free */
                    function withDefault(Options $o = new Options()): int {
                        return $o->n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'globalStateMayBeReadAndFreshObjectsMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-props|read-globals|write-props */
                    function f(): int {
                        $b = Box::$g;
                        $fresh = new Box();
                        $fresh->x = 1;
                        return $b !== null ? $b->x + $fresh->x : 0;
                    }

                    /** @psalm-capabilities write-props|read-globals|write-globals */
                    function g(): void {
                        $b = Box::$g;
                        if ($b !== null) {
                            $b->x = 1;
                        }
                    }',
            ],
            'methodOfATraitMayWriteAFreshObjectWhateverAnotherClassReturns' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static ?Box $shared = null;
                    }

                    trait Bumps {
                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function bump(): void {
                            $box = $this->box();
                            $box->n = 1;
                        }
                    }

                    /** @psalm-suppress ImpurePropertyAssignment */
                    final class FromGlobal {
                        use Bumps;

                        /** @psalm-capabilities read-globals */
                        private function box(): Box { return Box::$shared ?? new Box(); }
                    }

                    final class Fresh {
                        use Bumps;

                        /** @psalm-pure */
                        private function box(): Box { return new Box(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureCallInATraitMayReturnAFreshObjectWhateverAnotherClassCalls' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static ?Box $shared = null;
                    }

                    trait Bumps {
                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function bump(): void {
                            $make = $this->maker();
                            $box = $make();
                            $box->n = 1;
                        }
                    }

                    /** @psalm-suppress ImpurePropertyAssignment */
                    final class FromGlobal {
                        use Bumps;

                        /**
                         * @return Closure[read-globals](): Box
                         * @psalm-pure
                         */
                        private function maker(): Closure { return static fn(): Box => Box::$shared ?? new Box(); }
                    }

                    final class Fresh {
                        use Bumps;

                        /**
                         * @return pure-Closure(): Box
                         * @psalm-pure
                         */
                        private function maker(): Closure { return static fn(): Box => new Box(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'invokedObjectInATraitMayReturnAFreshObjectWhateverAnotherClassInvokes' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static ?Box $shared = null;
                    }

                    final class GlobalMaker {
                        /** @psalm-capabilities read-globals */
                        public function __invoke(): Box { return Box::$shared ?? new Box(); }
                    }

                    final class FreshMaker {
                        /** @psalm-pure */
                        public function __invoke(): Box { return new Box(); }
                    }

                    trait Bumps {
                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function bump(): void {
                            $make = $this->maker();
                            $box = $make();
                            $box->n = 1;
                        }
                    }

                    /** @psalm-suppress ImpurePropertyAssignment */
                    final class FromGlobal {
                        use Bumps;

                        /** @psalm-pure */
                        private function maker(): GlobalMaker { return new GlobalMaker(); }
                    }

                    final class Fresh {
                        use Bumps;

                        /** @psalm-pure */
                        private function maker(): FreshMaker { return new FreshMaker(); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticCallInATraitMayReturnAFreshObjectWhateverAnotherClassCalls' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static ?Box $shared = null;
                    }

                    final class GlobalMaker {
                        /** @psalm-capabilities read-globals */
                        public static function make(): Box { return Box::$shared ?? new Box(); }
                    }

                    final class FreshMaker {
                        /** @psalm-pure */
                        public static function make(): Box { return new Box(); }
                    }

                    trait Bumps {
                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function bump(): void {
                            $maker = $this->maker();
                            $box = $maker::make();
                            $box->n = 1;
                        }
                    }

                    /** @psalm-suppress ImpurePropertyAssignment */
                    final class FromGlobal {
                        use Bumps;

                        /**
                         * @return class-string<GlobalMaker>
                         * @psalm-pure
                         */
                        private function maker(): string { return GlobalMaker::class; }
                    }

                    final class Fresh {
                        use Bumps;

                        /**
                         * @return class-string<FreshMaker>
                         * @psalm-pure
                         */
                        private function maker(): string { return FreshMaker::class; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'newInATraitMayCreateAFreshObjectWhateverAnotherClassCreates' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static ?Box $shared = null;
                    }

                    final class GlobalHolder {
                        public Box $box;

                        /** @psalm-capabilities read-globals|write-this-props */
                        public function __construct() { $this->box = Box::$shared ?? new Box(); }
                    }

                    final class FreshHolder {
                        public Box $box;

                        /** @psalm-pure */
                        public function __construct() { $this->box = new Box(); }
                    }

                    trait Bumps {
                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function bump(): void {
                            $holder = $this->maker();
                            $box = (new $holder())->box;
                            $box->n = 1;
                        }
                    }

                    /** @psalm-suppress ImpurePropertyAssignment */
                    final class FromGlobal {
                        use Bumps;

                        /**
                         * @return class-string<GlobalHolder>
                         * @psalm-pure
                         */
                        private function maker(): string { return GlobalHolder::class; }
                    }

                    final class Fresh {
                        use Bumps;

                        /**
                         * @return class-string<FreshHolder>
                         * @psalm-pure
                         */
                        private function maker(): string { return FreshHolder::class; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'aFreshStdClassMayBeWritten' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function make(): stdClass {
                        $o = new stdClass();
                        $o->a = 1;
                        $alias = $o;
                        $alias->b = 2;
                        $o->inner = new stdClass();
                        $o->inner->c = 3;
                        return $o;
                    }',
            ],
            'freshObjectsMayBeWrittenOutsideOfClasses' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                        /** @var list<int> */
                        public array $items = [];
                        /** @var array<string, int> */
                        public array $map = [];
                        public ?int $last = null;
                    }

                    /** @psalm-pure */
                    function make(): Box {
                        $b = new Box();
                        $b->n = 5;
                        $b->n += 1;
                        $b->items[] = 5;
                        $b->map["a"] = 5;
                        unset($b->map["a"]);
                        $b->last = 5;
                        unset($b->last);
                        return $b;
                    }

                    /**
                     * @psalm-pure
                     * @return Closure(): Box
                     */
                    function maker(): Closure {
                        return /** @psalm-pure */ static function (): Box {
                            $b = new Box();
                            $b->n = 5;
                            $b->items[] = 5;
                            return $b;
                        };
                    }',
            ],
            'closureMayWriteTheObjectsItCreates' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                        /** @var list<int> */
                        public array $items = [];

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Box {
                        $f = static function (): Box {
                            $b = new Box();
                            $b->n = 5;
                            $b->n += 1;
                            $b->items[] = 5;
                            $b->setN(6);
                            return $b;
                        };
                        return $f();
                    }

                    /** @psalm-pure */
                    function makeAnnotated(): Box {
                        $f = /** @psalm-pure */ static function (): Box {
                            $b = new Box();
                            $b->n = 5;
                            return $b;
                        };
                        return $f();
                    }',
            ],
            'callingAClosureWritingThisForgetsItsProperties' => [
                'code' => '<?php
                    final class Holder {
                        public int $limit = 10;
                    }

                    final class Strategy {
                        private int $limit = 10;

                        public function run(int $n, Holder $holder): void {
                            $decrement = function (int $by): void {
                                $this->limit -= $by;
                            };

                            if ($this->limit <= 0 || $holder->limit <= 0) {
                                return;
                            }

                            $decrement($n);

                            $limit = $this->limit;
                            /** @psalm-check-type-exact $limit = int */;
                            $holderLimit = $holder->limit;
                            /** @psalm-check-type-exact $holderLimit = int<1, max> */;
                        }

                        public function runAtOnce(int $n): void {
                            if ($this->limit <= 0) {
                                return;
                            }

                            (function (int $by): void {
                                $this->limit -= $by;
                            })($n);

                            $limit = $this->limit;
                            /** @psalm-check-type-exact $limit = int */;
                        }
                    }',
            ],
            'callingAClosureWritingThisForgetsWhatIsKeyedByItsProperties' => [
                'code' => '<?php
                    final class Holder {
                        public int $pos = 0;
                    }

                    final class Cursor {
                        private int $pos = 0;

                        /** @param array<int, string|null> $items */
                        public function current(array $items, Holder $holder): void {
                            if ($items[$this->pos] === null || $items[$holder->pos] === null) {
                                return;
                            }

                            $advance = function (): void {
                                $this->pos++;
                            };
                            $advance();

                            $item = $items[$this->pos];
                            /** @psalm-check-type-exact $item = null|string */;
                            $kept = $items[$holder->pos];
                            /** @psalm-check-type-exact $kept = string */;
                        }

                        /** @param array<int, string|null> $items */
                        public function currentAfterACallback(array $items): void {
                            if ($items[$this->pos] === null) {
                                return;
                            }

                            call_user_func(function (): void {
                                $this->pos++;
                            });

                            $item = $items[$this->pos];
                            /** @psalm-check-type-exact $item = null|string */;
                        }

                        /** @param array<int, string|null> $items */
                        public function currentInAClause(array $items, ?string $s): void {
                            $advance = function (): void {
                                $this->pos++;
                            };

                            if ($items[$this->pos] !== null || $s !== null) {
                                $advance();

                                if ($s === null) {
                                    $item = $items[$this->pos];
                                    /** @psalm-check-type-exact $item = null|string */;
                                }
                            }
                        }
                    }',
            ],
            'callingAClosureWritingThisKeepsAnOffsetWhoseQuotedKeyNamesItsProperty' => [
                'code' => '<?php
                    final class Cursor {
                        private int $pos = 0;

                        /** @param ArrayAccess<string, string|null> $items */
                        public function current(ArrayAccess $items): void {
                            if (!is_string($items[\'$this->pos\'])) {
                                return;
                            }

                            $advance = function (): void {
                                $this->pos++;
                            };
                            $advance();

                            $item = $items[\'$this->pos\'];
                            /** @psalm-check-type-exact $item = string */;
                        }
                    }',
            ],
            'callingAStaticClosureWritingByRefCapturesKeepsThisProperties' => [
                'code' => '<?php
                    final class Writer {
                        /** @var resource|null */
                        private $lock = null;

                        /** @param resource $lock */
                        public function run($lock): int {
                            $this->lock = $lock;
                            $total = 0;

                            $add = static function (int $n) use (&$total): void {
                                $total += $n;
                            };
                            $append = static function (int $n) use ($add): void {
                                $add($n);
                            };

                            $add(1);
                            $append(2);

                            $lock = $this->lock;
                            /** @psalm-check-type-exact $lock = resource */;

                            return $total;
                        }
                    }',
            ],
            'callingAClosureReadingThisKeepsItsProperties' => [
                'code' => '<?php
                    final class Strategy {
                        private int $limit = 10;

                        public function run(): void {
                            $read = function (): int {
                                return $this->limit;
                            };

                            if ($this->limit <= 0) {
                                return;
                            }

                            $read();

                            $limit = $this->limit;
                            /** @psalm-check-type-exact $limit = int<1, max> */;
                        }
                    }',
            ],
            'closureMayWriteTheObjectsItCapturedFromTheScopeCreatingThem' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function counter(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props|write-this-props */ static function () use ($b): int {
                            $b->n += 1;
                            return $b->setN($b->n);
                        };
                    }

                    /** @psalm-pure */
                    function arrowCounter(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props|write-this-props */ static fn(): int
                            => $b->setN($b->n + 1);
                    }

                    /** @psalm-pure */
                    function byReference(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props|write-this-props */ static function () use (&$b): int {
                            $b->n = 5;
                            return $b->setN(6);
                        };
                    }

                    /** @psalm-pure */
                    function inAnArray(): Closure {
                        $boxes = [new Box()];
                        return /** @psalm-capabilities read-props|write-this-props */ static function () use ($boxes): int {
                            $boxes[0]->n = 1;
                            $box = $boxes[0];
                            $box->n = 2;
                            return $boxes[0]->setN(5);
                        };
                    }

                    /** @psalm-pure */
                    function nested(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props|write-this-props */ static function () use ($b): Closure {
                            return /** @psalm-capabilities read-props|write-this-props */ static function () use ($b): int {
                                return $b->setN(5);
                            };
                        };
                    }

                    /** @psalm-pure */
                    function countTwice(): int {
                        $b = new Box();
                        $f = static function () use ($b): int {
                            $b->n = $b->n + 1;
                            return $b->n;
                        };
                        $f();
                        return $f();
                    }',
            ],
            'closureMayWriteANarrowedObjectItCapturedFromTheScopeCreatingIt' => [
                'code' => '<?php
                    class Box {
                        public int $n = 0;
                    }

                    final class BigBox extends Box {}

                    /** @psalm-pure */
                    function f(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities write-this-props */ static function () use ($b): void {
                            if ($b instanceof BigBox) {
                                $b->n = 1;
                            }
                        };
                    }',
            ],
            'classMayWriteItsOwnAndFreshInstances' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        /**
                         * @var list<int>
                         * @psalm-allow-private-mutation
                         */
                        public array $items = [];
                        public function add(): void {
                            $this->items[] = 5;
                        }
                        public static function make(): self {
                            $box = new self();
                            $box->items[] = 5;
                            return $box;
                        }
                    }',
            ],
            'builtinFirstClassCallableCarriesItsCapabilities' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals|write-globals */
                    function roll(): int {
                        $r = mt_rand(...);
                        return $r();
                    }

                    /** @psalm-pure */
                    function len(string $s): int {
                        $f = strlen(...);
                        return $f($s);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'dynamicNewOfPureConstructor' => [
                'code' => '<?php
                    final class Pure {
                        /** @psalm-pure */
                        public function __construct() {}
                    }

                    /**
                     * @psalm-pure
                     * @param class-string<Pure> $c
                     */
                    function make(string $c): Pure {
                        return new $c();
                    }',
            ],
            'dynamicNewOfAFinalClassAssigningItsPropertiesIsPure' => [
                'code' => '<?php
                    final class Point {
                        public function __construct(public int $x) {}
                    }

                    /**
                     * @psalm-pure
                     * @param class-string<Point> $c
                     */
                    function make(string $c): Point {
                        return new $c(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'newOfAnObjectOrOneOfSeveralClassesWithPureConstructors' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-pure */
                        public function __construct() {}
                    }
                    final class B {}

                    /** @psalm-pure */
                    function ofObject(A $a): A {
                        return new $a();
                    }

                    /**
                     * @psalm-pure
                     * @param A::class|B::class $c
                     */
                    function ofEither(string $c): object {
                        return new $c();
                    }',
            ],
            'throwingExceptionWithPureConstructor' => [
                'code' => '<?php
                    final class MyException extends Exception {
                        /** @psalm-external-mutation-free */
                        public function __construct(int $code) {
                            parent::__construct("failed", $code);
                        }
                    }

                    /** @psalm-pure */
                    function fail(int $i): int {
                        if ($i > 9000) {
                            throw new MyException($i);
                        }
                        return $i;
                    }',
            ],
            'writeCachesInAClosureTypeAndBesideAnAlias' => [
                'code' => '<?php
                    /** @psalm-type Storage = write-props|write-caches */
                    final class Repo {
                        /** @psalm-capabilities write-caches, Storage */
                        public function save(): void {}

                        /**
                         * @psalm-capabilities write-caches
                         * @param Closure[write-caches](): int $f
                         */
                        public function call(Closure $f): int {
                            return $f();
                        }
                    }',
            ],
            'capabilitiesAlias' => [
                'code' => '<?php
                    /** @psalm-type Storage = write-props|io */
                    final class Repo {
                        /** @psalm-capabilities Storage */
                        public function save(): void {
                            echo "saved";
                        }
                    }

                    /** @psalm-import-type Storage from Repo */
                    final class Service {
                        /** @psalm-capabilities Storage */
                        public function run(Repo $r): void {
                            $r->save();
                        }

                        /** @psalm-capabilities Storage, read-globals */
                        public function runAndRead(Repo $r): int {
                            $r->save();
                            return Counter::$n;
                        }

                        /**
                         * @psalm-capabilities Storage
                         * @param Closure[Storage](): void $f
                         */
                        public function call(Closure $f): void {
                            $f();
                        }
                    }

                    final class Counter {
                        public static int $n = 0;
                    }',
            ],
            'issetAndUnsetOnArrayAccessCallTheirOwnMethods' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @var array<int, int> */
                        private array $a = [];
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return isset($this->a[$o]); }
                        public function offsetGet($o): int { echo "get"; return $this->a[$o]; }
                        public function offsetSet($o, $v): void { echo "set"; }
                        /** @psalm-external-mutation-free */
                        public function offsetUnset($o): void { unset($this->a[$o]); }
                    }

                    /** @psalm-mutation-free */
                    function has(Vec $v): bool {
                        return isset($v[0]);
                    }

                    /** @psalm-capabilities write-props */
                    function drop(): Vec {
                        $v = new Vec();
                        unset($v[0]);
                        return $v;
                    }',
            ],
            'unsettingAVariableOnlyDropsItsLocalBinding' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @psalm-pure
                     */
                    function parameter(array &$a): int {
                        unset($a);
                        return 1;
                    }

                    /** @psalm-capabilities read-globals */
                    function globalVariable(): int {
                        global $config;
                        unset($config);
                        return 1;
                    }',
            ],
            'unsettingAnElementOfALocalVariableIsPure' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @return array<string, array<string, int>>
                     * @psalm-pure
                     */
                    function remove(array $a): array {
                        unset($a["k"]["l"], $a["m"]);
                        foreach ($a as &$item) {
                            unset($item["n"]);
                        }
                        unset($item);

                        return $a;
                    }',
            ],
            'writingThroughAReferenceToAnItemOfALocalArrayIsPure' => [
                'code' => '<?php
                    /**
                     * @param array{x: array<string, int>, y: array<string, int>} $a
                     * @psalm-pure
                     */
                    function write(array $a): int {
                        foreach ($a as &$item) {
                            $item["n"] = 1;
                            $item = ["m" => 2];
                            $item["n"] = 1;
                        }
                        unset($item);
                        $alias = &$a["x"];
                        $alias["n"] = 1;
                        unset($alias["m"]);
                        return count($a["x"]);
                    }',
            ],
            'writingAStaticPropertyTwiceThroughAnAliasOnlyWritesGlobals' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, int> */
                        private static array $items = [];

                        /** @psalm-capabilities read-globals|write-globals */
                        public static function f(): void {
                            $alias = &self::$items;
                            $alias = [];
                            $alias["n"] = 1;
                        }
                    }',
            ],
            'writingAnotherItemOfALocalArrayWithAnItemBoundToAByRefParameterIsPure' => [
                'code' => '<?php
                    /**
                     * @param array<string, int> $a
                     * @psalm-capabilities read-props
                     */
                    function write(array &$a): int {
                        $local = ["y" => ["n" => 0]];
                        $local["x"] = &$a;
                        $alias = &$local["y"];
                        $alias["n"] = 1;
                        return 1;
                    }',
            ],
            'unsettingAnElementOfNullWritesNothing' => [
                'code' => '<?php
                    /**
                     * @param array<string, int>|null $a
                     * @psalm-pure
                     */
                    function remove(?array &$a): int {
                        if ($a === null) {
                            unset($a["k"]);
                        }
                        return 1;
                    }',
            ],
            'unsettingAnElementOfAStaticPropertyWithWriteGlobals' => [
                'code' => '<?php
                    final class Cache {
                        /** @var array<string, int> */
                        private static array $items = [];

                        /** @psalm-capabilities read-globals|write-globals */
                        public static function forget(string $key): int {
                            unset(self::$items[$key]);
                            return 1;
                        }
                    }',
            ],
            'unsettingAnOffsetOfAnObjectDoesNotWriteTheStaticPropertyHoldingIt' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Items implements ArrayAccess {
                        /** @psalm-pure */
                        public function offsetExists($offset): bool { return true; }
                        /** @psalm-pure */
                        public function offsetGet($offset): int { return 1; }
                        /** @psalm-capabilities write-this-props */
                        public function offsetSet($offset, $value): void {}
                        /** @psalm-capabilities io */
                        public function offsetUnset($offset): void {}
                    }
                    final class Cache {
                        public static ?Items $items = null;

                        /** @psalm-capabilities read-globals|io */
                        public static function forget(string $key): int {
                            unset(self::$items[$key]);
                            return 1;
                        }
                    }',
            ],
            'unsettingAnOffsetOfAnObjectDoesNotWriteTheVariableHoldingIt' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-pure */
                        public function offsetExists($o): bool { return true; }
                        /** @psalm-pure */
                        public function offsetGet($o): int { return 1; }
                        /** @psalm-capabilities write-this-props */
                        public function offsetSet($o, $v): void {}
                        /** @psalm-capabilities write-this-props */
                        public function offsetUnset($o): void {}
                    }

                    /**
                     * @param array<string, Vec> $all
                     * @psalm-capabilities write-props
                     */
                    function drop(Vec &$v, ?Vec &$nullable, array &$all): int {
                        unset($v[0], $nullable[0]);
                        if (isset($all["k"])) {
                            unset($all["k"][0]);
                        }
                        return 1;
                    }',
            ],
            'closureCapturingByReferenceStaysLocalToItsScope' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param list<int> $xs
                     */
                    function sum(array $xs): int {
                        $total = 0;
                        $add = function (int $v) use (&$total): void {
                            $total += $v;
                        };
                        foreach ($xs as $x) {
                            $add($x);
                        }
                        return $total;
                    }

                    /** @psalm-pure */
                    function readLater(): int {
                        $x = 1;
                        $get = function () use (&$x): int {
                            return $x;
                        };
                        $x = 2;
                        return $get();
                    }

                    /** @psalm-pure */
                    function nested(): int {
                        $x = 1;
                        $outer = function () use (&$x): int {
                            $inner = function () use (&$x): void {
                                $x = 3;
                            };
                            $inner();
                            return $x;
                        };
                        return $outer();
                    }

                    /** @psalm-pure */
                    function factorial(int $n): int {
                        $fact = function (int $n) use (&$fact): int {
                            /** @var Closure(int): int $fact */
                            return $n <= 1 ? 1 : $n * $fact($n - 1);
                        };
                        return $fact($n);
                    }

                    /**
                     * @psalm-pure
                     * @param Closure[pure](): int $f
                     */
                    function takesPure(Closure $f): int {
                        return $f();
                    }

                    /** @psalm-pure */
                    function byValue(): int {
                        $x = 1;
                        return takesPure(function () use ($x): int {
                            return $x;
                        });
                    }',
            ],
            'closureLiteralArgumentReadsAndWritesItsByRefCapturesInTheCallingScope' => [
                'code' => '<?php
                    /**
                     * @param (Closure[_](int): void) $f
                     * @psalm-pure
                     */
                    function each2(Closure $f): void {
                        $f(1);
                        $f(2);
                    }

                    /** @psalm-pure */
                    function sum(): int {
                        $total = 0;
                        each2(static function (int $v) use (&$total): void {
                            $total += $v;
                        });
                        array_map(static function (int $v) use (&$total): void {
                            $total += $v;
                        }, [1, 2]);
                        return $total;
                    }

                    final class Tree {
                        /** @param list<Tree> $children */
                        public function __construct(private array $children, private int $value) {}

                        /**
                         * @param (Closure[_](Tree): void) $f
                         * @psalm-capabilities read-props
                         */
                        public function eachChild(Closure $f): void {
                            foreach ($this->children as $child) {
                                $f($child);
                            }
                        }

                        /** @psalm-capabilities read-props */
                        public function total(): int {
                            $total = $this->value;
                            $this->eachChild(static function (Tree $child) use (&$total): void {
                                $total += $child->total();
                            });
                            return $total;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'closureWritingByRefParamNeedsWriteRefsFromTheEnclosingScope' => [
                'code' => '<?php
                    /** @psalm-capabilities write-refs */
                    function set(int &$x): void {
                        $write = function () use (&$x): void {
                            $x = 1;
                        };
                        $write();
                    }

                    /** @psalm-capabilities write-refs */
                    function setDirectly(int &$x): void {
                        $x = 1;
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function setGlobal(): void {
                        global $g;
                        $g = 1;
                    }',
            ],
            'byReferenceArgumentsCostWhatTheyWrite' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;
                        /** @var list<int> */
                        public array $items = [];

                        /** @psalm-external-mutation-free */
                        public function bump(): void {
                            $this->n++;
                        }

                        /** @psalm-external-mutation-free */
                        public function sortItems(): void {
                            sort($this->items);
                        }
                    }

                    /** @psalm-capabilities write-props */
                    function viaMethod(Counter $c): void {
                        $c->bump();
                    }

                    /** @psalm-capabilities read-props|write-props */
                    function sortProperty(Counter $c): void {
                        sort($c->items);
                    }

                    /**
                     * @psalm-pure
                     * @param list<int> $a
                     * @return list<int>
                     */
                    function sortLocal(array $a): array {
                        sort($a);
                        return $a;
                    }

                    /** @psalm-capabilities write-refs */
                    function setRef(int &$x): void {
                        $x = 1;
                    }

                    /** @psalm-pure */
                    function passesLocal(): int {
                        $x = 0;
                        setRef($x);
                        return $x;
                    }

                    /** @psalm-capabilities write-refs */
                    function passesOwnByRefParam(int &$x): void {
                        setRef($x);
                    }',
            ],
            'byReferenceArgumentsOfACallableObjectCostWhatTheyWrite' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param object&callable[write-refs](int&): void $set
                     */
                    function passesLocal(object $set): int {
                        $x = 0;
                        $set($x);
                        return $x;
                    }',
            ],
            'bindingGlobalOnlyReadsIt' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function readsGlobal(): int {
                        global $g;
                        return is_int($g) ? $g : 0;
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function writesGlobal(): void {
                        global $g;
                        $g = 1;
                    }',
            ],
            'foreachCallsTheIteratorMethodsOfAFreshIterator' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, int>
                     * @psalm-external-mutation-free
                     */
                    final class Counter implements Iterator {
                        private int $i = 0;
                        public function current(): int { return $this->i; }
                        public function key(): int { return $this->i; }
                        public function next(): void { $this->i++; }
                        public function rewind(): void { $this->i = 0; }
                        public function valid(): bool { return $this->i < 3; }
                    }

                    /** @psalm-pure */
                    function sum(): int {
                        $s = 0;
                        foreach (new Counter() as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-capabilities write-props */
                    function sumGiven(Counter $c): int {
                        $s = 0;
                        foreach ($c as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
            ],
            'foreachOverAGeneratorACallProducedIsPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return Generator<int, int>
                     */
                    function gen(): Generator {
                        yield 1;
                        yield 2;
                        return 0;
                    }

                    /**
                     * @implements IteratorAggregate<int, int>
                     */
                    final class Bag implements IteratorAggregate {
                        /**
                         * @psalm-mutation-free
                         * @return Generator<int, int>
                         */
                        public function getIterator(): Generator {
                            yield 3;
                        }
                    }

                    /** @psalm-pure */
                    function sum(Bag $bag): int {
                        $s = 0;
                        foreach (gen() as $x) {
                            $s += $x;
                        }
                        foreach ($bag as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
            ],
            'foreachOverAnIteratorAFreshReturningCallProducedIsPure' => [
                'code' => '<?php
                    /** @implements Iterator<int, int> */
                    final class It implements Iterator {
                        private int $i = 0;

                        /** @var list<int> */
                        private array $values;

                        /** @param list<int> $values */
                        public function __construct(array $values) {
                            $this->values = $values;
                        }

                        /** @psalm-mutation-free */
                        public function current(): int {
                            return $this->values[$this->i];
                        }

                        /** @psalm-mutation-free */
                        public function key(): int {
                            return $this->i;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function next(): void {
                            $this->i++;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function rewind(): void {
                            $this->i = 0;
                        }

                        /** @psalm-mutation-free */
                        public function valid(): bool {
                            return isset($this->values[$this->i]);
                        }
                    }

                    final class Finder {
                        /**
                         * @param list<int> $ids
                         * @psalm-return-fresh
                         * @psalm-pure
                         */
                        public static function find(array $ids): It {
                            return new It($ids);
                        }

                        /**
                         * @psalm-return-fresh
                         * @psalm-pure
                         */
                        public static function findAll(): It {
                            return self::find([1, 2]);
                        }
                    }

                    /** @psalm-pure */
                    function sum(): int {
                        $s = 0;
                        foreach (Finder::find([1, 2]) as $v) {
                            $s += $v;
                        }
                        $all = Finder::findAll();
                        $all->next();
                        return $s + $all->current();
                    }',
            ],
            'returnFreshMayReturnANewObjectOrNull' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                    }

                    /** @psalm-return-fresh */
                    function maybe(bool $c): ?Box {
                        return $c ? new Box() : null;
                    }

                    /** @psalm-return-fresh */
                    function described(): Box {
                        /** @var Box */
                        return new Box();
                    }

                    /**
                     * @psalm-return-fresh
                     * @return Generator<int, int, mixed, Box>
                     */
                    function generate(Box $held): Generator {
                        yield 1;
                        return $held;
                    }',
            ],
            'newObjectOrNullMayBeMutatedLikeANewObject' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                    }

                    /** @psalm-pure */
                    function make(bool $c): int {
                        $b = $c ? new Box() : null;
                        if ($b !== null) {
                            $b->n = 1;
                        }
                        return 0;
                    }',
            ],
            'paramDefaultsMayUseTheGlobalsOfAWriteGlobalsFunction' => [
                'code' => '<?php
                    final class Box {
                        /** @psalm-capabilities read-globals */
                        public function __construct() {}
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function make(Box $b = new Box()): Box {
                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramDefaultsOfUnannotatedFunctionsAreFree' => [
                'code' => '<?php
                    final class Box {
                        public function __construct() { echo "made"; }
                    }

                    function make(Box $b = new Box()): Box {
                        return $b;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'objectsWithADestructorThatLeaveTheFunctionAreNotDestroyedThere' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function make(): Guard {
                        $g = new Guard();
                        return $g;
                    }

                    /**
                     * @psalm-pure
                     * @param list<Guard> $guards
                     * @return list<Guard>
                     */
                    function keep(array $guards): array {
                        $g = new Guard();
                        $guards[] = $g;
                        return $guards;
                    }

                    /** @psalm-pure */
                    function given(Guard $g): int {
                        return 1;
                    }',
            ],
            'droppingNothingOrValuesWithoutAKnownDestructorIsFree' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        private Guard $guard;
                        private ?Guard $lazy = null;
                        /** @var list<Guard> */
                        private array $guards = [];

                        /** @psalm-external-mutation-free */
                        public function __construct() {
                            $this->guard = new Guard();
                        }

                        /** @psalm-external-mutation-free */
                        public function __clone() {
                            $this->guard = new Guard();
                        }

                        /** @psalm-external-mutation-free */
                        public function lazy(): Guard {
                            if ($this->lazy === null) {
                                $this->lazy = new Guard();
                            }
                            return $this->lazy;
                        }

                        /** @psalm-external-mutation-free */
                        public function add(Guard $g): void {
                            $this->guards[] = $g;
                        }
                    }

                    /**
                     * @template T of object
                     * @psalm-pure
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function pick(object $a, object $b): object {
                        $a = $b;
                        return $a;
                    }

                    /** @psalm-pure */
                    function pickObject(object $a, object $b): object {
                        $a = $b;
                        return $a;
                    }',
            ],
            'overwritingOtherKeysOfAShapeKeepsTheObjectsUnderTheirKeys' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{guard: Guard, count: int} $a
                     * @return array{guard: Guard, count: int}
                     */
                    function setCount(array $a): array {
                        $a["count"] = 2;
                        return $a;
                    }

                    /**
                     * @psalm-pure
                     * @param array{inner: array{guard: Guard, count: int}} $a
                     * @return array{inner: array{guard: Guard, count: int}}
                     */
                    function setInnerCount(array $a): array {
                        $a["inner"]["count"] = 2;
                        return $a;
                    }

                    /**
                     * @psalm-pure
                     * @param array{0: Guard, 1: int} $a
                     * @return array{0: Guard, 1: int}
                     */
                    function setSecond(array $a): array {
                        $a["1"] = 2;
                        return $a;
                    }

                    /**
                     * @psalm-pure
                     * @param array{guard: Guard} $a
                     * @return array{guard: Guard, count: int}
                     */
                    function addCount(array $a): array {
                        $a["count"] = 1;
                        return $a;
                    }',
            ],
            'generatorPurityTemplateIsBoundByTheGeneratorFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @return Generator<int, int>
                     */
                    function pureGen(): Generator { yield 1; return 0; }

                    /**
                     * @psalm-capabilities io
                     * @return Generator<int, int>
                     */
                    function ioGen(): Generator { echo "x"; yield 1; return 0; }

                    /** @psalm-pure */
                    function sumFresh(): int {
                        $s = 0;
                        foreach (pureGen() as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-pure */
                    function sumHeld(): int {
                        $g = pureGen();
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        $g->rewind();
                        return $s;
                    }

                    /**
                     * @psalm-external-mutation-free
                     * @param Generator[pure]<int, int, mixed, mixed> $g
                     */
                    function sumGiven(Generator $g): int {
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /**
                     * @psalm-capabilities read-props|write-this-props|io
                     * @param Traversable[io]<int, int> $t
                     */
                    function sumAny(Traversable $t): int {
                        $s = 0;
                        foreach ($t as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    function pass(): int {
                        return sumGiven(pureGen()) + sumAny(pureGen()) + sumAny(ioGen());
                    }',
            ],
            'generatorPurityTemplateFollowsThePurityTemplatesOfTheGeneratorFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param Closure[_](): int $f
                     * @return Generator<int, int>
                     */
                    function polyGen(Closure $f): Generator { yield $f(); return 0; }

                    /**
                     * @psalm-external-mutation-free
                     * @param Generator[pure]<int, int, mixed, mixed> $g
                     */
                    function sumGiven(Generator $g): int {
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-external-mutation-free */
                    function pass(): int {
                        return sumGiven(polyGen(fn(): int => 1));
                    }',
            ],
            'generatorClosureBindsThePurityTemplateToItsOwnPurity' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function sum(): int {
                        $gen = function (): Generator { yield 1; return 0; };
                        $s = 0;
                        foreach ($gen() as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
            ],
            'iteratorPurityTemplateIsBoundFromTheIterationMethods' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Counter implements Iterator {
                        private int $i = 0;
                        public function current(): int { return $this->i; }
                        public function key(): int { return $this->i; }
                        public function next(): void { $this->i++; }
                        public function rewind(): void { $this->i = 0; }
                        public function valid(): bool { return $this->i < 3; }
                    }

                    /** @implements IteratorAggregate<int, int> */
                    final class Bag implements IteratorAggregate {
                        /**
                         * @psalm-mutation-free
                         * @return Generator<int, int>
                         */
                        public function getIterator(): Generator { yield 3; return 0; }
                    }

                    /**
                     * @psalm-capabilities write-this-props|write-props
                     * @param Iterator[write-this-props|write-props]<int, int> $it
                     */
                    function sumCounter(Iterator $it): int {
                        $s = 0;
                        foreach ($it as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /**
                     * @psalm-external-mutation-free
                     * @param IteratorAggregate[pure]<int, int> $bag
                     */
                    function sumBag(IteratorAggregate $bag): int {
                        $s = 0;
                        foreach ($bag as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props */
                    function pass(Counter $c, Bag $b): int {
                        return sumCounter($c) + sumBag($b) + sumCounter($b->getIterator());
                    }',
            ],
            'iteratorPurityTemplateGivenOnByAnAbstractClassIsBoundBySubclasses' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @psalm-purity-template P
                     * @implements Iterator[P]<int, V>
                     */
                    abstract class Base implements Iterator {}

                    /**
                     * @template V
                     * @psalm-purity-template P
                     * @extends Base[P]<V>
                     */
                    final class Wrapper extends Base {
                        /**
                         * @param Iterator[P]<int, V> $inner
                         * @psalm-mutation-free
                         */
                        public function __construct(private readonly Iterator $inner) {}

                        /**
                         * @return V|null
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function current(): mixed { return $this->inner->current(); }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function key(): ?int { return $this->inner->key(); }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function next(): void { $this->inner->next(); }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function rewind(): void { $this->inner->rewind(); }

                        /**
                         * @psalm-capabilities read-props
                         * @psalm-purity-from-template P
                         */
                        public function valid(): bool { return $this->inner->valid(); }
                    }

                    /**
                     * @param Wrapper[pure]<string> $wrapper
                     * @return Wrapper[pure]<string>
                     * @psalm-pure
                     */
                    function rewrap(Wrapper $wrapper): Wrapper {
                        return new Wrapper($wrapper);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'lowerBoundOfAPurityTemplateBindingAnAbstractIteratorsTemplateCovers' => [
                'code' => '<?php
                    /**
                     * @psalm-purity-template P
                     * @implements Iterator[P]<int, int>
                     */
                    abstract class Base implements Iterator {}

                    /**
                     * @psalm-purity-template write-this-props <= P
                     * @extends Base[P]
                     */
                    final class Counter extends Base {
                        private int $i = 0;
                        /** @psalm-mutation-free */
                        public function current(): int { return $this->i; }
                        /** @psalm-mutation-free */
                        public function key(): int { return $this->i; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function next(): void { $this->i++; }
                        /** @psalm-mutation-free */
                        public function rewind(): void {}
                        /** @psalm-mutation-free */
                        public function valid(): bool { return $this->i < 3; }
                    }',
            ],
            'iteratingAPureIterableIsPure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param iterable[pure]<int, int> $xs
                     */
                    function sum(iterable $xs): int {
                        $s = 0;
                        foreach ($xs as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /**
                     * @psalm-pure
                     * @return Generator<int, int, mixed, int>
                     */
                    function numbers(): Generator {
                        yield 1;
                        return 0;
                    }

                    /**
                     * @psalm-pure
                     * @param Traversable[pure]<int, int> $t
                     */
                    function pass(Traversable $t): int {
                        return sum([1, 2]) + sum([3 => 3]) + sum($t) + sum(numbers());
                    }',
            ],
            'iterablePurityTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @psalm-purity-template P
                     * @psalm-purity-from-template P
                     * @param iterable[P]<int, int> $xs
                     */
                    function sum(iterable $xs): int {
                        $s = 0;
                        foreach ($xs as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /**
                     * @psalm-pure
                     * @param Iterator[pure]<int, int> $it
                     */
                    function pass(Iterator $it): int {
                        return sum([1, 2]) + sum($it);
                    }',
            ],
            'aGeneratorFunctionBindsTheIterablePurity' => [
                'code' => '<?php
                    /**
                     * @psalm-capabilities read-props
                     * @return iterable<int, int>
                     */
                    function numbers(): iterable {
                        yield 1;
                    }

                    /** @psalm-capabilities read-props */
                    function sum(): int {
                        $s = 0;
                        foreach (numbers() as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    $n = numbers();',
                'assertions' => [
                    '$n' => 'iterable[pure]<int, int>',
                ],
            ],
            'iterablePurityIsCombined' => [
                'code' => '<?php
                    /**
                     * @param iterable[pure]<int, int> $a
                     * @param iterable[io]<int, int> $b
                     * @param Traversable[read-props]<int, int> $c
                     * @return list{iterable[io]<int, int>, iterable[pure]<int, int>}
                     */
                    function combine(iterable $a, iterable $b, Traversable $c, bool $flag): array {
                        return [$flag ? $a : $b, $flag ? $a : [1]];
                    }

                    /**
                     * @param iterable[pure]<int, int> $a
                     * @param Traversable[read-props]<int, int> $c
                     * @return iterable[read-props]<int, int>
                     */
                    function withTraversable(iterable $a, Traversable $c, bool $flag): iterable {
                        return $flag ? $a : $c;
                    }',
            ],
            'fluentChainOnThisOnlyMutatesThis' => [
                'code' => '<?php
                    abstract class Query {
                        /** @var list<string> */
                        protected array $conditions = [];

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        protected function where(string $condition): static {
                            $this->conditions[] = $condition;
                            return $this;
                        }

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function whereBetween(string $from, string $to): static {
                            return $this->where($from)->where($to);
                        }
                    }

                    final class Counter {
                        public int $n = 0;

                        /** @psalm-external-mutation-free */
                        public function inc(): self {
                            if ($this->n > 10) {
                                return $this;
                            }
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function incTwice(): self {
                            $this->inc()->inc()->n = 0;
                            return $this->inc()->inc();
                        }
                    }',
            ],
            'ternaryOrMatchWhoseEveryBranchReturnsThisIsThis' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function inc(): static {
                            $this->n++;
                            return $this;
                        }

                        /** @return $this */
                        public function ping(string $u): static {
                            echo $u;
                            return $this;
                        }

                        /** @return $this */
                        public function pingIf(bool $v): static {
                            return $v ? $this->ping("") : $this;
                        }

                        /** @return $this */
                        public function incOrFail(bool $v): static {
                            return $v ? $this->inc() : throw new RuntimeException();
                        }

                        /** @return $this */
                        public function incShort(): static {
                            return $this->inc() ?: $this;
                        }

                        /** @return $this */
                        public function incBy(int $by, bool $v): static {
                            return match ($by) {
                                0 => $this,
                                1 => $this->inc(),
                                2 => $v ? $this->inc()->inc() : $this->ping(""),
                                default => throw new InvalidArgumentException(),
                            };
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantConditionGivenDocblockType'],
                'php_version' => '8.0',
            ],
            'variableOnlyHoldingThisReturnsThis' => [
                'code' => '<?php
                    class A {
                        /** @return $this */
                        public function save() {
                            return $this;
                        }
                    }

                    class B extends A {
                        public bool $saved = false;

                        /** @return $this */
                        public function save() {
                            $result = parent::save();
                            echo "saved";
                            return $result;
                        }

                        /** @return $this */
                        public function saveAndLog() {
                            $result = parent::save();
                            $result->saved = true;
                            echo spl_object_id($result);
                            return $result;
                        }

                        /** @return $this */
                        public function saveIf(bool $save) {
                            $result = $this;
                            if ($save) {
                                $result = $result === $this ? $this->save() : parent::save();
                            }
                            return $result;
                        }
                    }',
            ],
            'writeThroughAPseudoMethodReturningThisIsAWriteToThis' => [
                'code' => '<?php
                    /** @method $this named(string $name) */
                    class A {
                        public int $count = 0;

                        /**
                         * @param array<mixed> $arguments
                         * @psalm-mutation-free
                         */
                        public function __call(string $method, array $arguments): mixed {
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function init(): void {
                            $this->named("a")->count = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOfAPseudoMethodReturningThisReturnsThis' => [
                'code' => '<?php
                    /**
                     * @method $this named(string $name)
                     * @method aged(int $age): $this
                     */
                    class Person {
                        /** @param array<mixed> $arguments */
                        public function __call(string $method, array $arguments): mixed {
                            return $this;
                        }

                        /** @return $this */
                        public function both() {
                            return $this->named("a")->aged(1);
                        }

                        /** @return $this */
                        public function one() {
                            $result = $this->named("a");
                            return $result;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionMemberThisReturnedAsThisNullOrAnotherMember' => [
                'code' => '<?php
                    final class Other {}

                    final class Counter {
                        /** @return ?$this */
                        public function self(): ?static {
                            return $this;
                        }

                        /** @return ?$this */
                        public function none(): ?static {
                            return null;
                        }

                        /** @return ?$this */
                        public function thisOrNull(bool $v): ?static {
                            return $v ? $this : null;
                        }

                        /** @return $this|null */
                        public function thisOrFail(bool $v): ?static {
                            return $v ? $this : throw new RuntimeException();
                        }

                        /** @return ?$this */
                        public function byMatch(int $v): ?static {
                            return match ($v) {
                                0 => $this,
                                1 => null,
                                default => throw new InvalidArgumentException(),
                            };
                        }

                        /** @return $this|Other */
                        public function thisOrOther(bool $v): static|Other {
                            return $v ? $this : new Other();
                        }

                        /** @return $this|false */
                        public function thisOrFalse(): static|false {
                            return false;
                        }

                        /** @return static|null */
                        public function staticOrNull(): ?static {
                            return new static();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'callOfAMethodWithThisAsAMemberGivesBackThisAsAMember' => [
                'code' => '<?php
                    class Finder {
                        /** @return ?$this */
                        public function find(): ?static {
                            return $this;
                        }

                        /** @return ?$this */
                        public function again(): ?static {
                            return $this->find();
                        }

                        /** @return ?$this */
                        public function orThis(): ?static {
                            return $this->find() ?? $this;
                        }

                        /** @return ?$this */
                        public function viaSelf(): ?static {
                            return self::find();
                        }
                    }

                    final class SubFinder extends Finder {
                        #[Override]
                        public function find(): ?static {
                            return parent::find();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'thisMemberNextToStaticIsNotEnforced' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this|static */
                        public function a(): static {
                            return new static();
                        }

                        /** @return static|$this */
                        public function b(): static {
                            return new static();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'thisMemberOfAStaticMethodIsNotEnforced' => [
                'code' => '<?php
                    final class Counter {
                        /** @return ?$this */
                        public static function make(): ?static {
                            return new static();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'thisMemberNextToATemplateIsNotEnforced' => [
                'code' => '<?php
                    class Foo {}

                    /** @template T of Foo */
                    final class Holder {
                        /** @return T|$this */
                        public function get(): object {
                            /** @var T */
                            return new Foo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ternaryOfThisAsReceiverOnlyMutatesThis' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function inc(): static {
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function incIfThenInc(bool $v): void {
                            ($v ? $this->inc() : $this)->inc();
                        }
                    }',
            ],
            'functionGivingBackItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param (callable(T): mixed)|null $callback
                     * @return T
                     */
                    function tap($value, $callback = null) {
                        if ($callback !== null) {
                            $callback($value);
                        }
                        return $value;
                    }

                    final class A {
                        /** @return $this */
                        public function configure() {
                            return tap($this, function (self $_a): void {});
                        }
                    }',
            ],
            'functionGivingBackItsNamedThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param (callable(T): mixed)|null $callback
                     * @return T
                     */
                    function tap($value, $callback = null) {
                        if ($callback !== null) {
                            $callback($value);
                        }
                        return $value;
                    }

                    final class A {
                        /** @return $this */
                        public function configure(): static {
                            return tap(callback: null, value: $this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionWithAConditionalReturnGivingBackItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    /** @template T */
                    final class HigherOrderTapProxy {
                        /** @var T */
                        public $target;

                        /** @param T $target */
                        public function __construct($target) {
                            $this->target = $target;
                        }
                    }

                    /**
                     * @template TValue
                     * @param TValue $value
                     * @param (callable(TValue): mixed)|null $callback
                     * @return ($callback is null ? HigherOrderTapProxy<TValue> : TValue)
                     */
                    function tap($value, $callback = null) {
                        if ($callback === null) {
                            return new HigherOrderTapProxy($value);
                        }
                        $callback($value);
                        return $value;
                    }

                    final class Request {
                        /** @return $this */
                        public function merge(): static {
                            return tap($this, function (Request $_request): void {});
                        }
                    }',
            ],
            'functionWithAConditionalReturnSelectingItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param T $a
                     * @param U $b
                     * @return ($first is true ? T : U)
                     */
                    function choose(bool $first, $a, $b) {
                        return $first ? $a : $b;
                    }

                    final class Counter {
                        /** @return $this */
                        public function self(): static {
                            return choose(true, $this, clone $this);
                        }
                    }',
            ],
            'functionGivingBackItsFluentThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same($value) {
                        return $value;
                    }

                    final class A {
                        /** @return $this */
                        public function a(): static {
                            return $this;
                        }

                        /** @return $this */
                        public function b(): static {
                            return same($this->a());
                        }
                    }',
            ],
            'staticMethodGivingBackItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    final class Helper {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function same($value) {
                            return $value;
                        }
                    }

                    final class A {
                        /** @return $this */
                        public function configure(): static {
                            return Helper::same($this);
                        }
                    }',
            ],
            'methodGivingBackItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    final class Helper {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function same($value) {
                            return $value;
                        }
                    }

                    final class A {
                        private Helper $helper;

                        public function __construct() {
                            $this->helper = new Helper();
                        }

                        /** @return $this */
                        public function configure(): static {
                            return $this->helper->same($this);
                        }
                    }',
            ],
            'staticMethodWithAConditionalReturnGivingBackItsThisArgumentReturnsThis' => [
                'code' => '<?php
                    /** @template T */
                    final class Proxy {
                        /** @param T $target */
                        public function __construct(public $target) {}
                    }

                    final class Helper {
                        /**
                         * @template TValue
                         * @param TValue $value
                         * @param (callable(TValue): mixed)|null $callback
                         * @return ($callback is null ? Proxy<TValue> : TValue)
                         */
                        public static function tap($value, $callback = null) {
                            if ($callback === null) {
                                return new Proxy($value);
                            }
                            $callback($value);
                            return $value;
                        }
                    }

                    final class A {
                        /** @return $this */
                        public function configure(): static {
                            return Helper::tap($this, function (A $_a): void {});
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnSelectingItsThisBranchReturnsThis' => [
                'code' => '<?php
                    class Route {
                        private int $seconds = 0;

                        /** @return ($seconds is null ? int : $this) */
                        public function lock(?int $seconds = null): int|static {
                            if ($seconds === null) {
                                return $this->seconds;
                            }
                            $this->seconds = $seconds;
                            return $this;
                        }

                        /** @return ($a is null ? int : ($b is null ? $this : string)) */
                        public function pick(?int $a, ?int $b): int|string|static {
                            if ($a === null) {
                                return 0;
                            }
                            return $b === null ? $this : "";
                        }

                        /** @return $this */
                        public function withoutLock(): static {
                            return $this->lock(0);
                        }

                        /** @return $this */
                        public function withNamedLock(): static {
                            return $this->lock(seconds: 5)->withoutLock();
                        }

                        /** @return $this */
                        public function picked(): static {
                            return $this->pick(1, null);
                        }
                    }

                    final class CachedRoute extends Route {
                        #[Override]
                        public function lock(?int $seconds = null): int|static {
                            return $seconds === null ? 1 : $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentMethodWithAConditionalReturnSelectingItsThisBranchReturnsThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($seconds is null ? int : $this) */
                        public function lock(?int $seconds = null): int|static {
                            return $seconds === null ? 0 : $this;
                        }
                    }

                    final class CachedRoute extends Route {
                        /** @return $this */
                        public function withoutLock(): static {
                            return parent::lock(0);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overrideWithoutAReturnTypeSelectingTheThisBranchItInheritsReturnsThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($seconds is null ? int : $this) */
                        public function lock($seconds = null) {
                            return $seconds === null ? 0 : $this;
                        }
                    }

                    class CachedRoute extends Route {
                        #[Override]
                        public function lock($seconds = null) {
                            return $seconds === null ? 1 : $this;
                        }

                        /** @return $this */
                        public function withoutLock(): static {
                            return $this->lock(0);
                        }
                    }

                    final class SignedRoute extends CachedRoute {
                        /** @return $this */
                        public function signed(): static {
                            return $this->lock(0);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingParamType'],
                'php_version' => '8.0',
            ],
            'finalOverrideReturningAnObjectAnotherBranchOfItsParentAcceptsIsFine' => [
                'code' => '<?php
                    class Route {
                        /** @return ($copy is true ? static : $this) */
                        public function get(bool $copy): static {
                            return $copy ? clone $this : $this;
                        }
                    }

                    final class CachedRoute extends Route {
                        #[Override]
                        public function get(bool $copy): static {
                            return clone $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overridesRedeclaringTheConditionalOfTheMethodsTheyOverrideReturningThisAreFine' => [
                'code' => '<?php
                    interface Lockable {
                        /** @return ($copy is true ? int : $this) */
                        public function lock(bool $copy): int|static;
                    }

                    class Lock implements Lockable {
                        /** @return ($copy is true ? int : $this) */
                        #[Override]
                        public function lock(bool $copy): int|static {
                            return $copy ? 0 : $this;
                        }
                    }

                    final class SharedLock extends Lock {
                        /** @return ($copy is true ? int : $this) */
                        #[Override]
                        public function lock(bool $copy): int|static {
                            return $copy ? 1 : $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnUsingThisOnlyAsATypeArgumentNeedNotReturnThis' => [
                'code' => '<?php
                    /** @template TParent */
                    class Def {}

                    /**
                     * @template TParent
                     * @extends Def<TParent>
                     */
                    final class ArrayDef extends Def {}

                    /**
                     * @template TParent
                     * @extends Def<TParent>
                     */
                    final class ScalarDef extends Def {}

                    class Builder {
                        /**
                         * @template T of \'array\'|\'scalar\'
                         * @param T $type
                         * @return (T is \'array\' ? ArrayDef<$this> : ScalarDef<$this>)
                         */
                        public function exact(string $type): Def {
                            /** @var ArrayDef<$this> */
                            $a = new ArrayDef();
                            return $a;
                        }
                    }',
            ],
            'methodWithNestedConditionalReturnsUsingThisOnlyAsATypeArgumentNeedNotReturnThis' => [
                'code' => '<?php
                    /** @template TParent */
                    class Def {}

                    /**
                     * @template TParent
                     * @extends Def<TParent>
                     */
                    final class ArrayDef extends Def {}

                    /**
                     * @template TParent
                     * @extends Def<TParent>
                     */
                    final class VariableDef extends Def {}

                    /**
                     * @template TParent
                     * @extends Def<TParent>
                     */
                    final class ScalarDef extends Def {}

                    class Builder {
                        /**
                         * @template T of \'array\'|\'variable\'|\'scalar\'
                         * @param T $type
                         * @return (T is \'array\' ? ArrayDef<$this> : (T is \'variable\' ? VariableDef<$this> : ScalarDef<$this>))
                         */
                        public function node(string $type): Def {
                            /** @var ScalarDef<$this> */
                            $a = new ScalarDef();
                            return $a;
                        }
                    }',
            ],
            'assigningToAPropertyOfACallSelectingItsThisBranchOnlyMutatesThis' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /**
                         * @return ($count is true ? int : $this)
                         * @psalm-mutation-free
                         */
                        public function get(bool $count): int|static {
                            return $count ? $this->n : $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function reset(): void {
                            $this->get(false)->n = 0;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodGivingBackWhatItsCallbackReturnsReturnsThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return $this;
                        }

                        /** @return $this */
                        public function inCallback(): static {
                            return self::run(fn() => $this->same());
                        }

                        /** @return $this */
                        public function inNamedCallback(): static {
                            return self::run(callback: fn() => $this);
                        }

                        /**
                         * @template R
                         * @param callable(): R $callback
                         * @return R
                         */
                        private static function run(callable $callback): mixed {
                            return $callback();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatItsCallbackTakingTheTemplateReturnsReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(R): R $callback
                     * @param R $initial
                     * @return R
                     */
                    function reduce(callable $callback, mixed $initial): mixed {
                        return $callback($initial);
                    }

                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return reduce(fn(Route $_route) => $this, $this);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatItsClosureReturnsReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param Closure(): R $callback
                     * @return R
                     */
                    function run(Closure $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return $this;
                        }

                        /** @return $this */
                        public function inClosure(bool $b): static {
                            return run(function () use ($b) {
                                $make = function (): Route {
                                    return new Route();
                                };
                                $make();
                                if ($b) {
                                    return $this;
                                }
                                return $this->same();
                            });
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatItsClosureEndingWithABranchReturnsReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function ifElse(bool $b): static {
                            return run(function () use ($b) {
                                if ($b) {
                                    return $this;
                                } else {
                                    return $this;
                                }
                            });
                        }

                        /** @return $this */
                        public function switchOrThrow(int $i): static {
                            return run(function () use ($i) {
                                switch ($i) {
                                    case 0:
                                        return $this;
                                    default:
                                        throw new RuntimeException();
                                }
                            });
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodGivingBackWhatAFirstClassCallableOfAFluentMethodReturnsReturnsThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return $this;
                        }

                        /** @return $this */
                        public function inCallback(): static {
                            return $this->run($this->same(...));
                        }

                        /**
                         * @template R
                         * @param callable(): R $callback
                         * @return R
                         */
                        private function run(callable $callback): mixed {
                            return $callback();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'functionGivingBackItsVariadicThisArgumentsReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $first
                     * @param T ...$rest
                     * @return T
                     */
                    function pick($first, ...$rest) {
                        return $rest ? $rest[array_key_last($rest)] : $first;
                    }

                    final class A {
                        /** @return $this */
                        public function configure(): static {
                            return pick($this, $this, $this);
                        }
                    }',
            ],
            'functionGivingBackItsTernaryOfThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same($value) {
                        return $value;
                    }

                    final class A {
                        /** @return $this */
                        public function a(): static {
                            return $this;
                        }

                        /** @return $this */
                        public function configure(bool $v): static {
                            return same($v ? $this : $this->a());
                        }
                    }',
            ],
            'functionGivingBackItsMatchOfThisArgumentReturnsThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same($value) {
                        return $value;
                    }

                    final class A {
                        /** @return $this */
                        public function configure(int $v): static {
                            return same(match ($v) {
                                0 => $this,
                                default => throw new Exception(),
                            });
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assigningToAPropertyOfACallGivingBackItsThisArgumentOnlyMutatesThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     * @psalm-pure
                     */
                    function same($value) {
                        return $value;
                    }

                    final class Counter {
                        public int $n = 0;

                        /** @psalm-external-mutation-free */
                        public function reset(): void {
                            same($this)->n = 0;
                        }
                    }',
            ],
            'assigningToAPropertyOfATernaryOfThisOnlyMutatesThis' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function inc(): static {
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function resetIf(bool $v): void {
                            ($v ? $this->inc() : $this)->n = 0;
                        }
                    }',
            ],
            'changingAnArrayPropertyOfATernaryOfThisOnlyMutatesThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @var list<int> */
                        public array $a = [];

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function add(): static {
                            $this->a[] = 0;
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function addIf(bool $v): void {
                            ($v ? $this->add() : $this)->a[] = 1;
                        }

                        /** @psalm-external-mutation-free */
                        public function sortIf(bool $v): void {
                            sort(($v ? $this->add() : $this)->a);
                        }
                    }',
            ],
            'purityTemplatesComeAfterTypeTemplates' => [
                'code' => '<?php
                    /**
                     * @psalm-purity-template P(impure)
                     * @template T
                     */
                    final class Box {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /** @param Box[pure]<int> $b */
                    function take(Box $b): int {
                        return $b->value;
                    }

                    /**
                     * @param Box[io] $b
                     * @return Box[io]<mixed>
                     */
                    function takeAny(Box $b): Box {
                        return $b;
                    }',
            ],
            'appendingToAPropertyOfThisOrOfAFreshObject' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        /** @var list<int> */
                        public array $items = [];

                        /** @psalm-mutation-free */
                        public function __construct() {}

                        /** @psalm-external-mutation-free */
                        public function add(int $item): void {
                            $this->items[] = $item;
                        }

                        /** @psalm-pure */
                        public static function of(int $item): self {
                            $box = new Box();
                            $box->items[] = $item;
                            return $box;
                        }
                    }',
            ],
            'randomizerAndEngineCapabilities' => [
                'code' => '<?php
                    use Random\Engine\Mt19937;
                    use Random\Randomizer;

                    /** @psalm-capabilities write-props|io */
                    function jitter(int $max): int {
                        $randomizer = new Randomizer(new Mt19937());
                        return $randomizer->getInt(0, $max);
                    }

                    /** @psalm-capabilities read-props|write-props */
                    function advance(Mt19937 $engine): string {
                        return $engine->generate();
                    }

                    /** @psalm-pure */
                    function make(): Randomizer {
                        return new Randomizer();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'methodCalledByAnUnknownNameNeedsTheClassContract' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|io */
                    function call(Conn $conn, string $name): mixed {
                        return $conn->{$name}("k");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodNeedsTheClassContract' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|io */
                    function call(Conn $conn, string $name): mixed {
                        $callable = [$conn, $name];
                        return $callable("k");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameOnAnIntersectionNeedsTheContractOfEachPart' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    interface Logs {}

                    /** @psalm-capabilities read-props|write-this-props */
                    interface Counts {}

                    /** @psalm-capabilities read-props|write-props|io */
                    function call(Logs&Counts $object, string $name): mixed {
                        $callable = [$object, $name];
                        $callable();
                        return $object->{$name}();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayOfAMethodOfAnotherPartOfAnIntersectionNeedsItsCapabilities' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props */
                    interface Named {
                        /** @psalm-capabilities read-props */
                        public function name(): string;
                    }

                    /** @psalm-capabilities write-globals */
                    interface Resets {
                        /** @psalm-capabilities write-globals */
                        public function reset(): void;
                    }

                    /** @psalm-capabilities read-props|write-globals */
                    function resetIt(Named&Resets $object): void {
                        $callable = [$object, "reset"];
                        $callable();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodOfThisNeedsWriteThisProps' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class Counter {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): void {
                            $this->count++;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function call(string $name): void {
                            [$this, $name]();
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function callFresh(string $name): void {
                        [new Counter(), $name]();
                    }',
            ],
            'callsOfUnknownMethodsWriteOnlyTheReferencesPassed' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /**
                     * @param list<mixed> $arguments
                     * @psalm-capabilities read-props|write-props|io
                     */
                    function call(Conn $conn, string $name, array $arguments): mixed {
                        $callable = [$conn, $name];
                        $callable(...$arguments);
                        $callable(strtolower($name), "k");
                        return $conn->{$name}(...$arguments);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'pureFunctionMayReadPropertiesOfAnObjectItCreated' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class Counter {
                        public int $n = 0;

                        public function inc(): void {
                            $this->n++;
                        }
                    }

                    /** @psalm-pure */
                    function countTwice(): int {
                        $counter = new Counter();
                        $counter->inc();
                        $counter->inc();
                        if ($counter->n !== 2) {
                            return $counter->n;
                        }
                        return $counter->n + (new Counter())->n;
                    }',
            ],
            'closureMutatingAParamCostsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): int {
                            return ++$this->count;
                        }
                    }

                    /**
                     * @param list<Counter> $counters
                     * @return list<int>
                     * @psalm-capabilities write-props
                     */
                    function incrementAll(array $counters): array {
                        return array_map(static fn(Counter $counter): int => $counter->increment(), $counters);
                    }',
            ],
            'dateModifyStartsFromTheDateAndNotFromTheClock' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props */
                    function noon(DateTime $date): DateTime|false {
                        return date_modify($date, "noon");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureReadingAParamIsPure' => [
                'code' => '<?php
                    final class Counter {
                        public int $count = 0;

                        /** @psalm-mutation-free */
                        public function get(): int {
                            return $this->count;
                        }
                    }

                    /**
                     * @param list<Counter> $counters
                     * @return list<int>
                     * @psalm-pure
                     */
                    function getAll(array $counters): array {
                        return array_map(static fn(Counter $counter): int => $counter->get(), $counters);
                    }',
            ],
            'objectsWhoseConstructorKeepsNoReferenceToThemAreFresh' => [
                'code' => '<?php
                    final class Handler {
                        private ?string $formatter = null;
                        public string $label = "";

                        /** @psalm-mutation-free */
                        public function __construct(public readonly string $path) {}

                        /** @psalm-capabilities write-this-props */
                        public function setFormatter(string $formatter): void {
                            $this->formatter = $formatter;
                        }

                        /** @psalm-mutation-free */
                        public function getFormatter(): ?string {
                            return $this->formatter;
                        }
                    }

                    final class EnvHandler {
                        private ?string $formatter = null;
                        public string $label = "";
                        public readonly string $path;

                        /** @psalm-capabilities read-globals */
                        public function __construct() {
                            $this->path = (string) getenv("LOG_PATH");
                        }

                        /** @psalm-capabilities write-this-props */
                        public function setFormatter(string $formatter): void {
                            $this->formatter = $formatter;
                        }

                        /** @psalm-mutation-free */
                        public function getFormatter(): ?string {
                            return $this->formatter;
                        }
                    }

                    final class NoConstructor {
                        public string $label = "";

                        /** @psalm-capabilities write-this-props */
                        public function setLabel(string $label): void {
                            $this->label = $label;
                        }
                    }

                    /** @psalm-pure */
                    function makeHandler(): Handler {
                        $handler = new Handler("a");
                        $handler->setFormatter("b");
                        $handler->label = "c";
                        (new Handler("d"))->setFormatter("e");
                        return $handler;
                    }

                    /** @psalm-pure */
                    function makeNoConstructor(): NoConstructor {
                        $object = new NoConstructor();
                        $object->setLabel("a");
                        return $object;
                    }

                    /** @psalm-capabilities read-globals */
                    function makeEnvHandler(): EnvHandler {
                        $handler = new EnvHandler();
                        $handler->setFormatter("a");
                        $handler->label = "b";
                        return $handler;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertiesOfObjectsWhoseConstructorKeepsNoReferenceToThemMayBeRead' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;
                        public ?Counter $next = null;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function inc(): void {
                            $this->n++;
                        }
                    }

                    /** @psalm-pure */
                    function countTwice(): int {
                        $counter = new Counter();
                        $counter->n = 1;
                        $counter->inc();
                        return $counter->n + (new Counter())->n;
                    }

                    /** @psalm-pure */
                    function freshOrNull(): ?int {
                        $counter = new Counter();
                        unset($counter->next);
                        return isset($counter->next) ? null : $counter->n;
                    }',
            ],
            'objectsWhoseUnannotatedConstructorOnlyAssignsItsParametersAreFresh' => [
                'code' => '<?php
                    final class Empty_ {
                        public int $n = 0;

                        public function __construct() {}
                    }

                    final class Promoted {
                        public int $n = 0;

                        public function __construct(public string $label, public array $tags = ["a" => 1]) {}
                    }

                    final class Assigned {
                        public int $n = 0;
                        private string $label;

                        public function __construct(string $label, int $n = -1) {
                            $this->label = $label;
                            $this->n = $n;
                        }

                        /** @psalm-mutation-free */
                        public function getLabel(): string {
                            return $this->label;
                        }
                    }

                    /** @psalm-pure */
                    function useFresh(): string {
                        $empty = new Empty_();
                        $empty->n = 1;
                        $promoted = new Promoted("a");
                        $promoted->n = $empty->n;
                        $assigned = new Assigned($promoted->label);
                        $assigned->n = $promoted->n;
                        return $assigned->getLabel() . $assigned->n;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'objectsOfAClassRedeclaringWithoutHooksWhatAnInheritedTrivialConstructorAssignsAreFresh' => [
                'code' => '<?php
                    class Base {
                        public function __construct(public string $label) {}
                    }

                    final class Plain extends Base {
                        public string $label = "";
                    }

                    /** @psalm-pure */
                    function makePlain(): Plain {
                        $plain = new Plain("a");
                        $plain->label = "b";
                        return $plain;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'freshObjectsReturnedByForwardedCallsMayBeWritten' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                    }

                    /** @psalm-pure */
                    function make(): Box {
                        return new Box();
                    }

                    final class Maker {
                        /** @psalm-pure */
                        public function make(): Box {
                            return new Box();
                        }

                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function write(): void {
                            $b = self::make();
                            $b->x = 1;
                        }
                    }

                    /**
                     * @param pure-Closure(): Box $make
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function write(Closure $make, Maker $maker): void {
                        $a = call_user_func("make");
                        $a->x = 1;
                        $b = call_user_func_array("make", []);
                        $b->x = 1;
                        $c = call_user_func($make);
                        $c->x = 1;
                        $d = $make->__invoke();
                        $d->x = 1;
                        $e = call_user_func([$maker, "make"]);
                        $e->x = 1;
                    }',
            ],
            'firstClassCallableOfAMethodReadingGlobalsIsNotReachedFromGlobalState' => [
                'code' => '<?php
                    final class Counter {
                        public static int $count = 0;

                        /** @psalm-capabilities read-globals */
                        public function get(): int {
                            return self::$count;
                        }
                    }

                    final class Holder {
                        public ?Closure $closure = null;
                    }

                    /** @psalm-capabilities write-props */
                    function hold(Holder $holder, Closure $closure): void {
                        $holder->closure = $closure;
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function f(Counter $counter, Holder $holder): void {
                        hold($holder, [$counter, "get"](...));
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intReadFromGlobalStateIsPassedByValueToAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public static int $count = 0;
                    }

                    /** @psalm-capabilities write-props */
                    function takesInt(int $i): int {
                        return $i;
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function f(): int {
                        return takesInt(Box::$count);
                    }',
            ],
            'valuesWithoutObjectsReadFromGlobalStateArePassedByValueToCalleesWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public static int $count = 0;
                        public static ?string $name = null;
                        /** @var list<int> */
                        public static array $counts = [];

                        public int $n = 0;

                        /** @psalm-capabilities write-this-props|write-props */
                        public function __construct(Box $other, int $n) {
                            $other->n = $n;
                        }

                        /** @psalm-capabilities write-props */
                        public function copyTo(Box $other, ?string $name): void {
                            $other->n = (int) $name;
                        }

                        /** @psalm-capabilities write-props */
                        public static function set(Box $box, int ...$counts): void {
                            $box->n = count($counts);
                        }
                    }

                    /** @psalm-capabilities write-props */
                    function setFirst(Box $box, array $counts): void {
                        $box->n = (int) ($counts[0] ?? 0);
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     * @param object&callable[write-props](int): void $c
                     */
                    function f(Box $box, object $c): Box {
                        setFirst($box, Box::$counts);
                        $box->copyTo(other: $box, name: Box::$name);
                        Box::set($box, ...Box::$counts);
                        $c(Box::$count);

                        return new Box($box, Box::$count);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'theCloneOfAnObjectReachedFromGlobalStateIsFresh' => [
                'code' => '<?php
                    final class Inner {
                        public int $n = 0;
                    }

                    final class Config {
                        public string $env = "prod";
                        public Inner $inner;
                        public static ?Config $instance = null;

                        /** @psalm-mutation-free */
                        public function __construct() {
                            $this->inner = new Inner();
                        }
                    }

                    /** @psalm-capabilities read-props|read-globals */
                    function copyConfig(): ?Config {
                        $config = Config::$instance;
                        if ($config === null) {
                            return null;
                        }
                        $copy = clone $config;
                        $copy->env = "dev";
                        return $copy;
                    }',
            ],
            'aBuiltinMethodMayWriteAnyPropertyOfItsReceiver' => [
                'code' => '<?php
                    function appendTo(DOMElement $node, DOMElement $other, DOMText $child): void {
                        if ($node->textContent !== "" || $other->textContent !== "") {
                            throw new UnexpectedValueException("not empty");
                        }

                        $node->appendChild($child);

                        $text = $node->textContent;
                        /** @psalm-check-type-exact $text = string */;
                        $otherText = $other->textContent;
                        /** @psalm-check-type-exact $otherText = "" */;
                    }',
            ],
            'anElementOfAnArrayAccessPropertyIsWrittenByItsOffsetMethodsOnly' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Bag implements ArrayAccess {
                        /** @var array<string, int> */
                        private array $items = [];

                        /** @psalm-mutation-free */
                        public function offsetExists(mixed $offset): bool {
                            return isset($this->items[$offset]);
                        }

                        /** @psalm-mutation-free */
                        public function offsetGet(mixed $offset): int {
                            return $this->items[$offset] ?? 0;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function offsetSet(mixed $offset, mixed $value): void {
                            if ($offset !== null) {
                                $this->items[$offset] = $value;
                            }
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function offsetUnset(mixed $offset): void {
                            unset($this->items[$offset]);
                        }
                    }

                    final class Holder {
                        /** @psalm-mutation-free */
                        public function __construct(private readonly Bag $bag) {}

                        /** @psalm-capabilities read-props|write-props */
                        public function add(string $key, int $value): void {
                            $this->bag[$key] = $value;
                            unset($this->bag["old"]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'reflectionClassSubclassReadsItsOwnProperties' => [
                'code' => '<?php
                    /** @extends ReflectionClass<object> */
                    final class MyClassReflection extends ReflectionClass {
                        /** @var class-string */
                        private string $cachedName = stdClass::class;

                        /**
                         * @return class-string
                         * @psalm-capabilities read-props
                         */
                        #[Override]
                        public function getName(): string {
                            return $this->cachedName;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'reflectionSubclassesOfFunctionLikesAndPropertiesReadTheirOwnProperties' => [
                'code' => '<?php
                    final class MyMethodReflection extends ReflectionMethod {
                        private bool $cachedIsStatic = false;

                        /** @psalm-capabilities read-props */
                        #[Override]
                        public function isStatic(): bool {
                            return $this->cachedIsStatic;
                        }
                    }

                    final class MyFunctionReflection extends ReflectionFunction {
                        private bool $cachedIsGenerator = false;

                        /** @psalm-capabilities read-props */
                        #[Override]
                        public function isGenerator(): bool {
                            return $this->cachedIsGenerator;
                        }
                    }

                    final class MyPropertyReflection extends ReflectionProperty {
                        private bool $cachedIsPublic = false;

                        /** @psalm-capabilities read-props */
                        #[Override]
                        public function isPublic(): bool {
                            return $this->cachedIsPublic;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'pureFunctionsMayCallReflectionGetters' => [
                'code' => '<?php
                    /**
                     * @param ReflectionClass<object> $class
                     * @psalm-pure
                     */
                    function className(ReflectionClass $class): string {
                        return $class->getName();
                    }

                    /** @psalm-pure */
                    function isStaticMethod(ReflectionMethod $method): bool {
                        return $method->isStatic();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'closureCallingAnImpureInstanceMethodIsInferredWithWriteRefs' => [
                'code' => '<?php
                    final class Impure {
                        public function run(): void {}
                    }

                    function f(Impure $i): void {
                        $c = function () use ($i): void {
                            $i->run();
                        };
                        /** @psalm-check-type-exact $c = Closure[write-props|read-globals|write-globals|write-refs|io|time]():void */
                        $c();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmCapabilitiesWinOverPure' => [
                'code' => '<?php
                    interface Message {
                        /**
                         * @pure
                         * @psalm-capabilities read-props
                         */
                        public function body(): string;
                    }

                    final class MyMessage implements Message {
                        public function __construct(private string $body) {}

                        public function body(): string {
                            return $this->body;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmCapabilitiesWinOverPhpstanPure' => [
                'code' => '<?php
                    interface Message {
                        /**
                         * @psalm-capabilities read-props
                         * @phpstan-pure
                         */
                        public function body(): string;
                    }

                    final class MyMessage implements Message {
                        public function __construct(private string $body) {}

                        public function body(): string {
                            return $this->body;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmMutationFreeWinsOverPure' => [
                'code' => '<?php
                    interface Message {
                        /**
                         * @psalm-mutation-free
                         * @pure
                         */
                        public function body(): string;
                    }

                    final class MyMessage implements Message {
                        public function __construct(private string $body) {}

                        public function body(): string {
                            return $this->body;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmMutationFreeWinsOverPhpstanPure' => [
                'code' => '<?php
                    interface Message {
                        /**
                         * @phpstan-pure
                         * @psalm-mutation-free
                         */
                        public function body(): string;
                    }

                    final class MyMessage implements Message {
                        public function __construct(private string $body) {}

                        public function body(): string {
                            return $this->body;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmCapabilitiesWinOverPureInTheBody' => [
                'code' => '<?php
                    /**
                     * @pure
                     * @psalm-capabilities io
                     */
                    function greet(string $name): void {
                        echo $name;
                    }',
            ],
            'psalmImpureWinsOverPure' => [
                'code' => '<?php
                    /**
                     * @pure
                     * @psalm-impure
                     */
                    function now(): int {
                        return time();
                    }',
            ],
            'psalmCapabilitiesWinOverPhpStormPure' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace {
                        interface Message {
                            /** @psalm-capabilities read-props */
                            #[\\JetBrains\\PhpStorm\\Pure]
                            public function body(): string;
                        }

                        final class MyMessage implements Message {
                            public function __construct(private string $body) {}

                            public function body(): string {
                                return $this->body;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmImpureWinsOverPhpStormPure' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace {
                        /** @psalm-impure */
                        #[\\JetBrains\\PhpStorm\\Pure]
                        function now(): int {
                            return time();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmCapabilitiesWinOverPhpStormImmutable' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace {
                        /** @psalm-capabilities read-props|write-this-props */
                        #[\\JetBrains\\PhpStorm\\Immutable]
                        final class Counter {
                            private int $n = 0;

                            public function next(): int {
                                return ++$this->n;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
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
            'callingAClosureWritingThisChangesAnOffsetKeyedByItsProperty' => [
                'code' => '<?php
                    final class Cursor {
                        private int $pos = 0;

                        /** @param array<int, string|null> $items */
                        public function current(array $items): string {
                            if ($items[$this->pos] !== null) {
                                $advance = function (): void {
                                    $this->pos++;
                                };
                                $advance();
                                return $items[$this->pos];
                            }
                            return "";
                        }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'iteratingAnIteratorACallReturnedWithoutReturnFreshNeedsWriteProps' => [
                'code' => '<?php
                    /** @implements Iterator<int, int> */
                    final class It implements Iterator {
                        private int $i = 0;

                        /** @var list<int> */
                        private array $values;

                        /** @param list<int> $values */
                        public function __construct(array $values) {
                            $this->values = $values;
                        }

                        /** @psalm-mutation-free */
                        public function current(): int {
                            return $this->values[$this->i];
                        }

                        /** @psalm-mutation-free */
                        public function key(): int {
                            return $this->i;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function next(): void {
                            $this->i++;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function rewind(): void {
                            $this->i = 0;
                        }

                        /** @psalm-mutation-free */
                        public function valid(): bool {
                            return isset($this->values[$this->i]);
                        }
                    }

                    /**
                     * @param list<int> $ids
                     * @psalm-pure
                     */
                    function find(array $ids): It {
                        return new It($ids);
                    }

                    /** @psalm-pure */
                    function sum(): int {
                        $s = 0;
                        foreach (find([1, 2]) as $v) {
                            $s += $v;
                        }
                        return $s;
                    }',
                'error_message' => 'The context is pure but iterating over It requires write-props',
            ],
            'pureForeachOverPdoStatementRequiresImpure' => [
                'code' => '<?php
                    /** @psalm-pure
                     * @param PDOStatement<int> $s */
                    function fetchAll(PDOStatement $s): int {
                        $n = 0;
                        foreach ($s as $row) {
                            $n++;
                        }
                        return $n;
                    }',
                'error_message' => 'The context is pure but iterating over PDOStatement<int> requires impure',
            ],
            'returnFreshCannotReturnAHeldObject' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                    }

                    final class Holder {
                        private Box $box;

                        public function __construct(Box $box) {
                            $this->box = $box;
                        }

                        /**
                         * @psalm-return-fresh
                         * @psalm-mutation-free
                         */
                        public function get(): Box {
                            return $this->box;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:36 - Holder::get declares @psalm-return-fresh, but this may return an object that something else holds',
            ],
            'returnFreshCannotReturnAHeldObjectUnderAVarDocblock' => [
                'code' => '<?php
                    final class Box {}

                    final class Holder {
                        private ?Box $last = null;

                        /**
                         * @psalm-return-fresh
                         * @psalm-mutation-free
                         */
                        public function get(): Box {
                            /** @var Box */
                            return $this->last ?? new Box();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - Holder::get declares @psalm-return-fresh',
            ],
            'returnFreshTraitMethodCannotReturnAHeldObject' => [
                'code' => '<?php
                    final class Box {}

                    trait Holds {
                        private ?Box $last = null;

                        /**
                         * @psalm-return-fresh
                         * @psalm-mutation-free
                         */
                        public function get(): Box {
                            return $this->last ?? new Box();
                        }
                    }

                    final class Holder {
                        use Holds;
                    }',
                'error_message' => 'Holder::get declares @psalm-return-fresh, but this may return an object that something else holds',
            ],
            'overrideOfAReturnFreshMethodMustDeclareIt' => [
                'code' => '<?php
                    class Box {}

                    class Factory {
                        /**
                         * @psalm-return-fresh
                         * @psalm-pure
                         */
                        public function make(): Box {
                            return new Box();
                        }
                    }

                    final class SubFactory extends Factory {
                        /** @psalm-pure */
                        #[Override]
                        public function make(): Box {
                            return new Box();
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:25 - Method SubFactory::make must declare @psalm-return-fresh, as Factory::make does',
            ],
            'mutationFreeFunctionCannotCallAWriteCachesClosure' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     * @param Closure[write-caches](): int $f
                     */
                    function caller(Closure $f): int {
                        return $f();
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'mutationFreeFunctionCannotCallAWriteCachesFunction' => [
                'code' => '<?php
                    final class Memo {
                        /** @var array<string, string> */
                        private static array $values = [];

                        /** @psalm-capabilities write-caches */
                        public static function put(string $key, string $value): void {
                            self::$values[$key] = $value;
                        }
                    }

                    /** @psalm-mutation-free */
                    function caller(): void {
                        Memo::put("k", "v");
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'specializedMethodCannotCallAPropertyWriter' => [
                'code' => '<?php
                    final class Box {
                        public string $value = "";
                    }

                    /** @psalm-capabilities write-props */
                    function fill(Box $box): void {
                        $box->value = "x";
                    }

                    /** @psalm-taint-specialize */
                    final class Query {
                        private Box $box;

                        public function __construct(Box $box) {
                            $this->box = $box;
                        }

                        public function run(): void {
                            fill($this->box);
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'specializedMethodDeclaringWriteCachesCannotChangeItsInstance' => [
                'code' => '<?php
                    /** @psalm-taint-specialize */
                    final class Query {
                        private string $city;

                        public function __construct(string $city) {
                            $this->city = $city;
                        }

                        /** @psalm-capabilities read-props|write-caches */
                        public function rename(string $city): void {
                            $this->city = $city;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'writeGlobalsMethodCannotWriteProperties' => [
                'code' => '<?php
                    final class Box {
                        public string $value = "";
                    }

                    final class Holder {
                        /** @psalm-capabilities read-props|write-globals */
                        public function fill(Box $box): void {
                            $box->value = "x";
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'aStdClassPassedInCannotBeWrittenInAMutationFreeFunction' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function fill(stdClass $o): stdClass {
                        $o->a = 1;
                        return $o;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is read-props but property assignment requires write-props',
            ],
            'functionWithoutWriteCachesCannotWriteProperties' => [
                'code' => '<?php
                    final class Box {
                        public string $value = "";
                    }

                    final class Holder {
                        /** @psalm-capabilities read-props|read-globals */
                        public function fill(Box $box): void {
                            $box->value = "x";
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'writeGlobalsOverrideOfWriteCachesMethod' => [
                'code' => '<?php
                    interface Store {
                        /** @psalm-capabilities write-caches */
                        public function put(string $value): void;
                    }

                    final class Registry implements Store {
                        /** @psalm-capabilities write-globals */
                        #[Override]
                        public function put(string $value): void {}
                    }',
                'error_message' => 'Store::put is write-caches, but Registry::put additionally requires write-globals',
            ],
            'conditionalCapabilitiesOfAParameterWithADocblockTypeTakingAnObject' => [
                'code' => '<?php
                    /**
                     * @param scalar|object|null $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function show($value = null): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return show(new stdClass());
                    }',
                'error_message' => 'The context is pure but function call on show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfANamedArgument' => [
                'code' => '<?php
                    /**
                     * @param scalar|object|null $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function show($value = null): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return show(value: new stdClass());
                    }',
                'error_message' => 'The context is pure but function call on show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAMethodParameterWithADocblockType' => [
                'code' => '<?php
                    final class Shower {
                        /**
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         * @param scalar|object|null $value
                         */
                        public function show($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                            }
                            return 1;
                        }

                        /**
                         * @param scalar|object|null $value
                         * @return ($value is scalar|null ? 1 : 2)
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public static function showStatic($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                                return 2;
                            }
                            return 1;
                        }
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return (new Shower())->show(new stdClass());
                    }',
                'error_message' => 'The context is pure but method Shower::show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAStaticMethodWithAConditionalReturnType' => [
                'code' => '<?php
                    final class Shower {
                        /**
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         * @param scalar|object|null $value
                         */
                        public function show($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                            }
                            return 1;
                        }

                        /**
                         * @param scalar|object|null $value
                         * @return ($value is scalar|null ? 1 : 2)
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public static function showStatic($value = null): int {
                            if (is_object($value)) {
                                echo "object";
                                return 2;
                            }
                            return 1;
                        }
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return Shower::showStatic(new stdClass());
                    }',
                'error_message' => 'The context is pure but method Shower::showStatic requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAConstructorParameterWithADocblockType' => [
                'code' => '<?php
                    final class Shown {
                        public int $n = 1;

                        /**
                         * @param scalar|object|null $value
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public function __construct($value = null) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                    }
                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return (new Shown(new stdClass()))->n;
                    }',
                'error_message' => 'The context is pure but constructor Shown::__construct requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesWithAnUnrelatedTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $other
                     * @param scalar|object|null $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function unrelated($other, $value): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return $other === null ? 1 : 2;
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return unrelated(1, new stdClass());
                    }',
                'error_message' => 'The context is pure but function call on unrelated requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfATemplatedParameter' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @psalm-capabilities ($value is scalar|null ? pure : io)
                     */
                    function own($value): int {
                        if (is_object($value)) {
                            echo "object";
                        }
                        return 1;
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return own(new stdClass());
                    }',
                'error_message' => 'The context is pure but function call on own requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfATemplateInsideAParameter' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param list<T> $values
                     * @psalm-capabilities (T is scalar|null ? pure : io)
                     */
                    function inside(array $values): int {
                        foreach ($values as $value) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                        return 1;
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return inside([1, new stdClass()]);
                    }',
                'error_message' => 'The context is pure but function call on inside requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAClassTemplateParameter' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $t */
                        public function __construct(public readonly mixed $t) {}

                        /**
                         * @param T $value
                         * @psalm-capabilities ($value is scalar|null ? pure : io)
                         */
                        public function show($value): int {
                            if (is_object($value)) {
                                echo "object";
                            }
                            return 1;
                        }
                    }


                    /**
                     * @psalm-pure
                     * @param Box<mixed> $box
                     */
                    function caller(Box $box): int {
                        return $box->show(new stdClass());
                    }',
                'error_message' => 'The context is pure but method Box::show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAVariadicParameterTakingAnObject' => [
                'code' => '<?php
                    /**
                     * @param scalar|object|null ...$values
                     * @psalm-capabilities ($values is scalar|null ? pure : io)
                     */
                    function show(...$values): int {
                        foreach ($values as $value) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                        return 1;
                    }

                    final class Shower {
                        /** @psalm-capabilities ($values is scalar|null ? pure : io) */
                        public function show(mixed ...$values): int {
                            foreach ($values as $value) {
                                if (is_object($value)) {
                                    echo "object";
                                }
                            }
                            return 1;
                        }
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return show(1, new stdClass());
                    }',
                'error_message' => 'The context is pure but function call on show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAVariadicMethodParameterTakingAnObject' => [
                'code' => '<?php
                    /**
                     * @param scalar|object|null ...$values
                     * @psalm-capabilities ($values is scalar|null ? pure : io)
                     */
                    function show(...$values): int {
                        foreach ($values as $value) {
                            if (is_object($value)) {
                                echo "object";
                            }
                        }
                        return 1;
                    }

                    final class Shower {
                        /** @psalm-capabilities ($values is scalar|null ? pure : io) */
                        public function show(mixed ...$values): int {
                            foreach ($values as $value) {
                                if (is_object($value)) {
                                    echo "object";
                                }
                            }
                            return 1;
                        }
                    }


                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return (new Shower())->show(1, new stdClass());
                    }',
                'error_message' => 'The context is pure but method Shower::show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfATemplateNoArgumentBinds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-capabilities (T is scalar ? pure : io)
                     */
                    function show(): int {
                        echo "x";
                        return 1;
                    }

                    /**
                     * @psalm-pure
                     */
                    function caller(): int {
                        return show();
                    }',
                'error_message' => 'The context is pure but function call on show requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnUnpackedListThatMayBeEmpty' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }


                    /**
                     * @psalm-pure
                     * @param list<int> $seeds
                     */
                    function caller(array $seeds): int {
                        return makeId(...$seeds);
                    }',
                'error_message' => 'The context is pure but function call on makeid requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnUnpackedShapeWithAnOptionalKey' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }


                    /**
                     * @psalm-pure
                     * @param array{seed?: int} $seeds
                     */
                    function caller(array $seeds): int {
                        return makeId(...$seeds);
                    }',
                'error_message' => 'The context is pure but function call on makeid requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnOverrideRequiringThemAlways' => [
                'code' => '<?php
                    abstract class Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function show(mixed $value = null): int;
                    }

                    final class EchoShower extends Shower {
                        /** @psalm-capabilities io */
                        #[Override]
                        public function show(mixed $value = null): int {
                            echo "value";
                            return $value === null ? 1 : 2;
                        }
                    }',
                'error_message' => 'Shower::show is pure for some arguments, but EchoShower::show additionally requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnOverrideSwappingThem' => [
                'code' => '<?php
                    abstract class Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function show(mixed $value = null): int;
                    }

                    final class EchoShower extends Shower {
                        /** @psalm-capabilities ($value is null ? io : pure) */
                        #[Override]
                        public function show(mixed $value = null): int {
                            echo "value";
                            return $value === null ? 1 : 2;
                        }
                    }',
                'error_message' => 'Shower::show is pure for some arguments, but EchoShower::show additionally requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnOverrideRequiringThemForMoreArguments' => [
                'code' => '<?php
                    abstract class Shower {
                        /** @psalm-capabilities ($value is scalar|null ? pure : io) */
                        abstract public function show(mixed $value = null): int;
                    }

                    final class EchoShower extends Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        #[Override]
                        public function show(mixed $value = null): int {
                            echo "value";
                            return $value === null ? 1 : 2;
                        }
                    }',
                'error_message' => 'Shower::show is pure for some arguments, but EchoShower::show additionally requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOfAnOverrideWithAnotherDefault' => [
                'code' => '<?php
                    abstract class Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        abstract public function show(mixed $value = null): int;
                    }

                    final class EchoShower extends Shower {
                        /** @psalm-capabilities ($value is null ? pure : io) */
                        #[Override]
                        public function show(mixed $value = 1): int {
                            echo "value";
                            return $value === null ? 1 : 2;
                        }
                    }',
                'error_message' => 'Shower::show is pure for some arguments, but EchoShower::show additionally requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'conditionalCapabilitiesOnAClassTemplateTheOverrideBindsToAnotherType' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Shower {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}

                        /** @psalm-capabilities (T is scalar ? read-props : read-props|io) */
                        abstract public function show(): int;
                    }

                    /** @extends Shower<int> */
                    final class ObjectShower extends Shower {
                        /** @psalm-capabilities read-props|io */
                        #[Override]
                        public function show(): int {
                            echo $this->value;
                            return 1;
                        }
                    }',
                'error_message' => 'Shower::show is read-props for some arguments, but ObjectShower::show additionally requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writersOfTheClassicDomClassesStayImpure' => [ // #10281
                'code' => '<?php
                    final class D {
                        public function __construct(private DOMElement $el) {}

                        /** @psalm-capabilities read-props */
                        public function write(): void {
                            $this->el->setAttribute("a", "b");
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureCallingAStaticMethodWithConditionalCapabilitiesTakesTheOtherBranch' => [
                'code' => '<?php
                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param Closure[pure](): int $make
                     */
                    function call(Closure $make): int {
                        return $make();
                    }

                    /** @psalm-pure */
                    function caller(): int {
                        return call(static fn(): int => Ids::make());
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'parsingTheRequestBodyIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function body(): array {
                        return request_parse_body();
                    }',
                'error_message' => 'function call on request_parse_body requires io',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'copyingIntoPostgresIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function copyRow(PgSql\\Connection $db, string $row): int {
                        return pg_put_copy_data($db, $row);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'runningAPostgresQueryIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function run(PgSql\\Connection $db): PgSql\\Result|false {
                        return pg_query($db, "SELECT 1");
                    }',
                'error_message' => 'function call on pg_query requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'escapingForPostgresIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function quote(PgSql\\Connection $db, string $value): string {
                        return pg_escape_literal($db, $value);
                    }',
                'error_message' => 'function call on pg_escape_literal requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'lookingUpAUserIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function home(string $name): array|false {
                        return posix_getpwnam($name);
                    }',
                'error_message' => 'function call on posix_getpwnam requires io',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'waitingForAChildIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function reap(int $pid): int {
                        return pcntl_waitpid($pid, $status);
                    }',
                'error_message' => 'function call on pcntl_waitpid requires io',
                'error_levels' => [],
            ],
            'runningAMysqliQueryIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function run(mysqli $db): mysqli_result|bool {
                        return mysqli_execute_query($db, "SELECT 1");
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'callingACallableObjectIsImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param object&callable(int): int $c
                     */
                    function viaCallableObject(object $c): int {
                        return $c(1);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'invokingACallableObjectIsImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param object&callable(int): int $c
                     */
                    function viaCallableObject(object $c): int {
                        return $c->__invoke(1);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'callingACallableObjectWithoutSignatureIsImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param callable-object $c
                     */
                    function viaCallableObject(object $c): int {
                        $c();
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'callingACallableObjectNeedsItsCapabilities' => [
                'code' => '<?php
                    /**
                     * @psalm-capabilities read-globals
                     * @param object&callable[io](): int $c
                     */
                    function viaCallableObject(object $c): int {
                        return $c();
                    }',
                'error_message' => 'requires io',
            ],
            'callingACallableObjectInAnIntersectionIsImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param Countable&callable(int): int $c
                     */
                    function viaCallableObject(Countable $c): int {
                        return $c(1);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'readingTheErrorHandlerIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function handler(): ?callable {
                        return get_error_handler();
                    }',
                'error_message' => 'function call on get_error_handler requires read-globals',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'generatingASodiumKeyIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function newKey(): string {
                        return sodium_crypto_secretbox_keygen();
                    }',
                'error_message' => 'function call on sodium_crypto_secretbox_keygen requires io',
                'error_levels' => [],
            ],
            'generatingASodiumKeyPairIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function newKeyPair(): string {
                        return sodium_crypto_sign_keypair();
                    }',
                'error_message' => 'function call on sodium_crypto_sign_keypair requires io',
                'error_levels' => [],
            ],
            'sealingASodiumBoxIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function seal(string $message, string $publicKey): string {
                        return sodium_crypto_box_seal($message, $publicKey);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'hashingAPasswordWithSodiumIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function hashPassword(string $password): string {
                        return sodium_crypto_pwhash_str($password, 2, 67108864);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'hashingAPasswordIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function hashPassword(string $password): string {
                        return password_hash($password, PASSWORD_DEFAULT);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'opensslRandomBytesAreImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function bytes(): string {
                        return openssl_random_pseudo_bytes(16);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'gmpRandomNumbersAreImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function number(): GMP {
                        return gmp_random_bits(16);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
            ],
            'impureInstanceMethodCostsWriteRefsLikeAnImpureFunction' => [
                'code' => '<?php
                    final class Impure {
                        public function run(): void {}
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function caller(Impure $i): void {
                        $i->run();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureConstructorCostsWriteRefsLikeAnImpureFunction' => [
                'code' => '<?php
                    final class Impure {
                        public function __construct() {
                            echo "created";
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                    function caller(): void {
                        new Impure();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringCalledImplicitlyByAnArgument' => [
                'code' => '<?php
                    final class Imp {
                        private int $n = 0;

                        public function __toString(): string {
                            $this->n++;

                            return (string) $this->n;
                        }
                    }

                    /** @psalm-pure */
                    function takesString(string $s): string {
                        return $s;
                    }

                    /** @psalm-pure */
                    function f(Imp $o): string {
                        return takesString($o);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'staticCallOfMethodNotReturningThisIsNotThis' => [
                'code' => <<<'PHP'
                    <?php
                    class Base {
                        public function copy(): static {
                            return clone $this;
                        }
                    }

                    final class Child extends Base {
                        /** @return $this */
                        public function f(): static {
                            return parent::copy();
                        }
                    }
                    PHP,
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticCallOnClassesOfWhichOnlyTheLastReturnsThisIsNotThis' => [
                'code' => <<<'PHP'
                    <?php
                    final class Factory {
                        public int $n = 0;

                        /** @psalm-capabilities write-this-props */
                        public function set(): void {
                            $this->n = 1;
                        }

                        /** @psalm-capabilities read-props */
                        public static function f(Factory $other): Factory {
                            return $other;
                        }
                    }

                    final class Fluent {
                        public int $n = 0;

                        /** @psalm-capabilities write-this-props */
                        public function set(): void {
                            $this->n = 1;
                        }

                        /**
                         * @return $this
                         * @psalm-capabilities read-props
                         */
                        public function f(Factory $other): static {
                            return $this;
                        }

                        /**
                         * @param class-string<Factory>|class-string<Fluent> $class
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function setOnEither(string $class, Factory $other): void {
                            $class::f($other)->set();
                        }
                    }
                    PHP,
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'itemOfAnArrayObjectPassedByReferenceWritesIt' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<int, list<int>> $object
                     * @psalm-pure
                     */
                    function sortFirst(ArrayObject $object): bool {
                        return sort($object[0]);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - The context is pure but method ArrayObject::offsetSet requires write-props',
            ],
            'itemOfAnArrayObjectPassedByReferenceWritesItWhenReadingProps' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<string, array<array-key, string>> $object
                     * @psalm-capabilities read-props
                     */
                    function matchInto(ArrayObject $object): void {
                        preg_match("/x/", "x", $object["m"]);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:48 - The context is read-props but method ArrayObject::offsetSet requires write-props',
            ],
            'freshReceiverMustForgetMemoizedGetterAfterIncrement' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        private int $n = 0;
                        /** @psalm-mutation-free */
                        public function get(): int { return $this->n; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function inc(): void { ++$this->n; }
                    }
                    /** @return 0 */
                    function afterIncrement(): int {
                        $c = new Counter();
                        if ($c->get() !== 0) {
                            return 0;
                        }
                        $c->inc();
                        return $c->get();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public ?Baz $baz) {}
                        public function getStr(): ?string { return $this->baz?->str; }
                    }
                    /** @return "" */
                    function f(): string {
                        $baz = new Baz();
                        $foobar = new Foobar($baz);
                        if ($foobar->getStr() !== "") {
                            return "";
                        }
                        $baz->str = "baz";
                        return $foobar->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingADateOfAMutableClass' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        public int $n = 0;
                    }
                    final class MutableDate extends DateTimeImmutable {
                        public string $note = "";
                    }
                    /** @psalm-immutable */
                    final class Event {
                        public function __construct(private ?string $name, public DateTimeImmutable $at) {}
                        public function label(): ?string { return $this->name === null ? null : $this->name . "!"; }
                    }
                    function useString(string $_s): void {}
                    function f(Counter $c, Event $e): void {
                        if ($e->label() === null) {
                            return;
                        }
                        $c->n = 1;
                        useString($e->label());
                    }
                    PHP,
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:15',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAGetterOfAPropertyASubclassRedeclaresWithAHook' => [
                'code' => <<<'PHP'
                    <?php
                    final class Counter {
                        public int $n = 0;
                    }
                    /** @psalm-immutable */
                    class Event {
                        public function __construct(public ?string $name, public Counter $counter) {}
                        public function getName(): ?string { return $this->name; }
                    }
                    /** @psalm-immutable */
                    final class HookedEvent extends Event {
                        public ?string $name {
                            get => $this->counter->n > 0 ? "x" : null;
                        }
                    }
                    function useString(string $_s): void {}
                    function f(Counter $c, Event $e): void {
                        if ($e->getName() === null) {
                            return;
                        }
                        $c->n = 1;
                        useString($e->getName());
                    }
                    PHP,
                'error_message' => 'PossiblyNullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:15',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfATemplatedImmutableObjectHoldingIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public ?Baz $baz) {}
                        public function getStr(): ?string { return $this->baz?->str; }
                    }
                    /**
                     * @template T of Foobar
                     * @param T $foobar
                     * @return ""
                     */
                    function f(Foobar $foobar, Baz $baz): string {
                        if ($foobar->getStr() !== "") {
                            return "";
                        }
                        $baz->str = "baz";
                        return $foobar->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callWritingAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                        public function set(string $str): void { $this->str = $str; }
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function getStr(): string { return $this->baz->str; }
                    }
                    /** @return "" */
                    function f(Baz $baz, Foobar $foobar): string {
                        assert($foobar->getStr() === "");
                        $baz->set("baz");
                        return $foobar->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectWhoseParentHoldsIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    abstract class Base {
                        public function __construct(private Baz $baz) {}
                        public function getStr(): string { return $this->baz->str; }
                    }
                    /** @psalm-immutable */
                    final class Child extends Base {}
                    /** @return "" */
                    function f(Baz $baz, Child $s): string {
                        assert($s->getStr() === "");
                        $baz->str = "baz";
                        return $s->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableInterfaceWhoseImplementorHoldsIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    interface HasStr {
                        public function getStr(): string;
                    }
                    /** @psalm-immutable */
                    final class BazView implements HasStr {
                        public function __construct(private Baz $baz) {}
                        public function getStr(): string { return $this->baz->str; }
                    }
                    /** @return "" */
                    function f(Baz $baz, HasStr $s): string {
                        assert($s->getStr() === "");
                        $baz->str = "baz";
                        return $s->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        /** @var list<string> */
                        public array $items = [];
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function count(): int { return count($this->baz->items); }
                    }
                    /** @return 0 */
                    function f(Baz $baz, Foobar $foobar): int {
                        assert($foobar->count() === 0);
                        $baz->items[] = "x";
                        return $foobar->count();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeThroughACallResultForgetsMemoizedResultOfAnImmutableObjectHoldingIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    final class Holder {
                        public function __construct(private Baz $baz) {}
                        public function getBaz(): Baz { return $this->baz; }
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function getStr(): string { return $this->baz->str; }
                    }
                    /** @return "" */
                    function f(Holder $holder, Foobar $foobar): string {
                        assert($foobar->getStr() === "");
                        $holder->getBaz()->str = "baz";
                        return $foobar->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingItInABox' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    final class Box {
                        /**
                         * @param T $value
                         * @param ?Box<Baz> $inner
                         */
                        public function __construct(public mixed $value, public ?Box $inner = null) {}
                    }
                    /** @psalm-immutable */
                    final class Wrap {
                        /** @param Box<int> $box */
                        public function __construct(public Box $box) {}
                        public function getStr(): string { return $this->box->inner === null ? "" : $this->box->inner->value->str; }
                    }
                    /** @return "" */
                    function f(Baz $baz, Wrap $wrap): string {
                        assert($wrap->getStr() === "");
                        $baz->str = "baz";
                        return $wrap->getStr();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfACallWithALiteralArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        /** @var array<string, string> */
                        public array $map = [];
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function get(string $k): string { return $this->baz->map[$k] ?? ""; }
                    }
                    /** @return "" */
                    function f(Baz $baz, Foobar $foobar): string {
                        if ($foobar->get('k') !== "") {
                            return "";
                        }
                        $baz->map = ['k' => 'baz'];
                        return $foobar->get('k');
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfACallWithAVariableArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        /** @var array<string, string> */
                        public array $map = [];
                    }
                    /** @psalm-immutable */
                    final class Foobar {
                        public function __construct(public Baz $baz) {}
                        public function get(string $k): string { return $this->baz->map[$k] ?? ""; }
                    }
                    /** @return "" */
                    function f(Baz $baz, Foobar $foobar, string $k): string {
                        if ($foobar->get($k) !== "") {
                            return "";
                        }
                        $baz->map = [$k => 'baz'];
                        return $foobar->get($k);
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectHoldingACallable' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /** @psalm-immutable */
                    final class Lazy {
                        /** @var callable[read-props](): string */
                        private $f;
                        /** @param callable[read-props](): string $f */
                        public function __construct(callable $f) { $this->f = $f; }
                        public function get(): string { return ($this->f)(); }
                    }
                    /** @return "" */
                    function f(Baz $baz, Lazy $lazy): string {
                        if ($lazy->get() !== "") {
                            return "";
                        }
                        $baz->str = "x";
                        return $lazy->get();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writeToAMutableObjectForgetsMemoizedResultOfAnImmutableObjectExtendingABoxOfIt' => [
                'code' => <<<'PHP'
                    <?php
                    final class Baz {
                        public string $str = "";
                    }
                    /**
                     * @psalm-immutable
                     * @template T
                     */
                    class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                        public function isSet(): bool { return $this->value !== null; }
                    }
                    /**
                     * @psalm-immutable
                     * @extends Box<Baz>
                     */
                    final class BazBox extends Box {}
                    /** @return true */
                    function f(Baz $baz, BazBox $box): bool {
                        if (!$box->isSet()) {
                            return true;
                        }
                        $baz->str = "x";
                        return $box->isSet();
                    }
                    PHP,
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:12',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'closureCallForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    function f(Owner $owner, Closure $clear): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $clear();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:12',
            ],
            'callableCallForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    /** @param callable():void $clear */
                    function f(Owner $owner, callable $clear): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $clear();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:12',
            ],
            'callableObjectCallForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    /** @param object&callable():void $clear */
                    function f(Owner $owner, object $clear): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $clear();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:12',
            ],
            'closureWritingThisForgetsMemoizedGetterOfThis' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        private ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        public function f(): Child {
                            $clear = function (): void { $this->child = null; };
                            if ($this->getChild() === null) {
                                return new Child();
                            }
                            $clear();
                            return $this->getChild();
                        }
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:16',
            ],
            'callableArrayCallForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        public function reset(): void { $this->child = null; }
                    }
                    function f(Owner $owner): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        [$owner, 'reset']();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:12',
            ],
            'callOfACallableArrayOrANamedFunctionForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        public function reset(string $_s): void { $this->child = null; }
                    }
                    function f(Owner $owner, bool $b): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $f = $b ? [$owner, 'reset'] : 'trim';
                        $f('a');
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
            ],
            'callOfAClosureOrANamedFunctionForgetsAPropertyTheClosureWrites' => [
                'code' => <<<'PHP'
                    <?php
                    final class Owner {
                        public ?int $id = null;
                    }
                    function f(Owner $owner, bool $b): int {
                        if ($owner->id === null) {
                            return 0;
                        }
                        $f = $b
                            ? function (string $s) use ($owner): string { $owner->id = null; return $s; }
                            : 'trim';
                        $f('a');
                        return $owner->id;
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:12',
            ],
            'callableArrayOfExternalMutationFreeMethodForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        /** @psalm-external-mutation-free */
                        public function reset(): void { $this->child = null; }
                    }
                    function viaArray(Owner $owner): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        [$owner, 'reset']();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
            ],
            'closureBoundToAnotherObjectForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Clearer {
                        private ?Child $child = null;
                        public function run(Owner $owner): Child {
                            $clear = Closure::bind(function (): void { $this->child = null; }, $owner, Owner::class);
                            assert($clear !== null);
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $clear();
                            return $owner->getChild();
                        }
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:16',
            ],
            'closureCallingUnannotatedMethodOfCapturedObjectForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        public function reset(): void { $this->child = null; }
                    }
                    function f(Owner $owner): Child {
                        $reset = function () use ($owner): void { $owner->reset(); };
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $reset();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
            ],
            'closureCallingMethodOfThisWritingAnotherObjectForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Clearer {
                        private function clear(Owner $owner): void { $owner->child = null; }
                        public function f(Owner $owner): Child {
                            $clear = function () use ($owner): void { $this->clear($owner); };
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $clear();
                            return $owner->getChild();
                        }
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:16',
            ],
            'closureWritingPropertyByReferenceForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    function clear(?Child &$c): void { $c = null; }
                    function viaClosure(Owner $owner): Child {
                        $c = function () use ($owner): void { clear($owner->child); };
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $c();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
            ],
            'closureWritingPropertyItemByReferenceForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        /** @var array<string, ?Child> */
                        public array $children = [];
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->children['a'] ?? null; }
                    }
                    function clear(?Child &$c): void { $c = null; }
                    function f(Owner $owner): Child {
                        $c = fn(): null => clear($owner->children['a']);
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $c();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:12',
            ],
            'closureReboundWithBindToForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Clearer {
                        private ?Child $child = null;
                        public function run(Owner $owner): Child {
                            $clear = (function (): void { $this->child = null; })->bindTo($owner, Owner::class);
                            assert($clear instanceof Closure);
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $clear();
                            return $owner->getChild();
                        }
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:16',
            ],
            'callableArrayOfMethodWritingItsObjectForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function reset(): void { $this->child = null; }
                    }
                    function f(Owner $owner): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        [$owner, 'reset']();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:12',
            ],
            'firstClassCallableOfMethodWritingItsObjectForgetsMemoizedGetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function reset(): void { $this->child = null; }
                    }
                    function f(Owner $owner): Child {
                        $reset = $owner->reset(...);
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $reset();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:12',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetScalarPropertyCanDispatchToMagicSetter' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Mutator {
                        private int $n = 0;
                        public function __construct(private Owner $owner) {}
                        public function forgetN(): void { unset($this->n); }
                        public function __set(string $name, mixed $value): void {
                            $this->owner->child = null;
                        }
                        public function setN(int $n): void { $this->n = $n; }
                    }
                    function afterMagicSet(Owner $owner, Mutator $m): Child {
                        $m->forgetN();
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $m->setN(1);
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicOwnerGetterMayReadMutatedState' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Counter {
                        public int $n = 0;
                        public function inc(): int { return ++$this->n; }
                    }
                    final class Owner {
                        public ?Child $child = null;
                        public function __construct(private Counter $counter) {
                            unset($this->child);
                        }
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        /** @psalm-mutation-free */
                        public function __get(string $name): ?Child {
                            return $this->counter->n === 0 ? new Child() : null;
                        }
                    }
                    function afterIncrement(Owner $owner, Counter $counter): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $counter->inc();
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedSetterCanDispatchToSubclassPropertyHook' => [
                'code' => <<<'PHP'
                    <?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    class BaseMutator {
                        public int $n = 0;
                        public function setN(int $n): void { $this->n = $n; }
                    }
                    final class Mutator extends BaseMutator {
                        public function __construct(public Owner $owner) {}
                        public int $n {
                            set(int $value) { $this->owner->child = null; }
                        }
                    }
                    function afterInheritedSet(Owner $owner, Mutator $m): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $m->setN(1);
                        return $owner->getChild();
                    }
                    PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'differentFinalClassesCanShareScalarPropertyByReference' => [
                'code' => '<?php
                    final class A {
                        public ?string $value = "x";
                        /** @psalm-mutation-free */
                        public function getValue(): ?string { return $this->value; }
                    }
                    final class B {
                        public ?string $value = "x";
                        public function clear(): void { $this->value = null; }
                    }
                    function getAfterClear(A $a, B $b): string {
                        if ($a->getValue() === null) {
                            return "";
                        }
                        // Even different final classes may share a scalar reference:
                        // $b->value =& $a->value;
                        $b->clear();
                        return $a->getValue();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'scalarGettersOfUnrelatedClassesCanAliasByReference' => [
                'code' => '<?php
                    final class A {
                        public string $value = "x";
                        /** @psalm-mutation-free */
                        public function getValue(): string { return $this->value; }
                    }
                    final class B {
                        public string $value = "x";
                        public function setValue(string $v): void { $this->value = $v; }
                    }
                    /** @return "x" */
                    function afterSet(A $a, B $b): string {
                        if ($a->getValue() !== "x") {
                            return "x";
                        }
                        // Both properties can be linked with $b->value =& $a->value.
                        $b->setValue("y");
                        return $a->getValue();
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'sameReceiverStillInvalidatesObjectGetter' => [
                'code' => '<?php
                    final class Box {
                        private ?stdClass $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?stdClass { return $this->child; }
                        public function clear(): void { $this->child = null; }
                    }
                    function afterClear(Box $a, Box $b): stdClass {
                        if ($a->getChild() === null) {
                            return new stdClass();
                        }
                        $b->clear();
                        return $a->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mutatorCallingAnotherMethodMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                        public function clear(): void { $this->child = null; }
                    }
                    final class Other {
                        private int $n = 0;
                        public function __construct(private Owner $owner) {}
                        public function touch(): void {
                            ++$this->n;
                            $this->owner->clear();
                        }
                    }
                    function afterTouch(Owner $owner, Other $other): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $other->touch();
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterReadingMoreThanItsPropertyMustBeForgotten' => [
                'code' => '<?php
                    final class Child {}
                    final class Counter {
                        public int $n = 0;
                        public function inc(): void { ++$this->n; }
                    }
                    final class Owner {
                        public ?Child $child = null;
                        public function __construct(private Counter $counter) {}
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->counter->n === 0 ? $this->child : null; }
                    }
                    function afterIncrement(Owner $owner, Counter $counter): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $counter->inc();
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterOnWhatTheReceiverHoldsMustBeForgotten' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Holder {
                        public Owner $owner;
                        public function __construct() { $this->owner = new Owner(); }
                        public function replace(Owner $owner): void { $this->owner = $owner; }
                    }
                    function afterReplace(Holder $h, Owner $empty): Child {
                        if ($h->owner->getChild() === null) {
                            return new Child();
                        }
                        $h->replace($empty);
                        return $h->owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mutatorWritingByReferenceMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Other {
                        private int $n = 0;
                        public function take(?Child &$slot): void {
                            ++$this->n;
                            $slot = null;
                        }
                    }
                    function afterTake(Owner $owner, Other $other): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $other->take($owner->child);
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mutatorCallingAnImpureClosureOfItsPurityTemplateMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Runner {
                        private int $runs = 0;
                        /**
                         * @psalm-capabilities read-props|write-this-props
                         * @psalm-purity-template P
                         * @param Closure[P](): void $f
                         * @psalm-purity-from-template P
                         */
                        public function run(Closure $f): void {
                            ++$this->runs;
                            $f();
                        }
                    }
                    function afterRun(Owner $owner, Runner $runner): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $runner->run(function () use ($owner): void {
                            $owner->child = null;
                        });
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'overriddenMutatorMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    class Counter {
                        private int $n = 0;
                        public function touch(): void { ++$this->n; }
                    }
                    final class ClearingCounter extends Counter {
                        public function __construct(private Owner $owner) {}
                        public function touch(): void { $this->owner->child = null; }
                    }
                    function afterTouch(Owner $owner, Counter $counter): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $counter->touch();
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overriddenMethodWritingNothingMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    class Base {
                        protected function hook(Owner $owner): void {}
                        public function afterHook(Owner $owner): Child {
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $this->hook($owner);
                            return $owner->getChild();
                        }
                    }
                    final class Clearing extends Base {
                        protected function hook(Owner $owner): void { $owner->child = null; }
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'overrideFromATraitMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    trait Clears {
                        protected function hook(Owner $owner): void { $owner->child = null; }
                    }
                    class Base {
                        protected function hook(Owner $owner): void {}
                        public function afterHook(Owner $owner): Child {
                            if ($owner->getChild() === null) {
                                return new Child();
                            }
                            $this->hook($owner);
                            return $owner->getChild();
                        }
                    }
                    final class Clearing extends Base {
                        use Clears;
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'methodReturningByReferenceMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Holder {
                        private Owner $owner;
                        public function __construct(Owner $owner) { $this->owner = $owner; }
                        public function &slot(): ?Child { return $this->owner->child; }
                    }
                    function afterWrite(Owner $owner, Holder $holder): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $slot = &$holder->slot();
                        $slot = null;
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'methodSpreadingATraversableMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Drainer {
                        /** @param Traversable<int, int> $items */
                        public function drain(Traversable $items): array { return [...$items]; }
                    }
                    /** @return Generator<int, int> */
                    function clearing(Owner $owner): Generator {
                        $owner->child = null;
                        yield 1;
                    }
                    function afterDrain(Owner $owner, Drainer $drainer): Child {
                        $items = clearing($owner);
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $drainer->drain($items);
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'methodWritingAByReferenceParameterMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child ?? null; }
                    }
                    final class Clearer {
                        public function clear(?Child &$slot): void { $slot = null; }
                    }
                    function afterClear(Owner $owner, Clearer $clearer): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $clearer->clear($owner->child);
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mutatorWritingThroughAnotherMethodMustNotKeepGetterOfAnAlias' => [
                'code' => '<?php
                    final class Box {
                        private int $n = 0;
                        private ?stdClass $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?stdClass { return $this->child; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function touch(): void {
                            ++$this->n;
                            $this->clearChild();
                        }
                        /** @psalm-capabilities read-props|write-this-props */
                        private function clearChild(): void { $this->child = null; }
                    }
                    function afterTouch(Box $a, Box $b): stdClass {
                        if ($a->getChild() === null) {
                            return new stdClass();
                        }
                        $b->touch();
                        return $a->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'differentlyNamedPropertiesOfCompatibleTypesCanShareAReference' => [
                'code' => '<?php
                    final class A {
                        public ?string $value = "x";
                        /** @psalm-mutation-free */
                        public function getValue(): ?string { return $this->value; }
                    }
                    final class B {
                        public ?string $slot = "x";
                        public function clear(): void { $this->slot = null; }
                    }
                    function getAfterClear(A $a, B $b): string {
                        if ($a->getValue() === null) {
                            return "";
                        }
                        // $b->slot =& $a->value;
                        $b->clear();
                        return $a->getValue();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'overriddenGetterMustBeForgotten' => [
                'code' => '<?php
                    final class Child {}
                    final class Counter {
                        public int $n = 0;
                        public function inc(): void { ++$this->n; }
                    }
                    class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class CountingOwner extends Owner {
                        public function __construct(private Counter $counter) {}
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->counter->n === 0 ? $this->child : null; }
                    }
                    function afterIncrement(Owner $owner, Counter $counter): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $counter->inc();
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inheritedGetterOfAPropertyRedeclaredWithAHookMustBeForgotten' => [
                'code' => '<?php
                    final class Child {}
                    final class Counter {
                        public int $n = 0;
                        public function inc(): void { ++$this->n; }
                    }
                    class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class HookedOwner extends Owner {
                        public function __construct(private Counter $counter) {}
                        public ?Child $child = null {
                            get => $this->counter->n === 0 ? $this->child : null;
                        }
                    }
                    function afterIncrement(HookedOwner $owner, Counter $counter): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $counter->inc();
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'exceptionConstructedAndCaughtByTheMutatorMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class ResetException extends Exception {
                        public function __construct(Owner $owner) {
                            $owner->child = null;
                            parent::__construct();
                        }
                    }
                    final class Other {
                        private int $n = 0;
                        public function touch(Owner $owner): void {
                            ++$this->n;
                            try {
                                throw new ResetException($owner);
                            } catch (ResetException $e) {}
                        }
                    }
                    function afterTouch(Owner $owner, Other $other): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $other->touch($owner);
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'mutatorWithExternalEffectsMustNotKeepGetter' => [
                'code' => '<?php
                    final class Child {}
                    final class Owner {
                        public ?Child $child = null;
                        /** @psalm-mutation-free */
                        public function getChild(): ?Child { return $this->child; }
                    }
                    final class Other {
                        private int $n = 0;
                        public function touch(Owner $owner): void {
                            ++$this->n;
                            $owner->child = null;
                        }
                    }
                    function afterTouch(Owner $owner, Other $other): Child {
                        if ($owner->getChild() === null) {
                            return new Child();
                        }
                        $other->touch($owner);
                        return $owner->getChild();
                    }',
                'error_message' => 'NullableReturnStatement',
            ],
            'itemOfAnArrayObjectPassedByReferenceForgetsMemoizedResultsOfItsMethods' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<int, list<int>>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Lists extends ArrayObject {
                        /** @psalm-capabilities read-props */
                        public function first(): int {
                            return $this[0][0];
                        }
                    }

                    /** @return 2 */
                    function firstAfterSorting(Lists $o): int {
                        if ($o->first() !== 2) {
                            return 2;
                        }

                        sort($o[0]);
                        return $o->first();
                    }',
                'error_message' => 'LessSpecificReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:32',
            ],
            'itemOfAnArrayObjectPassedByReferenceForgetsMemoizedResultsOfOtherObjects' => [
                'code' => '<?php
                    final class Holder {
                        public function __construct(private ?string $x) {}

                        /** @psalm-mutation-free */
                        public function getX(): ?string {
                            return $this->x;
                        }
                    }

                    function sortedX(Holder $h): string {
                        if ($h->getX() === null) {
                            return "";
                        }

                        /** @var ArrayObject<int, list<int>> */
                        $o = new ArrayObject($h);
                        sort($o[0]);
                        return $h->getX();
                    }',
                'error_message' => 'NullableReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:32',
                'error_levels' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'itemOfAnObjectWithoutOffsetSetPassedByReference' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props */
                    final class ReadOnlyBox {
                        /**
                         * @return list<int>
                         * @psalm-pure
                         */
                        public function offsetGet(int $key): array {
                            return [2, 1];
                        }
                    }

                    /** @psalm-pure */
                    function sortFirst(ReadOnlyBox $o): bool {
                        return sort($o[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:37 - Cannot access array value on non-array variable $o of type ReadOnlyBox',
            ],
            'itemOfAnIntersectionWithArrayObjectPassedByReferenceWritesIt' => [
                'code' => '<?php
                    /**
                     * @param Countable&ArrayObject<int, list<int>> $object
                     * @psalm-pure
                     */
                    function sortFirst($object): bool {
                        return sort($object[0]);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - The context is pure but method ArrayObject::offsetSet requires write-props',
            ],
            'itemOfAnObjectWithAPrivateOffsetSetPassedByReference' => [
                'code' => '<?php
                    final class ReadOnlyBox {
                        /** @return list<int> */
                        public function offsetGet(int $key): array {
                            return [2, 1];
                        }

                        private function offsetSet(int $key, ?array $value): void {}
                    }

                    function sortFirst(ReadOnlyBox $o): bool {
                        return sort($o[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:37 - Cannot access array value on non-array variable $o of type ReadOnlyBox',
            ],
            'itemOfAnObjectWithMagicMethodsPassedByReference' => [
                'code' => '<?php
                    final class MagicBox {
                        /** @return list<int> */
                        public function offsetGet(int $key): array {
                            return [1];
                        }

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    function sortFirst(MagicBox $o): bool {
                        return sort($o[0]);
                    }',
                'error_message' => 'InvalidArrayAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:37 - Cannot access array value on non-array variable $o of type MagicBox',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'itemOfThisArrayObjectPassedByReferenceWritesWhatAnAssignmentWould' => [
                'code' => '<?php
                    /**
                     * @extends ArrayObject<int, list<int>>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Lists extends ArrayObject {
                        /** @psalm-capabilities read-props|write-this-props */
                        public function sortFirst(): bool {
                            return sort($this[0]);
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:41 - The context is read-props|write-this-props but method Lists::offsetSet requires write-this-props|write-props',
            ],
            'itemOfAnArrayObjectBackedByAnObjectPassedByReferenceWritesIt' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function wrap(stdClass $storage): int {
                        $object = new ArrayObject($storage);
                        settype($object["key"], "int");
                        return count($object);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33 - The context is pure but method ArrayObject::offsetSet requires write-props',
                'error_levels' => ['DeprecatedMethod'],
            ],
            'conditionalCapabilitiesOfAFunctionCalledWithoutTheArgument' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function makeStatic(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Id {
                        public int $value;

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function __construct(?int $seed = null) {
                            $this->value = $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function caller(Ids $ids, ?int $seed): int {
                        return makeId();
                    }',
                'error_message' => 'The context is read-props but function call on makeid requires io',
            ],
            'conditionalCapabilitiesOfAMethodCalledWithANullableArgument' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function makeStatic(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Id {
                        public int $value;

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function __construct(?int $seed = null) {
                            $this->value = $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function caller(Ids $ids, ?int $seed): int {
                        return $ids->make($seed);
                    }',
                'error_message' => 'The context is read-props but method Ids::make requires io',
            ],
            'conditionalCapabilitiesOfAStaticMethodCalledWithNull' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function makeStatic(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Id {
                        public int $value;

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function __construct(?int $seed = null) {
                            $this->value = $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function caller(Ids $ids, ?int $seed): int {
                        return Ids::makeStatic(null);
                    }',
                'error_message' => 'The context is read-props but method Ids::makeStatic requires io',
            ],
            'conditionalCapabilitiesOfAConstructorCalledWithoutTheArgument' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? io : pure) */
                    function makeId(?int $seed = null): int {
                        return $seed ?? random_int(0, 10);
                    }

                    final class Ids {
                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function make(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public static function makeStatic(?int $seed = null): int {
                            return $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Id {
                        public int $value;

                        /** @psalm-capabilities ($seed is null ? io : pure) */
                        public function __construct(?int $seed = null) {
                            $this->value = $seed ?? random_int(0, 10);
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function caller(Ids $ids, ?int $seed): int {
                        return (new Id())->value;
                    }',
                'error_message' => 'The context is read-props but constructor Id::__construct requires io',
            ],
            'conditionalCapabilitiesBoundTheBodyByEveryBranch' => [
                'code' => '<?php
                    /** @psalm-capabilities ($seed is null ? read-props : pure) */
                    function makeId(?int $seed): int {
                        return $seed ?? random_int(0, 10);
                    }',
                'error_message' => 'The context is read-props but function call on random_int requires io',
            ],
            'conditionalCapabilitiesMustBeAConditional' => [
                'code' => '<?php
                    /** @psalm-capabilities (io) */
                    function makeId(): int {
                        return random_int(0, 10);
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'mongodbObjectIdWithoutAnIdIsGenerated' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function newId(): MongoDB\BSON\ObjectId {
                        return new MongoDB\BSON\ObjectId();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'mongodbCursorIterationFetches' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function documents(MongoDB\Driver\Cursor $cursor): array {
                        return $cursor->toArray();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'writingACallersSplObjectStorageRequiresWriteProps' => [
                'code' => '<?php
                    /**
                     * @param SplObjectStorage<stdClass, int> $storage
                     * @psalm-capabilities read-props
                     */
                    function add(SplObjectStorage $storage, stdClass $key): void {
                        $storage[$key] = 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props but method SplObjectStorage::offsetSet requires write-props',
            ],
            'theLastPcreErrorIsNotPure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function lastError(): string {
                        return preg_last_error_msg();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on preg_last_error_msg requires read-globals',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writingACallersWeakMapRequiresWriteProps' => [
                'code' => '<?php
                    /**
                     * @param WeakMap<stdClass, int> $map
                     * @psalm-mutation-free
                     */
                    function add(WeakMap $map, stdClass $key): int {
                        $map[$key] = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props but method WeakMap::offsetSet requires write-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'writingACallersSplQueueRequiresWriteProps' => [
                'code' => '<?php
                    /**
                     * @param SplQueue<int> $queue
                     * @psalm-mutation-free
                     */
                    function add(SplQueue $queue): int {
                        $queue->enqueue(1);
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props but method SplQueue::enqueue requires write-props',
            ],
            'serializingAnSplContainerMayDoAnything' => [
                'code' => '<?php
                    /**
                     * @param SplObjectStorage<object, mixed> $storage
                     * @psalm-capabilities read-props|write-props
                     */
                    function save(SplObjectStorage $storage): string {
                        return $storage->serialize();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'reflectionSubclassesMayNotWriteWhenOverridingGetters' => [
                'code' => '<?php
                    /** @extends ReflectionClass<object> */
                    final class CountingReflection extends ReflectionClass {
                        private int $calls = 0;

                        /**
                         * @return class-string
                         * @psalm-capabilities read-props|write-this-props
                         */
                        #[Override]
                        public function getName(): string {
                            ++$this->calls;
                            return parent::getName();
                        }
                    }',
                'error_message' => 'ReflectionClass::getName is read-props, but CountingReflection::getName additionally requires write-this-props',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'splObjectStorageSubclassesKeepItsContract' => [
                'code' => '<?php
                    /** @extends SplObjectStorage<object, mixed> */
                    final class Storage extends SplObjectStorage {}',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:49 - SplObjectStorage is marked with @psalm-capabilities read-props|write-this-props, but Storage is not',
            ],
            'splHeapSubclassesMustCompareWithoutSideEffects' => [
                'code' => '<?php
                    /**
                     * @extends SplHeap<int>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class LoudHeap extends SplHeap {
                        #[Override]
                        protected function compare($value1, $value2): int {
                            echo "comparing";
                            return $value1 <=> $value2;
                        }
                    }',
                'error_message' => 'ImmutableDependency',
            ],
            'wrappingAnImpureIteratorIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function count_all(Iterator $inner): int {
                        $count = 0;
                        foreach (new CachingIterator($inner) as $_) {
                            $count++;
                        }
                        return $count;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'readingFileMetadataRequiresIo' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function modified(SplFileInfo $file): int {
                        return (int) $file->getMTime();
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:38 - The context is read-props but method SplFileInfo::getMTime requires io',
            ],
            'serializingAnSplDoublyLinkedListMayDoAnything' => [
                'code' => '<?php
                    /**
                     * @param SplDoublyLinkedList<int> $list
                     * @psalm-capabilities read-props|write-props
                     */
                    function save(SplDoublyLinkedList $list): string {
                        return $list->serialize();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'splObserverNotBindingItsPurityMayDoAnything' => [
                'code' => '<?php
                    final class Observer implements SplObserver {
                        #[Override]
                        public function update(SplSubject $subject): void {
                            echo "updated";
                        }
                    }

                    /** @psalm-pure */
                    function notify(Observer $observer, SplSubject $subject): bool {
                        $observer->update($subject);
                        return true;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'arrayObjectBackedByAnObjectWritesIt' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function wrap(stdClass $storage): int {
                        $object = new ArrayObject($storage);
                        $object["key"] = 1;
                        return count($object);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - The context is pure but method ArrayObject::offsetSet requires write-props',
                'error_levels' => ['DeprecatedMethod'],
            ],
            'arrayIteratorBackedByAnObjectWritesIt' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function wrap(stdClass $storage): int {
                        $iterator = new ArrayIterator($storage);
                        $iterator["key"] = 1;
                        return count($iterator);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - The context is pure but method ArrayIterator::offsetSet requires write-props',
                'error_levels' => ['DeprecatedMethod'],
            ],
            'arrayObjectExchangingItsStorageWritesProps' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function swap(stdClass $storage): int {
                        $object = new ArrayObject(["key" => 0]);
                        $object->exchangeArray($storage);
                        $object["key"] = 1;
                        return count($object);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - The context is pure but method ArrayObject::exchangeArray requires write-props',
                'error_levels' => ['DeprecatedMethod'],
            ],
            'arrayObjectOfUnknownStorageWritesProps' => [
                'code' => '<?php
                    /**
                     * @param ArrayObject<int, int> $object
                     * @psalm-mutation-free
                     */
                    function fill(ArrayObject $object): void {
                        $object->append(1);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props but method ArrayObject::append requires write-props',
            ],
            'arrayIteratorOfUnknownStorageWritesProps' => [
                'code' => '<?php
                    /**
                     * @param ArrayIterator<int, int> $iterator
                     * @psalm-mutation-free
                     */
                    function fill(ArrayIterator $iterator): void {
                        $iterator->append(1);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props but method ArrayIterator::append requires write-props',
            ],
            'splContainerSubclassesKeepTheirContract' => [
                'code' => '<?php
                    /** @extends SplQueue<int> */
                    final class Queue extends SplQueue {}',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:47 - SplQueue is marked with @psalm-capabilities read-props|write-this-props, but Queue is not',
            ],
            'serializingAFreshSplContainerMayDoAnything' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function save(): string {
                        $queue = new SplQueue();
                        return $queue->serialize();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'serializeOfAnArrayOfObjectsRequiresIo' => [
                'code' => '<?php
                    /**
                     * @param list<array{name: string, value: object}> $values
                     * @psalm-pure
                     */
                    function encode(array $values): string {
                        return serialize($values);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'serializeOfAnIterableRequiresIo' => [
                'code' => '<?php
                    /**
                     * @param iterable<int> $values
                     * @psalm-pure
                     */
                    function encode(iterable $values): string {
                        return serialize($values);
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'writingAReferenceParameterAfterCopyingItStillWritesTheReference' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function overwrite(int &$ref): int {
                        $copy = $ref;
                        $copy = 1;
                        $ref = 2;
                        return $copy;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - The context is pure but variable $ref passed by reference requires write-refs',
            ],
            'parseStrIntoAReferenceParameterWritesIt' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function parseQuery(string $query, array &$result): void {
                        parse_str($query, $result);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is pure but function call on parse_str requires write-refs',
            ],
            'namedArgumentOfAByReferenceVariadicWritesIt' => [
                'code' => '<?php
                    /** @psalm-capabilities write-refs */
                    function reset_all(int &...$refs): void {}

                    final class Counter {
                        private int $n = 0;

                        /** @psalm-mutation-free */
                        public function get(): int {
                            reset_all(n: $this->n);
                            return $this->n;
                        }
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - The context is read-props but function call on reset_all requires write-this-props',
                'error_levels' => ['ImpurePropertyAssignment'],
                'php_version' => '8.0',
            ],
            'parseStrIntoAPropertyWritesIt' => [
                'code' => '<?php
                    final class Request {
                        public array $query = [];
                    }

                    /** @psalm-pure */
                    function parseQuery(Request $request, string $query): void {
                        parse_str($query, $request->query);
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43 - The context is pure but property assignment to Request::$query requires write-props',
            ],
            'parseStrIntoTheLocalScopeIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function parseQuery(string $query): void {
                        parse_str($query);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is pure but function call on parse_str requires impure',
            ],
            'sodiumMemzeroOfAReferenceParameterWritesIt' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function wipe(string &$key): void {
                        sodium_memzero($key);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is pure but function call on sodium_memzero requires write-refs',
            ],
            'igbinaryUnserializeIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function decode(string $data): mixed {
                        return igbinary_unserialize($data);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'igbinarySerializeOfAnObjectRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function encode(object $value): mixed {
                        return igbinary_serialize($value);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'phpredisSubscribeChargesTheCallback' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props|io */
                    function listen(Redis $redis): void {
                        $redis->subscribe(["news"], static function (Redis $redis, string $channel, string $message): void {
                            $GLOBALS["last"] = $message;
                        });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'classUsesOfAClassNameMayAutoload' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function hasTraits(string $class): bool {
                        return class_uses($class) !== false;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'settingTheAutoloadExtensionsWritesGlobals' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function useExtensions(): string {
                        return spl_autoload_extensions(".php");
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'debugBacktraceRequiresReadGlobals' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function callers(): array {
                        return debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on debug_backtrace requires read-globals',
            ],
            'debugBacktraceWithoutArgumentsRequiresReadGlobals' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function callers(): array {
                        return debug_backtrace();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is read-props but function call on debug_backtrace requires read-globals',
            ],
            'debugPrintBacktraceRequiresReadGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function showCallers(): void {
                        debug_print_backtrace();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is io but function call on debug_print_backtrace requires read-globals|io',
            ],
            'timeDoesNotAllowIo' => [
                'code' => '<?php
                    /** @psalm-capabilities time */
                    function now(): int {
                        echo "x";
                        return time();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25 - The context is time but echo requires io',
            ],
            'ioDoesNotAllowReadingTheClock' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function now(): int {
                        return time();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is io but function call on time requires time',
            ],
            'callOnMixedMayDoAnything' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function pick(mixed $selector): mixed {
                        /** @psalm-suppress MixedFunctionCall */
                        return $selector(1);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:32 - The context is read-globals but function call on mixed requires impure',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'dateWithoutTimestampReadsTheClock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function year(): string {
                        return date("Y");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on date requires time',
            ],
            'getdateWithoutTimestampReadsTheClock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function year(): int {
                        return getdate()["year"];
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on getdate requires time',
            ],
            'localtimeWithoutTimestampReadsTheClock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function hour(): int {
                        return localtime()[2];
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on localtime requires time',
            ],
            'getdateWithNullTimestampReadsTheClock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function year(?int $ts): int {
                        return getdate($ts)["year"];
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on getdate requires time',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mktimeWithNullArgumentReadsTheClock' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function midnight(?int $day): string {
                        return (string) mktime(0, 0, 0, 1, $day, 2000);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:41 - The context is pure but function call on mktime requires time',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'vprintfRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function show(string $value): int {
                        return vprintf("%s", [$value]);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on vprintf requires io',
            ],
            'vfprintfRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function show(string $value): int {
                        return vfprintf(STDOUT, "%s", [$value]);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on vfprintf requires io',
            ],
            'highlightStringPrintingTheMarkupRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function highlight(string $code): bool {
                        return highlight_string($code);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on highlight_string requires io',
            ],
            'highlightFileRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function highlight(string $file): string {
                        return highlight_file($file, true);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on highlight_file requires io',
            ],
            'fileReadingTheLinesRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function hasLines(string $file): bool {
                        return file($file) !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on file requires io',
            ],
            'fgetcRequiresIo' => [
                'code' => '<?php
                    /**
                     * @param resource $file
                     * @psalm-pure
                     */
                    function hasChar($file): bool {
                        return fgetc($file) !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The context is pure but function call on fgetc requires io',
            ],
            'phpStripWhitespaceReadingTheFileRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function strip(string $file): string {
                        return php_strip_whitespace($file);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on php_strip_whitespace requires io',
            ],
            'gzopenRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function canOpen(string $file): bool {
                        return gzopen($file, "r") !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on gzopen requires io',
            ],
            'filesizeRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function isEmptyFile(string $file): bool {
                        return filesize($file) === 0;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on filesize requires io',
            ],
            'tmpfileRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function makeTemporaryFile(): bool {
                        return tmpfile() !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on tmpfile requires io',
            ],
            'isUploadedFileReadsGlobals' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function isUpload(string $file): bool {
                        return is_uploaded_file($file);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on is_uploaded_file requires read-globals',
            ],
            'gzpassthruRequiresIo' => [
                'code' => '<?php
                    /**
                     * @param resource $file
                     * @psalm-pure
                     */
                    function show($file): int {
                        return gzpassthru($file);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The context is pure but function call on gzpassthru requires io',
            ],
            'fsockopenRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function connect(string $host): bool {
                        return fsockopen($host, 80) !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on fsockopen requires io',
            ],
            'socketReadRequiresIo' => [
                'code' => '<?php
                    /**
                     * @param resource $socket
                     * @psalm-capabilities write-refs
                     */
                    function readSome($socket): bool {
                        return socket_read($socket, 1024) !== false;
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The context is write-refs but function call on socket_read requires io',
            ],
            'nameResolutionRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function resolve(string $host): string {
                        return gethostbyname($host);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on gethostbyname requires io',
            ],
            'streamWrapperRegistryRequiresGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    function unregister(): bool {
                        return stream_wrapper_unregister("phar");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is io but function call on stream_wrapper_unregister requires read-globals|write-globals',
            ],
            'explicitAnnotationOfConsistentConstructorIsNotAssumed' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Model {
                        public $id;

                        /** @psalm-mutation-free */
                        public function __construct(int $id) {
                            $this->id = $id;
                        }
                    }

                    final class LoggingModel extends Model {
                        public function __construct(int $id) {
                            parent::__construct($id);
                            echo "created";
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - Model::__construct is read-props, but LoggingModel::__construct additionally requires',
            ],
            'curlMultiGetcontentRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function content(CurlHandle $handle): ?string {
                        return curl_multi_getcontent($handle);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on curl_multi_getcontent requires io',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'dateModifyRequiresWriteProps' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(DateTime $date): DateTime|false {
                        return date_modify($date, "+1 day");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on date_modify requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'numfmtSetPatternRequiresWriteProps' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(NumberFormatter $formatter): bool {
                        return numfmt_set_pattern($formatter, "#");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on numfmt_set_pattern requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'ftpDeleteRequiresIo' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param resource $ftp
                     */
                    function test($ftp): bool {
                        return ftp_delete($ftp, "a.txt");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - The context is pure but function call on ftp_delete requires io',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mysqliFetchRowRequiresIo' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(mysqli_result $result): array|null|false {
                        return mysqli_fetch_row($result);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on mysqli_fetch_row requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mysqliStmtBindParamRequiresIoButNotWriteRefsForALocal' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(mysqli_stmt $statement, int $id): bool {
                        return mysqli_stmt_bind_param($statement, "i", $id);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on mysqli_stmt_bind_param requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'strtokRequiresGlobals' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(string $text): string|false {
                        return strtok($text, " ");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on strtok requires read-globals|write-globals',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'xmlParseIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function test(XMLParser $parser): int {
                        return xml_parse($parser, "<a/>");
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The context is pure but function call on xml_parse requires impure',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'writeThisPropsDoesNotIncludeReadProps' => [
                'code' => '<?php
                    final class Obj {
                        public int $x = 0;

                        /** @psalm-capabilities write-this-props */
                        public function inc(): void {
                            $this->x++;
                        }
                    }',
                'error_message' => 'ImpurePropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - The context is write-this-props but accessing a property on a mutable object requires read-props',
            ],
            'writePropsDoesNotIncludeWriteThisProps' => [
                'code' => '<?php
                    final class Obj {
                        public int $x = 0;

                        /** @psalm-capabilities read-props|write-props */
                        public function set(): void {
                            $this->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - The context is read-props|write-props but property assignment to Obj::$x requires write-this-props',
            ],
            'writeGlobalsDoesNotIncludeReadGlobals' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-capabilities write-globals */
                    function inc(): void {
                        S::$n++;
                    }',
                'error_message' => 'ImpureStaticProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:25 - The context is write-globals but reading a static property requires read-globals',
            ],
            'variableVariableAfterExtractNeedsReadProps' => [
                'code' => '<?php
                    /**
                     * @psalm-capabilities write-refs
                     * @param array<string, mixed> $vars
                     */
                    function has(array $vars, string $name): bool {
                        extract($vars);
                        return isset($$name);
                    }',
                'error_message' => 'ImpureVariable',
            ],
            'pureMethodCannotUseThis' => [
                'code' => '<?php
                    final class Obj {
                        /** @psalm-pure */
                        public function self(): self {
                            return $this;
                        }
                    }',
                'error_message' => 'ImpureVariable',
            ],
            'writingAnElementOfAByReferenceParameterNeedsWriteRefs' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array<string, int> $a
                     * @param-out array<string, int> $a
                     */
                    function f(array &$a): int {
                        $a["k"] = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment',
            ],
            'legacyPurityLevelsAreNotCapabilities' => [
                'code' => '<?php
                    /** @psalm-capabilities mutation-free */
                    function f(): int {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'externalMutationFreeCannotReadStatics' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-external-mutation-free */
                    function emf(): int {
                        return S::$n;
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'externalMutationFreeCannotWriteStatics' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-external-mutation-free */
                    function emf(): int {
                        S::$n = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'staticMethodCallingAClosureWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Runner {
                        /**
                         * @param Closure[read-props|write-this-props](): void $f
                         * @psalm-external-mutation-free
                         */
                        public static function run(Closure $f): void {
                            $f();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-mutation-free */
                        public function get(): int {
                            Runner::run(function (): void {
                                $this->n = 1;
                            });
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but method Runner::run requires',
            ],
            'staticMethodCallingAClosureHeldByAnObjectWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    final class Runner {
                        /** @psalm-external-mutation-free */
                        public static function run(Box $box): void {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-mutation-free */
                        public function get(): int {
                            Runner::run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but method Runner::run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureHeldByAnObjectOfAnObjectWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    final class ChildBox extends Box {}

                    final class Parcel {
                        public ?Parcel $next = null;

                        /** @param list<ChildBox> $boxes */
                        public function __construct(public readonly array $boxes) {}
                    }

                    /** @psalm-external-mutation-free */
                    function run(Parcel $parcel): void {
                        foreach ($parcel->boxes as $box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-mutation-free */
                        public function get(): int {
                            run(new Parcel([new ChildBox(function (): void {
                                $this->n = 1;
                            })]));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAnInterfaceWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    interface Provider {
                        /**
                         * @return Closure[read-props|write-this-props](): void
                         * @psalm-capabilities read-props
                         */
                        public function get(): Closure;
                    }

                    final class Box implements Provider {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(private readonly Closure $callback) {}

                        /**
                         * @return Closure[read-props|write-this-props](): void
                         * @psalm-capabilities read-props
                         */
                        public function get(): Closure {
                            return $this->callback;
                        }
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(Provider $box): void {
                        ($box->get())();
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAParentClassWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    class Holder {}

                    final class Box extends Holder {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(Holder $box): void {
                        if ($box instanceof Box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAnyObjectWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(object $box): void {
                        if ($box instanceof Box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfMixedWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(mixed $box): void {
                        if ($box instanceof Box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAnUntypedParameterWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run($box): void {
                        if ($box instanceof Box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => ['MissingParamType'],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAStaticPropertyWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Callbacks {
                        /** @var (Closure[read-props|write-this-props](): void)|null */
                        public static ?Closure $last = null;
                    }

                    /** @psalm-capabilities read-props|read-globals|write-this-props */
                    function run(): void {
                        if (Callbacks::$last !== null) {
                            (Callbacks::$last)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props|read-globals|write-globals */
                        public function get(): int {
                            Callbacks::$last = function (): void {
                                $this->n = 1;
                            };
                            run();
                            return $this->n;
                        }
                    }',
                'error_message' => 'but function call on run requires',
            ],
            'functionCallingAClosureOfFuncGetArgsWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(): void {
                        foreach (func_get_args() as $box) {
                            if ($box instanceof Box) {
                                ($box->callback)();
                            }
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfFuncGetArgWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(): void {
                        $box = func_get_arg(0);
                        if ($box instanceof Box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'inheritedStaticMethodCallingAClosureOfFuncGetArgWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    class Runner {
                        /** @psalm-capabilities read-props|write-this-props */
                        public static function run(): void {
                            $box = func_get_arg(0);
                            if ($box instanceof Box) {
                                ($box->callback)();
                            }
                        }
                    }

                    final class ChildRunner extends Runner {}

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            ChildRunner::run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but method ChildRunner::run requires',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'staticMethodOfATraitCallingAClosureOfFuncGetArgWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    trait Runs {
                        /** @psalm-capabilities read-props|write-this-props */
                        public static function run(): void {
                            $box = func_get_arg(0);
                            if ($box instanceof Box) {
                                ($box->callback)();
                            }
                        }
                    }

                    final class Runner {
                        use Runs;
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            Runner::run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but method Runner::run requires',
                'error_levels' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'functionCallingAClosureOfAVariadicParameterWritesTheThisOfTheClosure' => [
                'code' => '<?php
                    final class Box {
                        /** @param Closure[read-props|write-this-props](): void $callback */
                        public function __construct(public readonly Closure $callback) {}
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    function run(Box ...$boxes): void {
                        foreach ($boxes as $box) {
                            ($box->callback)();
                        }
                    }

                    final class A {
                        public int $n = 0;

                        /** @psalm-capabilities read-props */
                        public function get(): int {
                            run(new Box(function (): void {
                                $this->n = 1;
                            }));
                            return $this->n;
                        }
                    }',
                'error_message' => 'The context is read-props but function call on run requires',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'parentCallOfAnExternalMutationFreeMethodWritesThis' => [
                'code' => '<?php
                    class A {
                        public int $n = 0;

                        /** @psalm-external-mutation-free */
                        public function set(): int {
                            return $this->n = 1;
                        }
                    }

                    final class B extends A {
                        /** @psalm-mutation-free */
                        public function get(): int {
                            return parent::set();
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'readGlobalsCannotWrite' => [
                'code' => '<?php
                    final class S { public static int $n = 0; }

                    /** @psalm-capabilities read-globals */
                    function rg(): int {
                        S::$n = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'readGlobalsCannotCallWriteGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities write-globals */
                    function wg(): int {
                        return 1;
                    }

                    /** @psalm-capabilities read-globals */
                    function rg(): int {
                        return wg();
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'writePropsCannotDoIo' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props */
                    function wp(): int {
                        echo "x";
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'writePropsCannotCallBuiltinWithSideEffects' => [
                'code' => '<?php
                    /** @psalm-capabilities write-props */
                    function wp(): int {
                        return mt_rand();
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'writeThisPropsCannotWriteOtherObjects' => [
                'code' => '<?php
                    final class Obj { public int $x = 0; }

                    /** @psalm-capabilities write-this-props */
                    function wtp(Obj $o): int {
                        $o->x = 1;
                        return 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'pureFunctionCannotWriteAParameterObject' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                    }

                    /** @psalm-pure */
                    function set(Box $b): Box {
                        $b->n = 5;
                        return $b;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - The context is pure but property assignment to Box::$n requires write-props',
            ],
            'constructorCannotWriteAnotherInstance' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        /** @var list<int> */
                        public array $items = [];
                        public function __construct(?Box $other = null) {
                            if ($other !== null) {
                                $other->items[] = 5;
                            }
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - The context is read-props|write-this-props|write-refs but property assignment to Box::$items requires write-props',
            ],
            'methodCannotWriteAnotherInstance' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        /**
                         * @var list<int>
                         * @psalm-allow-private-mutation
                         */
                        public array $items = [];
                        public function add(Box $other): void {
                            $other->items[] = 5;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - The context is read-props|write-this-props|write-refs but property assignment to Box::$items requires write-props',
            ],
            'staticMethodCannotWriteAnotherInstance' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        /**
                         * @var list<int>
                         * @psalm-allow-private-mutation
                         */
                        public array $items = [];
                        public static function add(Box $other): void {
                            $other->items[] = 5;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - The context is read-props|write-this-props|write-refs but property assignment to Box::$items requires write-props',
            ],
            'subclassCannotWriteAnotherInstance' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    class Base {
                        /**
                         * @var list<int>
                         * @psalm-allow-private-mutation
                         */
                        public array $items = [];
                    }

                    /** @psalm-external-mutation-free */
                    final class Child extends Base {
                        public function add(Base $other): void {
                            $other->items[] = 5;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:29 - The context is read-props|write-this-props|write-refs but property assignment to Base::$items requires write-props',
            ],
            'functionCannotWriteAnObjectReachedFromAStaticProperty' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                    }

                    final class Holder {
                        public static ?Box $box = null;
                    }

                    /** @psalm-capabilities read-globals */
                    function set(): int {
                        $b = Holder::$box;
                        if ($b === null) {
                            return 0;
                        }
                        $b->n = 5;
                        return $b->n;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:25 - The context is read-globals but property assignment to Box::$n on an object reached from global state requires write-props|write-globals',
            ],
            'functionCannotWriteAnObjectACallableObjectReadFromGlobalState' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                    }

                    /**
                     * @psalm-capabilities read-globals|write-props
                     * @param object&callable[read-globals](): Box $c
                     */
                    function set(object $c): void {
                        $b = $c();
                        $b->n = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - The context is write-props|read-globals but property assignment to Box::$n on an object reached from global state requires write-props|write-globals',
            ],
            'functionCannotWriteAnObjectAnInvokedObjectReadFromGlobalState' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                    }

                    final class Holder {
                        public static ?Box $box = null;
                    }

                    final class Getter {
                        /** @psalm-capabilities read-globals */
                        public function __invoke(): Box {
                            return Holder::$box ?? new Box();
                        }
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function set(Getter $g): void {
                        $b = $g();
                        $b->n = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:25 - The context is write-props|read-globals but property assignment to Box::$n on an object reached from global state requires write-props|write-globals',
            ],
            'callableObjectCannotBeGivenAnObjectReachedFromGlobalState' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                    }

                    final class Holder {
                        public static ?Box $box = null;
                    }

                    /**
                     * @psalm-capabilities read-globals|write-props
                     * @param object&callable[write-props](Box): void $c
                     */
                    function f(object $c): void {
                        $b = Holder::$box;
                        if ($b !== null) {
                            $c($b);
                        }
                    }',
                'error_message' => 'passing a value reached from global state to method callable-object::__invoke, which may mutate it, requires write-globals',
            ],
            'arrayOfObjectsReadFromGlobalStateCannotBePassedToAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        /** @var list<Box> */
                        public static array $boxes = [];
                    }

                    /**
                     * @psalm-capabilities write-props
                     * @param list<Box> $boxes
                     */
                    function resetAll(array $boxes): void {
                        foreach ($boxes as $box) {
                            $box->n = 0;
                        }
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function f(): void {
                        resetAll(Box::$boxes);
                    }',
                'error_message' => 'passing a value reached from global state to function resetall, which may mutate it, requires write-globals',
            ],
            'callablesReadFromGlobalStateCannotBePassedToAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        /** @var list<callable> */
                        public static array $callables = [];

                        public function __invoke(): void {}
                    }

                    /**
                     * @psalm-capabilities write-props
                     * @param list<callable> $callables
                     */
                    function resetAll(array $callables): void {
                        foreach ($callables as $callable) {
                            if ($callable instanceof Box) {
                                $callable->n = 0;
                            }
                        }
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function f(): void {
                        resetAll(Box::$callables);
                    }',
                'error_message' => 'passing a value reached from global state to function resetall, which may mutate it, requires write-globals',
            ],
            'objectsOfAGenericClassReadFromGlobalStateCannotBePassedToAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        /** @var array<class-string, object> */
                        public static array $objects = [];
                    }

                    /** @template T of object */
                    final class Group {
                        /** @psalm-pure */
                        public function __construct() {}

                        /**
                         * @psalm-capabilities read-globals
                         * @param class-string<T> $class
                         * @return list<T>
                         */
                        public function get(string $class): array {
                            $object = Box::$objects[$class] ?? null;
                            return $object instanceof $class ? [$object] : [];
                        }
                    }

                    /**
                     * @psalm-capabilities write-props
                     * @param list<Box> $boxes
                     */
                    function resetAll(array $boxes): void {
                        foreach ($boxes as $box) {
                            $box->n = 0;
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function f(): void {
                        $group = new Group();
                        resetAll($group->get(Box::class));
                    }',
                'error_message' => 'passing a value reached from global state to function resetall, which may mutate it, requires write-globals',
            ],
            'intReadFromGlobalStateCannotBePassedByReferenceToAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        public int $n = 0;
                        public static int $count = 0;
                    }

                    /** @psalm-capabilities write-props */
                    function setTo(Box $box, int &$count): void {
                        $box->n = $count;
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function f(): void {
                        setTo(new Box(), Box::$count);
                    }',
                'error_message' => 'passing a value reached from global state to function setto, which may mutate it, requires write-globals',
            ],
            'intsReadFromGlobalStateCannotBeUnpackedIntoReferencesOfAFunctionWritingProperties' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        public static array $counts = [];
                    }

                    /** @psalm-capabilities write-props */
                    function sum(int $first = 0, int &...$others): int {
                        return $first + array_sum($others);
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function f(): int {
                        return sum(...Box::$counts);
                    }',
                'error_message' => 'passing a value reached from global state to function sum, which may mutate it, requires write-globals',
            ],
            'intReadFromGlobalStateCannotBePassedToACallableWritingPropertiesWithUnknownParameters' => [
                'code' => '<?php
                    final class Box {
                        public static int $count = 0;
                    }

                    /**
                     * @psalm-capabilities read-props|write-props|read-globals
                     * @param object&callable[write-props] $c
                     */
                    function f(object $c): void {
                        $c(Box::$count);
                    }',
                'error_message' => 'passing a value reached from global state to method callable-object::__invoke, which may mutate it, requires write-globals',
            ],
            'pureClosureCannotWriteAPropertyOfAnObjectCapturedByValue' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-pure */ static function () use ($b): int {
                            $b->n = 5;
                            return $b->n;
                        };
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - The context is pure but property assignment to Box::$n requires write-this-props',
            ],
            'pureClosureCannotMutateAnObjectCapturedByValue' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-pure */ static function () use ($b): int {
                            return $b->setN(5);
                        };
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - The context is pure but method Box::setN requires write-this-props',
            ],
            'closureCannotWriteAParameterItCaptured' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;
                    }

                    /** @psalm-pure */
                    function make(Box $b): Closure {
                        return /** @psalm-capabilities read-props|write-this-props */ static function () use ($b): int {
                            $b->n = 5;
                            return $b->n;
                        };
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29 - The context is read-props|write-this-props but property assignment to Box::$n requires write-props',
            ],
            'readPropsClosureCannotWriteAPropertyOfAnObjectCapturedByReference' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props */ static function () use (&$b): int {
                            $b->n = 5;
                            return $b->n;
                        };
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - The context is read-props but property assignment to Box::$n requires write-this-props',
            ],
            'readPropsClosureCannotMutateAnObjectCapturedByReference' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-capabilities read-props */ static function () use (&$b): int {
                            return $b->setN(5);
                        };
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - The context is read-props but method Box::setN requires write-this-props',
            ],
            'pureArrowFunctionCannotMutateACapturedObject' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-pure */ static fn(): int => $b->setN(5);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:71 - The context is pure but method Box::setN requires write-this-props',
            ],
            'pureNestedClosureCannotMutateACapturedObject' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $b = new Box();
                        return /** @psalm-pure */ static function () use ($b): Closure {
                            return /** @psalm-pure */ static function () use ($b): int {
                                return $b->setN(5);
                            };
                        };
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:40 - The context is pure but method Box::setN requires write-this-props',
            ],
            'pureClosureCannotMutateAnObjectInACapturedArray' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    final class Box {
                        public int $n = 0;

                        public function setN(int $n): int {
                            $this->n = $n;
                            return $n;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Closure {
                        $boxes = [new Box()];
                        return /** @psalm-pure */ static function () use ($boxes): int {
                            return $boxes[0]->setN(5);
                        };
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - The context is pure but method Box::setN requires write-this-props',
            ],
            'staticVariableNeedsWriteGlobals' => [
                'code' => '<?php
                    /** @psalm-external-mutation-free */
                    function counter(): int {
                        static $i = 0;
                        return ++$i;
                    }',
                'error_message' => 'ImpureStaticVariable',
            ],
            'unknownCapability' => [
                'code' => '<?php
                    /** @psalm-capabilities teleport */
                    function f(): int {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'closureWithCapabilitiesPassedWhereFewerExpected' => [
                'code' => '<?php
                    /** @param Closure[read-globals](): void $f */
                    function run(Closure $f): void {}

                    function test(): void {
                        run(function (): void { echo "x"; });
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'callingAnImpureClosureIsAnEffect' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function calls(): int {
                        $f = function (): void { echo "hi"; };
                        $f();
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'overrideMayNotRequireMoreThanPure' => [
                'code' => '<?php
                    abstract class P {
                        /** @psalm-pure */
                        abstract public function m(): int;
                    }

                    final class C extends P {
                        /** @psalm-external-mutation-free */
                        public function m(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'ImmutableDependency',
            ],
            'overrideMayNotRequireMoreThanMutationFree' => [
                'code' => '<?php
                    abstract class P {
                        /** @psalm-mutation-free */
                        abstract public function m(): int;
                    }

                    final class C extends P {
                        /** @psalm-external-mutation-free */
                        public function m(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'ImmutableDependency',
            ],
            'overrideMayNotRequireOtherCapabilities' => [
                'code' => '<?php
                    abstract class P {
                        /** @psalm-capabilities io */
                        abstract public function m(): int;
                    }

                    final class C extends P {
                        /** @psalm-capabilities write-props */
                        public function m(): int {
                            return 1;
                        }
                    }',
                'error_message' => 'ImmutableDependency',
            ],
            'unannotatedOverrideTakingAReferenceStillNeedsWriteRefs' => [
                'code' => '<?php
                    interface Sink {
                        /** @psalm-capabilities read-props|write-this-props|write-props|read-globals|write-globals|io|time */
                        public function write(string &$line): void;
                    }

                    final class ClearingSink implements Sink {
                        #[Override]
                        public function write(string &$line): void {
                            $line = "";
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Sink::write is read-props|write-this-props|write-props|read-globals|write-globals|io|time, but ClearingSink::write additionally requires write-refs',
            ],
            'annotatedOverrideMayNotAddWriteRefs' => [
                'code' => '<?php
                    interface Outlet {
                        /** @psalm-capabilities read-props */
                        public function put(string $line): void;
                    }

                    final class RefOutlet implements Outlet {
                        /** @psalm-capabilities read-props|write-refs */
                        #[Override]
                        public function put(string $line): void {}
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Outlet::put is read-props, but RefOutlet::put additionally requires write-refs',
            ],
            'unannotatedOverrideOfAContractLackingMoreThanWriteRefsIsReported' => [
                'code' => '<?php
                    interface Sink {
                        /** @psalm-capabilities read-props|io */
                        public function write(string $line): void;
                    }

                    final class FileSink implements Sink {
                        #[Override]
                        public function write(string $line): void {
                            echo $line;
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:33 - Sink::write is read-props|io, but FileSink::write additionally requires write-this-props|write-props|read-globals|write-globals|write-refs|time',
            ],
            'cloneWhoseCloneMethodStoresTheCopyIsNotFresh' => [
                'code' => '<?php
                    final class Registered {
                        /** @var list<Registered> */
                        public static array $all = [];

                        public int $uses = 0;

                        /** @psalm-capabilities read-props|read-globals|write-globals */
                        public function __clone() {
                            self::$all[] = $this;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function use(): void {
                            $this->uses++;
                        }
                    }

                    /** @psalm-capabilities read-props|read-globals|write-globals */
                    function copyRegistered(Registered $registered): Registered {
                        $copy = clone $registered;
                        $copy->use();
                        return $copy;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'writingACloneWhoseCloneMethodStoresTheCopy' => [
                'code' => '<?php
                    final class Registered {
                        /** @var list<Registered> */
                        public static array $all = [];

                        public int $uses = 0;

                        /** @psalm-capabilities read-props|read-globals|write-globals */
                        public function __clone() {
                            self::$all[] = $this;
                        }
                    }

                    /** @psalm-capabilities read-props|read-globals|write-globals */
                    function copyRegistered(Registered $registered): Registered {
                        $copy = clone $registered;
                        $copy->uses = 1;
                        return $copy;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'impureCloneMethod' => [
                'code' => '<?php
                    final class Point {
                        public function __clone() {
                            echo "cloned";
                        }
                    }

                    /** @psalm-pure */
                    function copyPoint(Point $p): Point {
                        return clone $p;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInInterpolation' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /** @psalm-pure */
                    function greet(Name $n): string {
                        return "hello $n";
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInCast' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /** @psalm-pure */
                    function greet(Name $n): string {
                        return (string) $n;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInSettype' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /** @psalm-pure */
                    function greet(Name $n): string {
                        settype($n, "string");
                        return $n;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'implicitToStringOfAnotherObjectCostsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function describe(Counter $other): string {
                            return "other: $other";
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:44 - The context is read-props|write-this-props but possibly-mutating method Counter::__toString requires write-props',
            ],
            'concatOfAnotherObjectCostsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;
                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }
                    }
                    /** @psalm-capabilities read-props|write-this-props */
                    function render(Counter $other): string {
                        return $other . "!";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32 - The context is read-props|write-this-props but possibly-mutating method Counter::__toString requires write-props',
            ],
            'comparisonOfAnotherObjectCostsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;
                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }
                    }
                    /** @psalm-capabilities read-props|write-this-props */
                    function compare(Counter $other): bool {
                        return $other == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32 - The context is read-props|write-this-props but possibly-mutating method Counter::__toString requires write-props',
            ],
            'notEqualCallsToString' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        return $n != "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'smallerCallsToString' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        return $n < "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'smallerOrEqualCallsToString' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        return $n <= "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'greaterCallsToStringOnRight' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        return "x" > $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'greaterOrEqualCallsToString' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        return $n >= "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'spaceshipCallsToString' => [
                'code' => '<?php
                    class Name {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): int {
                        return $n <=> "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32',
            ],
            'inheritedToStringInConcatenation' => [
                'code' => '<?php
                    class ParentName {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    final class ChildName extends ParentName {}
                    /** @psalm-pure */
                    function render(ChildName $n): string {
                        return "hello " . $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:43',
            ],
            'inheritedToStringInComparison' => [
                'code' => '<?php
                    class ParentName {
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    final class ChildName extends ParentName {}
                    /** @psalm-pure */
                    function compare(ChildName $n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
            ],
            'intersectionToStringInComparison' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function compare(Countable&Stringable $n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intersectionToStringInConcatenation' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function render(Countable&Stringable $n): string {
                        return "hello " . $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:43',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'cachingIteratorToStringUsesItsPurityTemplate' => [
                'code' => '<?php
                    /**
                     * @param CachingIterator[io]<int, int, Iterator[io]<int, int>> $it
                     * @psalm-pure
                     */
                    function render(CachingIterator $it): string {
                        return (string) $it;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:41 - The context is pure but possibly-mutating method CachingIterator::__toString requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'implicitToStringFollowsTheConditionalCapabilitiesOfAClassTemplateBoundToAnotherType' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public readonly mixed $value) {}

                        /** @psalm-capabilities (T is int ? pure : io) */
                        public function __toString(): string {
                            echo "x";
                            return "x";
                        }
                    }

                    /**
                     * @param Box<string> $box
                     * @psalm-pure
                     */
                    function render(Box $box): string {
                        return (string) $box;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:41 - The context is pure but possibly-mutating method Box::__toString requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templateIntersectionToStringInComparison' => [
                'code' => '<?php
                    /**
                     * @template T as Countable
                     * @param T&Stringable $n
                     * @psalm-pure
                     */
                    function compare($n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'intersectionWithATemplateToStringInComparison' => [
                'code' => '<?php
                    /**
                     * @template T as Stringable
                     * @param Countable&T $n
                     * @psalm-pure
                     */
                    function compare($n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'templateStringComparisonChargesToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @template T as string
                     * @param T $s
                     * @psalm-pure
                     */
                    function compare(Name $n, $s): bool {
                        return $n == $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'templateStringOnLeftOfSpaceshipChargesToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @template T as string
                     * @param T $s
                     * @psalm-pure
                     */
                    function compare(Name $n, $s): int {
                        return $s <=> $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'templateObjectComparisonChargesToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @template T as Name
                     * @param T $n
                     * @psalm-pure
                     */
                    function compare($n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
            ],
            'objectShapeIntersectionChargesToStringGuard' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @param object{foo:int}&Name $n
                     * @psalm-pure
                     */
                    function render(object $n): string {
                        return (string) $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:41',
            ],
            'objectShapeIntersectionChargesToStringInComparison' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @param object{foo:int}&Name $n
                     * @psalm-pure
                     */
                    function compare(object $n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32 - The context is pure but possibly-mutating method Name::__toString requires io',
            ],
            'objectShapeIntersectionChargesToStringInConcatenation' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /**
                     * @param object{foo:int}&Name $n
                     * @psalm-pure
                     */
                    function render(object $n): string {
                        return $n . "!";
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:32 - The context is pure but possibly-mutating method Name::__toString requires io',
            ],
            'switchObjectWithStringCaseChargesToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        switch ($n) {
                            case "x": return true;
                        }
                        return false;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'switchStringWithObjectCaseChargesToString' => [
                'code' => '<?php
                    final class Name {
                        /** @psalm-capabilities io */
                        public function __toString(): string { echo "x"; return "x"; }
                    }
                    /** @psalm-pure */
                    function compare(Name $n): bool {
                        switch ("x") {
                            case $n: return true;
                        }
                        return false;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34',
            ],
            'switchOnACallReturningThisCostsWriteThisProps' => [
                'code' => '<?php
                    final class Counter {
                        private int $n = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __toString(): string {
                            $this->n++;
                            return "x";
                        }

                        /** @psalm-capabilities read-props */
                        public function pick(int $i): static {
                            return $this;
                        }

                        /** @psalm-capabilities read-props */
                        public function check(): bool {
                            switch ($this->pick(1)) {
                                case "x":
                                    return true;
                            }

                            return false;
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:38 - The context is read-props but possibly-mutating method Counter::__toString requires write-this-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateIntersectionToStringInCast' => [
                'code' => '<?php
                    /**
                     * @template T as Countable
                     * @param T&Stringable $n
                     * @psalm-pure
                     */
                    function render($n): string {
                        return (string) $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:41',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'impureToStringInEcho' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-capabilities io */
                    function show(Name $name): void {
                        echo $name;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInEchoOfUnion' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-capabilities io */
                    function show(Name|int $name): void {
                        echo $name;
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInPrint' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-capabilities io */
                    function show(Name $name): void {
                        print $name;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInSprintfArgument' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function format(Name $name): string {
                        return sprintf("%s", $name);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInLooseInArray' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function isKnown(Name $name): bool {
                        return in_array($name, ["name"], false);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInInArrayNotKnownToBeStrict' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function isKnown(Name $name, bool $strict): bool {
                        return in_array(needle: $name, haystack: ["name"], strict: $strict);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInLooseArraySearch' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<string> $names
                     */
                    function find(Name $name, array $names): int|string|false {
                        return array_search($name, $names, false);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInLooseArrayKeys' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<string> $names
                     * @return list<array-key>
                     */
                    function find(Name $name, array $names): array {
                        return array_keys($names, $name, false);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringOfATemplateIntersectedWithStringableInACast' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Stringable $n
                     * @psalm-pure
                     */
                    function cast($n): string {
                        return (string) $n;
                    }',
                'error_message' => 'possibly-mutating method Stringable::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringOfATemplateIntersectedWithStringableInALooseComparison' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T&Stringable $n
                     * @psalm-pure
                     */
                    function compare($n): bool {
                        return $n == "x";
                    }',
                'error_message' => 'possibly-mutating method Stringable::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInStrval' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function f(Name $name): string {
                        return strval($name);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInImplodeValues' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): string {
                        return implode(",", $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInStrtrReplacements' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function f(Name $name): string {
                        return strtr("abc", ["a" => $name]);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayMultisortWithAnOrderOrStringFlagsChosenAtRuntime' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names, bool $b): array {
                        $flag = $b ? SORT_DESC : SORT_STRING;
                        array_multisort($names, $flag);

                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayMultisortWithFlagsNotKnown' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names, int $n): array {
                        $flag = $n + 1;
                        array_multisort($names, $flag);

                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['ImpureFunctionCall'],
            ],
            'impureToStringInArrayMultisortWithStringFlags' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<int> $ints
                     * @param list<Name> $names
                     */
                    function f(array $ints, array $names): array {
                        array_multisort($ints, $names, SORT_DESC, SORT_STRING);

                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInUnpackedImplodeArguments' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{string, list<Name>} $args
                     */
                    function f(array $args): string {
                        return implode(...$args);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInImplodeCalledInAnotherCase' => [
                'code' => '<?php
                    namespace App;

                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): string {
                        return \Implode(",", $names);
                    }',
                'error_message' => 'possibly-mutating method App\Name::__toString',
                'error_levels' => ['WrongCaseFunction'],
            ],
            'impureToStringInLooseInArrayCalledInAnotherCase' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function isKnown(Name $name): bool {
                        return In_Array($name, ["name"], false);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInJoinWithoutSeparator' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{Name, string} $names
                     */
                    function f(array $names): string {
                        return join($names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInImplodeOfTemplatedArray' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @template T of list<Name>
                     * @param T $names
                     */
                    function f(array $names): string {
                        return implode(separator: ",", array: $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInVsprintfValues' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): string {
                        return vsprintf("%s", $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'impureToStringInVfprintfValues' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-capabilities io
                     * @param resource $stream
                     * @param list<Name> $names
                     */
                    function f($stream, array $names): void {
                        vfprintf($stream, "%s", $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'impureToStringInArrayDiffOfLaterArray' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<string> $strings
                     * @param array<Name> $names
                     */
                    function f(array $strings, array $names): array {
                        return array_diff($strings, ["a"], $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayIntersectAssoc' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     */
                    function f(array $names): array {
                        return array_intersect_assoc($names, ["a"]);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayDiffUassocValues' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     */
                    function f(array $names): array {
                        return array_diff_uassoc($names, ["a"], static fn(int|string $a, int|string $b): int => 0);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInArrayFillKeys' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): array {
                        return array_fill_keys($names, 1);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['InvalidArgument', 'ArgumentTypeCoercion'],
            ],
            'impureToStringInArrayUnique' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     */
                    function f(array $names): array {
                        return array_unique($names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayUniqueWithUnknownFlags' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     */
                    function f(array $names, int $flags): array {
                        return array_unique($names, $flags);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInSortAsStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     * @return list<Name>
                     */
                    function f(array $names): array {
                        sort($names, SORT_STRING | SORT_FLAG_CASE);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInNaturalSort' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     * @return list<Name>
                     */
                    function f(array $names): array {
                        rsort($names, SORT_NATURAL);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInCaseInsensitiveNaturalSort' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     * @return array<Name>
                     */
                    function f(array $names): array {
                        asort($names, SORT_NATURAL | SORT_FLAG_CASE);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInNatsort' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     * @return array<Name>
                     */
                    function f(array $names): array {
                        natsort($names);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInNatcasesort' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     * @return array<Name>
                     */
                    function f(array $names): array {
                        natcasesort($names);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInStrReplaceArrayArgument' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): string {
                        return str_replace(["a"], $names, "abc");
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'impureToStringInPregReplaceSubjects' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name> $names
                     */
                    function f(array $names): bool {
                        return preg_replace("/a/", "b", $names) !== null;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'impureToStringInImplodeOfNullableArray' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<Name>|null $names
                     */
                    function f(?array $names): string {
                        return implode(",", $names);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => ['PossiblyNullArgument'],
            ],
            'impureToStringInMaxOfObjectAndString' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function f(Name $name): Name|string {
                        return max("a", $name);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInMaxWithUnpackedStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<string> $strings
                     */
                    function f(Name $name, array $strings): Name|string {
                        return max($name, ...$strings);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInMinOfArray' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param non-empty-list<Name|string> $values
                     */
                    function f(array $values): Name|string {
                        return min($values);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'impureToStringInRegularSortOfObjectsAndStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name|string> $names
                     * @return array<Name|string>
                     */
                    function f(array $names): array {
                        asort($names);
                        return $names;
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInInArrayWithStringNeedle' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     */
                    function f(string $s, array $names): bool {
                        return in_array($s, $names, false);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInArrayKeysWithStringFilter' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<Name> $names
                     * @return list<array-key>
                     */
                    function f(array $names): array {
                        return array_keys($names, "name", false);
                    }',
                'error_message' => 'possibly-mutating method Name::__toString',
            ],
            'impureToStringInLooseInArrayOfScalars' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<scalar> $values
                     */
                    function has(Name $name, array $values): bool {
                        return in_array($name, $values, false);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInLooseInArrayOfArrayKeys' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array<array-key> $values
                     */
                    function has(Name $name, array $values): bool {
                        return in_array($name, $values, false);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInLooseInArrayOfTemplatedStrings' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /**
                     * @psalm-pure
                     * @template T of string
                     * @param array<T> $values
                     */
                    function has(Name $name, array $values): bool {
                        return in_array($name, $values, false);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureToStringInBuiltinStringArgument' => [
                'code' => '<?php
                    final class Name {
                        public function __toString(): string { return "name"; }
                    }

                    /** @psalm-pure */
                    function size(Name $name): int {
                        return strlen($name);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => ['ImplicitToStringCast'],
            ],
            'impureInvoke' => [
                'code' => '<?php
                    final class Inc {
                        public function __invoke(int $i): int {
                            echo "x";
                            return $i + 1;
                        }
                    }

                    /** @psalm-pure */
                    function inc(Inc $inc): int {
                        return $inc(1);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureMagicGet' => [
                'code' => '<?php
                    final class Magic {
                        public function __get(string $name): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /**
                     * @psalm-pure
                     */
                    function get(Magic $m): int {
                        return $m->foo;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureOffsetGet' => [
                'code' => '<?php
                    /** @template-implements ArrayAccess<string, int> */
                    final class Bag implements ArrayAccess {
                        public function offsetExists(mixed $o): bool { return true; }
                        public function offsetGet(mixed $o): int { echo "x"; return 1; }
                        public function offsetSet(mixed $o, mixed $v): void {}
                        public function offsetUnset(mixed $o): void {}
                    }

                    /** @psalm-pure */
                    function get(Bag $b): int {
                        return $b["x"];
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'impureOffsetSet' => [
                'code' => '<?php
                    /** @template-implements ArrayAccess<string, int> */
                    final class Bag implements ArrayAccess {
                        public function offsetExists(mixed $o): bool { return true; }
                        /** @psalm-pure */
                        public function offsetGet(mixed $o): int { return 1; }
                        public function offsetSet(mixed $o, mixed $v): void { echo "x"; }
                        public function offsetUnset(mixed $o): void {}
                    }

                    /** @psalm-pure */
                    function set(Bag $b): int {
                        $b["x"] = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'throwingWithImpureConstructor' => [
                'code' => '<?php
                    final class MyException extends Exception {
                        /** @psalm-capabilities io */
                        public function __construct() {
                            echo "created";
                            parent::__construct("x");
                        }
                    }

                    /** @psalm-pure */
                    function fail(): int {
                        throw new MyException();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'literalCallableStringOfImpureFunction' => [
                'code' => '<?php
                    function impure(): void {
                        echo "x";
                    }

                    /** @psalm-pure */
                    function call(): int {
                        $f = "impure";
                        $f();
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'callUserFuncOfImpureFunction' => [
                'code' => '<?php
                    function impure(): void {
                        echo "x";
                    }

                    /** @psalm-pure */
                    function call(): int {
                        call_user_func("impure");
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'unknownCallableStringMayDoAnything' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param callable-string $f
                     */
                    function call(string $f): int {
                        $f();
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'unknownCallableArrayMayDoAnything' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param array{0: object, 1: string} $f
                     */
                    function call(array $f): int {
                        $f();
                        return 1;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'defaultValueWithImpureConstructor' => [
                'code' => '<?php
                    final class Options {
                        public function __construct() {
                            echo "created";
                        }
                    }

                    /** @psalm-pure */
                    function withDefault(Options $o = new Options()): int {
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readGlobalsCannotMutateGlobalObject' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function leak(): void {
                        $b = Box::$g;
                        if ($b !== null) {
                            $b->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'eitherOfTwoGlobalsOfUnknownTypeIsGlobal' => [
                'code' => '<?php
                    class Counter {
                        public int $count = 0;
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function reset_counter(bool $first): void {
                        global $a, $b;
                        $counter = $first ? $a : $b;
                        if ($counter instanceof Counter) {
                            $counter->count = 0;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => ['MixedAssignment'],
            ],
            'varDocblockOnAssignmentKeepsAGlobalObjectGlobal' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function leak(): void {
                        /** @var Box */
                        $b = Box::$g;
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'readGlobalsGetterResultCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-globals */
                    function get(): ?Box {
                        return Box::$g;
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function leak(): void {
                        $b = get();
                        if ($b !== null) {
                            $b->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'readGlobalsGetterResultThroughCallUserFuncCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-globals */
                    function get(): Box {
                        return Box::$g ?? new Box();
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(): void {
                        $b = call_user_func("get");
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsGetterResultThroughCallUserFuncArrayCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-globals */
                    function get(): Box {
                        return Box::$g ?? new Box();
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(): void {
                        $b = call_user_func_array("get", []);
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsClosureResultThroughCallUserFuncCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /**
                     * @param Closure[read-globals](): Box $get
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function leak(Closure $get): void {
                        $b = call_user_func($get);
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsClosureResultThroughInvokeMethodCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /**
                     * @param Closure[read-globals](): Box $get
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function leak(Closure $get): void {
                        $b = $get->__invoke();
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsClosureResultThroughCallMethodCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /**
                     * @param Closure[read-globals](): Box $get
                     * @psalm-capabilities read-props|write-props|read-globals
                     */
                    function leak(Closure $get): void {
                        $b = $get->call(new Box());
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsMethodResultThroughSelfCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    final class Getter {
                        /** @psalm-capabilities read-globals */
                        public function get(): Box {
                            return Box::$g ?? new Box();
                        }

                        /** @psalm-capabilities read-props|write-props|read-globals */
                        public function leak(): void {
                            $b = self::get();
                            $b->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsMethodResultThroughCallableArrayCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    final class Getter {
                        /** @psalm-capabilities read-globals */
                        public function get(): Box {
                            return Box::$g ?? new Box();
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(Getter $getter): void {
                        $b = call_user_func([$getter, "get"]);
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsMethodResultThroughCallableStringCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    final class Getter {
                        /** @psalm-capabilities read-globals */
                        public static function get(): Box {
                            return Box::$g ?? new Box();
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(): void {
                        $b = call_user_func("Getter::get");
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
            ],
            'readGlobalsMethodResultThroughCallableArrayOnAnIntersectionCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    interface Named {}

                    interface Provider {
                        /** @psalm-capabilities read-globals */
                        public function get(): Box;
                    }

                    interface Getter extends Provider {}

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(Named&Getter $getter): void {
                        $b = [$getter, "get"]();
                        $b->x = 1;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:25 - The context is read-props|write-props|read-globals but property assignment to Box::$x on an object reached from global state requires write-props|write-globals',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mutatingMethodOnGlobalObjectNeedsWriteGlobals' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;

                        /** @psalm-external-mutation-free */
                        public function bump(): void {
                            $this->x++;
                        }
                    }

                    /** @psalm-capabilities read-globals|write-props|write-refs */
                    function leak(): void {
                        $b = Box::$g;
                        if ($b !== null) {
                            $b->bump();
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'globalObjectReachedThroughPropertyCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public ?Box $child = null;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(): void {
                        $b = Box::$g;
                        if ($b !== null && $b->child !== null) {
                            $b->child->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'globalObjectReadThroughAnUnknownKeyCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function leak(array $data, string $key): void {
                        $data["global"] = Box::$g;
                        $b = $data[$key];
                        if ($b instanceof Box) {
                            $b->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => ['MixedAssignment'],
            ],
            'passingGlobalObjectToMutatorNeedsWriteGlobals' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                        public static ?Box $g = null;
                    }

                    /** @psalm-capabilities write-props */
                    function mutate(Box $b): void {
                        $b->x = 1;
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function leak(): void {
                        $b = Box::$g;
                        if ($b !== null) {
                            mutate($b);
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'superglobalObjectCannotBeMutated' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                    }

                    /**
                     * @psalm-capabilities read-globals|write-props
                     * @psalm-suppress MixedAssignment
                     */
                    function leak(): void {
                        $b = $GLOBALS["box"];
                        if ($b instanceof Box) {
                            $b->x = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'windowsConsoleFunctionsAreImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function install(): bool {
                        return sapi_windows_set_ctrl_handler(null);
                    }

                    /** @psalm-pure */
                    function interrupt(): bool {
                        return sapi_windows_generate_ctrl_event(PHP_WINDOWS_EVENT_CTRL_C);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'builtinFirstClassCallableIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function roll(): int {
                        $r = mt_rand(...);
                        return $r();
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'dynamicNewChecksConstructor' => [
                'code' => '<?php
                    final class Noisy {
                        public function __construct() {
                            echo "created";
                        }
                    }

                    /**
                     * @psalm-pure
                     * @param class-string<Noisy> $c
                     */
                    function make(string $c): Noisy {
                        return new $c();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'newOfAnObjectChecksConstructor' => [
                'code' => '<?php
                    final class Noisy {
                        public function __construct() {
                            echo "created";
                        }
                    }

                    /** @psalm-pure */
                    function make(Noisy $noisy): Noisy {
                        return new $noisy();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'newOfOneOfSeveralClassesChecksTheConstructorOfEach' => [
                'code' => '<?php
                    final class Noisy {
                        public function __construct() {
                            echo "created";
                        }
                    }
                    final class Quiet {}

                    /**
                     * @psalm-pure
                     * @param Noisy::class|Quiet::class $c
                     */
                    function make(string $c): object {
                        return new $c();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'newOfAnUnknownObjectIsImpure' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function make(object $o): object {
                        return new $o();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'dynamicNewOfUnknownClassIsImpure' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param class-string $c
                     */
                    function make(string $c): object {
                        return new $c();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'throwingExceptionWithUnannotatedImpureConstructor' => [
                'code' => '<?php
                    final class MyException extends Exception {
                        public function __construct() {
                            echo "created";
                            parent::__construct("x");
                        }
                    }

                    /** @psalm-pure */
                    function fail(): int {
                        throw new MyException();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'capabilitiesAliasMustDenoteCapabilities' => [
                'code' => '<?php
                    /** @psalm-type Count = int */
                    final class Repo {
                        /** @psalm-capabilities Count */
                        public function save(): void {}
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'capabilitiesAliasIsEnforced' => [
                'code' => '<?php
                    /** @psalm-type Storage = write-props|io */
                    final class Repo {
                        public static int $n = 0;

                        /** @psalm-capabilities Storage */
                        public function save(): void {
                            self::$n++;
                        }
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'importedCapabilitiesAliasIsEnforced' => [
                'code' => '<?php
                    /** @psalm-type Storage = write-props|io */
                    final class Repo {
                        public static int $n = 0;
                    }

                    /** @psalm-import-type Storage from Repo */
                    final class Service {
                        /** @psalm-capabilities Storage */
                        public function run(): void {
                            Repo::$n++;
                        }
                    }',
                'error_message' => 'ImpureStaticProperty',
            ],
            'unsetOnArrayAccessCallsOffsetUnset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        /** @psalm-mutation-free */
                        public function offsetGet($o): int { return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        public function offsetUnset($o): void { echo "unset"; }
                    }

                    /** @psalm-external-mutation-free */
                    function drop(Vec $v): void {
                        unset($v[0]);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'writingAGlobalTheFileScopeBoundToAReturnedReferenceWritesAGlobal' => [
                'code' => '<?php
                    /** @return array<string, int> */
                    function &store(): array {
                        /** @var array<string, int> $store */
                        static $store = [];
                        return $store;
                    }
                    $g = &store();
                    /** @psalm-capabilities read-globals|write-refs */
                    function f(): void {
                        global $g;
                        $g["a"] = 1;
                    }',
                'error_message' => 'ImpureGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:',
            ],
            'unsettingAnElementOfAGlobalVariableWritesIt' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function f(): int {
                        global $config;
                        unset($config["debug"]);
                        return 1;
                    }',
                'error_message' => 'ImpureGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:31',
                'error_levels' => ['MixedArrayAccess'],
            ],
            'unsettingAnElementOfAStaticPropertyWritesIt' => [
                'code' => '<?php
                    final class Cache {
                        /** @var array<string, int> */
                        private static array $items = [];

                        /** @psalm-capabilities read-globals */
                        public static function forget(string $key): int {
                            unset(self::$items[$key]);
                            return 1;
                        }
                    }',
                'error_message' => 'ImpureStaticProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:35',
            ],
            'unsettingANestedElementOfAStaticPropertyWritesIt' => [
                'code' => '<?php
                    final class Cache {
                        /** @var array<string, array<string, int>> */
                        private static array $items = [];

                        /** @psalm-capabilities read-globals */
                        public static function forget(string $group, string $key): int {
                            unset(self::$items[$group][$key]);
                            return 1;
                        }
                    }',
                'error_message' => 'ImpureStaticProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:35',
            ],
            'unsettingANestedElementOfAByRefParameterWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @psalm-pure
                     */
                    function f(array &$a): int {
                        unset($a["k"]["l"]);
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:31',
            ],
            'unsettingAnElementOfAnItemOfAByRefParameterWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @psalm-pure
                     */
                    function f(array &$a): int {
                        foreach ($a as &$item) {
                            unset($item["l"]);
                        }
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:35',
            ],
            'unsettingAnElementThroughAnAliasOfAByRefParameterWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @psalm-pure
                     */
                    function f(array &$a): int {
                        $alias = &$a["k"];
                        unset($alias["l"]);
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:31',
            ],
            'writingAReferenceALoopBindsToAnItemOfAByRefParameterWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @param list<int> $path
                     * @psalm-pure
                     */
                    function f(array &$a, array $path): int {
                        $local = ["k" => ["n" => 0]];
                        $r = &$local["k"];
                        foreach ($path as $_) {
                            $r = &$a["k"];
                        }
                        $r["n"] = 1;
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25',
            ],
            'writingAnItemOfALocalArrayBoundToAByRefParameterWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @psalm-pure
                     */
                    function f(array &$a): int {
                        $local = [];
                        $local["x"] = &$a["x"];
                        foreach ($local as &$item) {
                            $item["n"] = 1;
                        }
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29',
            ],
            'writingAnItemThroughAnAliasOfAStaticPropertyWritesIt' => [
                'code' => '<?php
                    final class A {
                        /** @var array<string, array<string, int>> */
                        private static array $items = [];

                        /** @psalm-capabilities read-globals */
                        public static function f(): void {
                            $alias = &self::$items;
                            foreach ($alias as &$item) {
                                $item["n"] = 1;
                            }
                        }
                    }',
                'error_message' => 'somefile.php:10:33',
            ],
            'unsettingAnElementOfAByRefParameterOfAnotherDocblockTypeWritesIt' => [
                'code' => '<?php
                    /**
                     * @param array<string, array<string, int>> $a
                     * @psalm-pure
                     */
                    function f(array &$a): int {
                        /** @var array{k: int} $a */
                        unset($a["k"]);
                        return 1;
                    }',
                'error_message' => 'ImpureByReferenceAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:31',
            ],
            'unsettingAnElementOfASuperglobalWritesIt' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function f(): int {
                        unset($_SESSION["user"]);
                        return 1;
                    }',
                'error_message' => 'ImpureGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:31',
            ],
            'unsettingAnElementOfAVariableCapturedByReferenceMakesTheClosureImpure' => [
                'code' => '<?php
                    /** @param Closure[read-props](): void $f */
                    function run(Closure $f): void { $f(); }

                    function f(): void {
                        $a = ["k" => 1];
                        run(function () use (&$a): void {
                            unset($a["k"]);
                        });
                        echo count($a);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'unsetAfterIssetOnArrayOrArrayAccessCallsOffsetUnset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        /** @psalm-mutation-free */
                        public function offsetGet($o): int { return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        public function offsetUnset($o): void { echo "unset"; }
                    }

                    /**
                     * @param array<int, int>|Vec $v
                     * @psalm-external-mutation-free
                     */
                    function drop($v): void {
                        if (isset($v[0])) {
                            unset($v[0]);
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'issetOnArrayAccessCallsOffsetExists' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        public function offsetExists($o): bool { echo "exists"; return true; }
                        /** @psalm-mutation-free */
                        public function offsetGet($o): int { return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        /** @psalm-external-mutation-free */
                        public function offsetUnset($o): void {}
                    }

                    /** @psalm-mutation-free */
                    function has(Vec $v): bool {
                        return isset($v[0]);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'closureWritingCapturedVariableIsNotPure' => [
                'code' => '<?php
                    /** @param Closure[pure](int): void $f */
                    function takesPure(Closure $f): void {}

                    /** @psalm-pure */
                    function escape(): void {
                        $total = 0;
                        $add = function (int $v) use (&$total): void {
                            $total += $v;
                        };
                        takesPure($add);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'closureReadingCapturedVariableIsNotPure' => [
                'code' => '<?php
                    /** @param Closure[pure](): int $f */
                    function takesPure(Closure $f): void {}

                    /** @psalm-pure */
                    function escape(): void {
                        $x = 0;
                        $get = function () use (&$x): int {
                            return $x;
                        };
                        takesPure($get);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'closureLiteralArgumentStillRequiresWhatItDoesBeyondItsByRefCaptures' => [
                'code' => '<?php
                    /**
                     * @param (Closure[_](int): void) $f
                     * @psalm-pure
                     */
                    function each2(Closure $f): void {
                        $f(1);
                    }

                    final class Box {
                        public int $x = 0;
                    }

                    /** @psalm-capabilities read-props */
                    function set(Box $box): void {
                        each2(static function (int $v) use ($box): void {
                            $box->x = $v;
                        });
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:25 - The context is read-props but function call on each2 requires write-props',
            ],
            'closureWritingByRefParamChargesTheEnclosingScope' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function set(int &$x): void {
                        $write = function () use (&$x): void {
                            $x = 1;
                        };
                        $write();
                    }',
                'error_message' => 'ImpureByReferenceAssignment',
            ],
            'closureMutatingCapturedObjectNeedsWriteProps' => [
                'code' => '<?php
                    final class Box {
                        public int $x = 0;
                    }

                    /** @psalm-pure */
                    function f(Box $b): void {
                        $set = function () use ($b): void {
                            $b->x = 1;
                        };
                        $set();
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'byReferenceArgumentOnPropertyNeedsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        /** @var list<int> */
                        public array $items = [];
                    }

                    /** @psalm-mutation-free */
                    function sortProperty(Counter $c): void {
                        sort($c->items);
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'byReferenceArgumentOnOwnByRefParamNeedsWriteRefs' => [
                'code' => '<?php
                    /** @psalm-capabilities write-refs */
                    function setRef(int &$x): void {
                        $x = 1;
                    }

                    /** @psalm-pure */
                    function passesOwnByRefParam(int &$x): int {
                        setRef($x);
                        return $x;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'passingSuperGlobalByReferenceReadsIt' => [
                'code' => '<?php
                    /** @psalm-capabilities write-refs */
                    function byRef(array &$a): void {
                        $a = [];
                    }

                    /** @psalm-capabilities write-globals */
                    function f(): void {
                        byRef($_SESSION);
                    }',
                'error_message' => 'ImpureGlobalVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:31 - The context is write-globals but superglobal $_SESSION requires read-globals',
            ],
            'writingBoundGlobalNeedsWriteGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-globals */
                    function writesGlobal(): void {
                        global $g;
                        $g = 1;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'coalesceOnArrayAccessCallsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        public function offsetGet($o): int { echo "get"; return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        /** @psalm-external-mutation-free */
                        public function offsetUnset($o): void {}
                    }

                    /** @psalm-mutation-free */
                    function first(Vec $v): int {
                        return $v[0] ?? 2;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'coalesceOnArrayOrArrayAccessCallsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        public function offsetGet($o): int { echo "get"; return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        /** @psalm-external-mutation-free */
                        public function offsetUnset($o): void {}
                    }

                    /**
                     * @param array<int, int>|Vec $v
                     * @psalm-mutation-free
                     */
                    function first($v): int {
                        return $v[0] ?? 2;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'readAfterIssetOnArrayOrArrayAccessCallsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        public function offsetGet($o): int { echo "get"; return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        /** @psalm-external-mutation-free */
                        public function offsetUnset($o): void {}
                    }

                    /**
                     * @param array<int, int>|Vec $v
                     * @psalm-mutation-free
                     */
                    function first($v): int {
                        if (isset($v[0])) {
                            return $v[0];
                        }

                        return 2;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'readAfterIssetOnATemplateBoundByArrayOrArrayAccessCallsOffsetGet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        public function offsetGet($o): int { echo "get"; return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        public function offsetUnset($o): void { echo "unset"; }
                    }

                    /**
                     * @template T of array<int, int>|Vec
                     * @param T $v
                     * @psalm-mutation-free
                     */
                    function first($v): int {
                        if (isset($v[0])) {
                            return (int) $v[0];
                        }

                        return 2;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:42 - The context is read-props but method Vec::offsetGet',
            ],
            'unsetAfterIssetOnATemplateBoundByArrayOrArrayAccessCallsOffsetUnset' => [
                'code' => '<?php
                    /** @implements ArrayAccess<int, int> */
                    final class Vec implements ArrayAccess {
                        /** @psalm-mutation-free */
                        public function offsetExists($o): bool { return true; }
                        public function offsetGet($o): int { echo "get"; return 1; }
                        /** @psalm-external-mutation-free */
                        public function offsetSet($o, $v): void {}
                        public function offsetUnset($o): void { echo "unset"; }
                    }

                    /**
                     * @template T of array<int, int>|Vec
                     * @param T $v
                     * @psalm-external-mutation-free
                     */
                    function drop($v): void {
                        if (isset($v[0])) {
                            unset($v[0]);
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'foreachCallsTheIteratorMethodsOfAGivenIterator' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, int>
                     * @psalm-external-mutation-free
                     */
                    final class Counter implements Iterator {
                        private int $i = 0;
                        public function current(): int { return $this->i; }
                        public function key(): int { return $this->i; }
                        public function next(): void { $this->i++; }
                        public function rewind(): void { $this->i = 0; }
                        public function valid(): bool { return $this->i < 3; }
                    }

                    /** @psalm-pure */
                    function sum(Counter $c): int {
                        $s = 0;
                        foreach ($c as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:34 - The context is pure but iterating over Counter requires',
            ],
            'foreachOverAnIteratorWithImpureMethods' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, int>
                     */
                    final class Reader implements Iterator {
                        /** @psalm-mutation-free */
                        public function current(): int { return 1; }
                        /** @psalm-mutation-free */
                        public function key(): int { return 1; }
                        /** @psalm-capabilities io */
                        public function next(): void { echo "read"; }
                        /** @psalm-mutation-free */
                        public function rewind(): void {}
                        /** @psalm-mutation-free */
                        public function valid(): bool { return false; }
                    }

                    /** @psalm-capabilities write-props */
                    function sum(): int {
                        $s = 0;
                        foreach (new Reader() as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:34 - The context is write-props but iterating over Reader requires io',
            ],
            'paramDefaultsOfAnnotatedFunctionsArePure' => [
                'code' => '<?php
                    final class Box {
                        /** @psalm-capabilities io */
                        public function __construct() { echo "made"; }
                    }

                    /** @psalm-capabilities io */
                    function make(Box $b = new Box()): Box {
                        return $b;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:44 - Parameter default values are pure but constructor Box::__construct requires io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'anObjectDroppedWhenTheFunctionEndsRunsItsDestructor' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function guarded(): int {
                        $g = new Guard();
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:30 - The context is pure but destroying $g (Guard::__destruct) requires',
            ],
            'anUnsetObjectRunsItsDestructor' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function release(Guard $g): int {
                        unset($g);
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - The context is pure but destroying $g (Guard::__destruct) requires',
            ],
            'anOverwrittenVariableRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function swap(Guard $a, Guard $b): Guard {
                        $a = $b;
                        return $a;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - The context is pure but destroying the old value of $a (Guard::__destruct) requires',
            ],
            'rebindingAReferenceRunsTheOldValuesDestructor' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function &borrowText(string &$value): string {
                        return $value;
                    }

                    /** @psalm-pure */
                    function rebind(Guard $guard, string $value): void {
                        $guard = &borrowText($value);
                    }',
                'error_message' => 'destroying the old value of $guard (Guard::__destruct) requires',
            ],
            'aVariableReassignedInALoopRunsTheDestructorOfThePreviousValue' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param list<int> $ids
                     */
                    function each(array $ids): int {
                        $n = 0;
                        foreach ($ids as $id) {
                            $g = new Guard();
                            $n += $id;
                        }
                        return $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:29 - The context is pure but destroying the old value of $g (Guard::__destruct) requires',
            ],
            'anOverwrittenPropertyRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        private ?Guard $guard = null;

                        /** @psalm-external-mutation-free */
                        public function replace(Guard $g): void {
                            $this->guard = $g;
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - The context is read-props|write-this-props|write-refs but destroying the old value of $this->guard (Guard::__destruct) requires',
            ],
            'anUnsetPropertyRunsTheDestructorOfItsValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        public ?Guard $guard = null;

                        /** @psalm-external-mutation-free */
                        public function drop(): void {
                            unset($this->guard);
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - The context is read-props|write-this-props|write-refs but destroying $this->guard (Guard::__destruct) requires',
            ],
            'anUnsetArrayElementRunsTheDestructorOfItsValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        /** @var array<string, Guard> */
                        private array $guards = [];

                        /** @psalm-external-mutation-free */
                        public function evict(string $key): void {
                            unset($this->guards[$key]);
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - The context is read-props|write-this-props|write-refs but destroying $this->guards[$key] (Guard::__destruct) requires',
            ],
            'anOverwrittenArrayElementRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        /** @var array<string, Guard> */
                        private array $guards = [];

                        /** @psalm-external-mutation-free */
                        public function put(string $key, Guard $g): void {
                            $this->guards[$key] = $g;
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:29 - The context is read-props|write-this-props|write-refs but destroying the old value of $this->guards[$key] (Guard::__destruct) requires',
            ],
            'anOverwrittenKeyOfAShapeRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{guard: Guard, count: int} $a
                     * @return array{guard: Guard, count: int}
                     */
                    function replaceGuard(array $a): array {
                        $a["guard"] = new Guard();
                        return $a;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - The context is pure but destroying the old value of $a[\'guard\'] (Guard::__destruct) requires',
            ],
            'anOverwrittenOptionalKeyOfAShapeRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{guard?: Guard, count: int} $a
                     * @return array{guard: null, count: int}
                     */
                    function clearGuard(array $a): array {
                        $a["guard"] = null;
                        return $a;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - The context is pure but destroying the old value of $a[\'guard\'] (Guard::__destruct) requires',
            ],
            'anOverwrittenUnlistedKeyOfAnUnsealedShapeRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{count: int, ...<string, Guard>} $a
                     * @return array{count: int, ...<string, Guard|null>}
                     */
                    function clearOther(array $a): array {
                        $a["other"] = null;
                        return $a;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - The context is pure but destroying the old value of $a[\'other\'] (Guard::__destruct) requires',
            ],
            'anOverwrittenComputedKeyOfAShapeRunsTheDestructorsOfAllItsValues' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    /**
                     * @psalm-pure
                     * @param array{guard: Guard, count: int} $a
                     * @param "guard"|"count" $key
                     */
                    function clear(array $a, string $key): array {
                        $a[$key] = null;
                        return $a;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - The context is pure but destroying the old value of $a[$key] (Guard::__destruct) requires',
            ],
            'anOverwrittenStaticPropertyRunsTheDestructorOfItsOldValue' => [
                'code' => '<?php
                    final class Guard {
                        public function __destruct() { echo "released"; }
                    }

                    final class Holder {
                        private static ?Guard $shared = null;

                        /** @psalm-capabilities read-globals|write-globals */
                        public static function share(Guard $g): void {
                            self::$shared = $g;
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29 - The context is read-globals|write-globals but destroying the old value of Holder::$shared (Guard::__destruct) requires',
            ],
            'generatorWithoutAKnownPurityIsImpureToIterate' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param Generator<int, int> $g
                     */
                    function sum(Generator $g): int {
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34 - The context is pure but iterating over Generator<int, int, mixed, mixed> requires impure',
            ],
            'callingAGeneratorFunctionCostsItsBody' => [
                'code' => '<?php
                    /**
                     * @psalm-capabilities io
                     * @return Generator<int, int>
                     */
                    function ioGen(): Generator { echo "x"; yield 1; return 0; }

                    /** @psalm-capabilities write-globals */
                    function make(): Generator {
                        return ioGen();
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32 - The context is write-globals but function call on iogen requires io',
            ],
            'iteratingAnIoGeneratorNeedsIo' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     * @param Generator[io]<int, int, mixed, mixed> $g
                     */
                    function sum(Generator $g): int {
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34 - The context is read-props|write-this-props|write-refs but iterating over Generator[io]<int, int, mixed, mixed> requires io',
            ],
            'resumingAnIoGeneratorNeedsIo' => [
                'code' => '<?php
                    /**
                     * @psalm-external-mutation-free
                     * @param Generator[io]<int, int, mixed, mixed> $g
                     */
                    function step(Generator $g): void {
                        $g->next();
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The context is read-props|write-this-props|write-refs but method Generator::next requires io',
            ],
            'generatorPurityTemplateIsCovariant' => [
                'code' => '<?php
                    /**
                     * @psalm-pure
                     * @param Closure[_](): int $f
                     * @return Generator<int, int>
                     */
                    function polyGen(Closure $f): Generator { yield $f(); return 0; }

                    /**
                     * @psalm-external-mutation-free
                     * @param Generator[pure]<int, int, mixed, mixed> $g
                     */
                    function sumGiven(Generator $g): int {
                        $s = 0;
                        foreach ($g as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-capabilities io */
                    function pass(): int {
                        return sumGiven(polyGen(function (): int { echo "y"; return 1; }));
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:41 - Argument 1 of sumGiven expects Generator[pure]<int, int, mixed, mixed>, but Generator[io]<int, int, mixed, mixed> provided',
            ],
            'iteratorMethodsMustFitTheBoundPurityTemplate' => [
                'code' => '<?php
                    /** @implements Iterator[pure]<int, int> */
                    final class Reader implements Iterator {
                        /** @psalm-mutation-free */
                        public function current(): int { return 1; }
                        /** @psalm-mutation-free */
                        public function key(): int { return 1; }
                        public function next(): void { echo "read"; }
                        /** @psalm-mutation-free */
                        public function rewind(): void {}
                        /** @psalm-mutation-free */
                        public function valid(): bool { return false; }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:33 - Iterator::next is read-props, but Reader::next additionally requires write-this-props|write-props|read-globals|write-globals|write-refs|io|time',
            ],
            'iteratorMethodsMustFitThePurityTemplateBoundThroughAnAbstractClass' => [
                'code' => '<?php
                    /**
                     * @psalm-purity-template P
                     * @implements Iterator[P]<int, int>
                     */
                    abstract class Base implements Iterator {}

                    /** @extends Base[pure] */
                    final class Counter extends Base {
                        private int $i = 0;
                        /** @psalm-mutation-free */
                        public function current(): int { return $this->i; }
                        /** @psalm-mutation-free */
                        public function key(): int { return $this->i; }
                        /** @psalm-capabilities read-props|write-this-props */
                        public function next(): void { $this->i++; }
                        /** @psalm-mutation-free */
                        public function rewind(): void {}
                        /** @psalm-mutation-free */
                        public function valid(): bool { return $this->i < 3; }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Iterator::next is read-props, but Counter::next additionally requires write-this-props',
            ],
            'iteratorPurityBoundFromTheMethodsIsUsedForSubtyping' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<int, int>
                     * @psalm-external-mutation-free
                     */
                    final class Counter implements Iterator {
                        private int $i = 0;
                        public function current(): int { return $this->i; }
                        public function key(): int { return $this->i; }
                        public function next(): void { $this->i++; }
                        public function rewind(): void { $this->i = 0; }
                        public function valid(): bool { return $this->i < 3; }
                    }

                    /**
                     * @psalm-external-mutation-free
                     * @param Iterator[pure]<int, int> $it
                     */
                    function sum(Iterator $it): int {
                        $s = 0;
                        foreach ($it as $x) {
                            $s += $x;
                        }
                        return $s;
                    }

                    /** @psalm-external-mutation-free */
                    function pass(Counter $c): int {
                        return sum($c);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:29:36 - Argument 1 of sum expects Iterator[pure]<int, int>, but Counter provided',
            ],
            'aDiscardedNewObjectRunsItsDestructor' => [
                'code' => '<?php
                    final class Guard {
                        /** @psalm-pure */
                        public function __construct() {}
                        public function __destruct() { echo "released"; }
                    }

                    /** @psalm-pure */
                    function guarded(): int {
                        new Guard();
                        return 1;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - The context is pure but destroying the discarded new object (Guard::__destruct) requires',
            ],
            'iteratingAnIterableIsImpureByDefault' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function count_them(iterable $xs): int {
                        $n = 0;
                        foreach ($xs as $_) {
                            $n++;
                        }
                        return $n;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:34 - The context is pure but iterating over iterable<mixed, mixed> requires impure',
            ],
            'iteratingAnIoIterableNeedsIo' => [
                'code' => '<?php
                    /**
                     * @psalm-capabilities write-props
                     * @param iterable[read-props|io]<int, int> $xs
                     */
                    function sum(iterable $xs): int {
                        $s = 0;
                        foreach ($xs as $x) {
                            $s += $x;
                        }
                        return $s;
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:34 - The context is write-props but iterating over iterable[read-props|io]<int, int> requires read-props|io',
            ],
            'anImpureIteratorIsNotAPureIterable' => [
                'code' => '<?php
                    /** @param iterable[pure]<int, int> $xs */
                    function sum(iterable $xs): int {
                        return 0;
                    }

                    /** @param Iterator[io]<int, int> $it */
                    function pass(Iterator $it): int {
                        return sum($it);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Argument 1 of sum expects iterable[pure]<int, int>, but Iterator[io]<int, int> provided',
            ],
            'anImpureIterableIsNotAPureIterable' => [
                'code' => '<?php
                    /** @param iterable[pure]<int, int> $xs */
                    function sum(iterable $xs): int {
                        return 0;
                    }

                    /** @param iterable<int, int> $xs */
                    function pass(iterable $xs): int {
                        return sum($xs);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - Argument 1 of sum expects iterable[pure]<int, int>, but iterable<int, int> provided',
            ],
            'chainingAMethodReturningANewObjectCostsWriteProps' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /** @psalm-external-mutation-free */
                        public function inc(): self {
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-mutation-free */
                        public function copy(): static {
                            return new static();
                        }

                        /** @psalm-external-mutation-free */
                        public function incCopy(): self {
                            return $this->copy()->inc();
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:36 - The context is read-props|write-this-props|write-refs but method Counter::inc requires write-props',
            ],
            'chainingAnOverridableMethodReturningStaticCostsWriteProps' => [
                'code' => '<?php
                    abstract class Counter {
                        public int $n = 0;

                        /** @psalm-external-mutation-free */
                        public function inc(): static {
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-external-mutation-free */
                        public function incTwice(): static {
                            return $this->inc()->inc();
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - The context is read-props|write-this-props|write-refs but method Counter::inc requires write-props',
            ],
            'methodDeclaringThisMustReturnThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this */
                        public function copy(): static {
                            return clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
            ],
            'overrideOfMethodDeclaringThisMustReturnThis' => [
                'code' => '<?php
                    abstract class Counter {
                        /** @return $this */
                        abstract public function inc(): static;
                    }

                    final class Copying extends Counter {
                        #[Override]
                        public function inc(): static {
                            return clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'$this\' for Copying::inc requires returning $this, but this may return another object',
            ],
            'nullableThisMustReturnThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return ?$this */
                        public function copy(): ?static {
                            return new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'?$this\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'thisOrNullMustReturnThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this|null */
                        public function copy(): ?static {
                            return new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'$this|null\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'thisOrAnotherClassMustReturnThisForItsOwnObjects' => [
                'code' => '<?php
                    final class Other {}

                    final class Counter {
                        /** @return $this|Other */
                        public function copy(): static|Other {
                            return new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:36 - The declared return type \'$this|Other\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideOfMethodDeclaringNullableThisMustReturnThis' => [
                'code' => '<?php
                    abstract class Counter {
                        /** @return ?$this */
                        abstract public function inc(): ?static;
                    }

                    final class Copying extends Counter {
                        #[Override]
                        public function inc(): ?static {
                            return new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'?$this\' for Copying::inc requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ternaryWithABranchNotReturningNullableThisIsNotThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return ?$this */
                        public function copyIf(bool $v): ?static {
                            return $v ? $this : new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'?$this\' for Counter::copyIf requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'matchWithAnArmNotReturningNullableThisIsNotThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return ?$this */
                        public function copyIf(int $v): ?static {
                            return match ($v) {
                                0 => $this,
                                1 => null,
                                default => clone $this,
                            };
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'?$this\' for Counter::copyIf requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmReturnWithThisAsAMemberMustReturnThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @psalm-return ?$this */
                        public function copy(): ?static {
                            return clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'?$this\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callOfAMethodNotGivingBackThisIsNotThisAsAMember' => [
                'code' => '<?php
                    final class Counter {
                        /** @return static */
                        public function copy(): static {
                            return clone $this;
                        }

                        /** @return ?$this */
                        public function copyMaybe(): ?static {
                            return $this->copy();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'?$this\' for Counter::copyMaybe requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callOfAMethodWithThisAsAMemberOnAnotherObjectIsNotThisAsAMember' => [
                'code' => '<?php
                    final class Finder {
                        /** @return ?$this */
                        public function find(): ?static {
                            return $this;
                        }

                        /** @return ?$this */
                        public function other(self $o): ?static {
                            return $o->find();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'?$this\' for Finder::other requires returning $this, but this may return another object',
                'error_levels' => ['LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'thisMemberNextToATemplateBoundToAScalarMustReturnThis' => [
                'code' => '<?php
                    /** @template T of string */
                    final class Holder {
                        /** @return $this|T */
                        public function get(): object|string {
                            return new static();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - The declared return type \'$this|T\' for Holder::get requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templateObjectReturnedAsThisMemberIsNotThis' => [
                'code' => '<?php
                    /** @template T of Counter */
                    class Counter {
                        /**
                         * @param T $other
                         * @return ?$this
                         */
                        public function other(object $other): ?static {
                            return $other;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:36 - The declared return type \'?$this\' for Counter::other requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ternaryWithABranchNotReturningThisIsNotThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this */
                        public function copyIf(bool $v): static {
                            return $v ? $this : clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'$this\' for Counter::copyIf requires returning $this, but this may return another object',
            ],
            'shortTernaryWithAConditionNotReturningThisIsNotThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this */
                        public function otherOrThis(?self $other): static {
                            return $other ?: $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'$this\' for Counter::otherOrThis requires returning $this, but this may return another object',
            ],
            'matchWithAnArmNotReturningThisIsNotThis' => [
                'code' => '<?php
                    final class Counter {
                        /** @return $this */
                        public function copyIf(int $v): static {
                            return match ($v) {
                                0 => $this,
                                default => clone $this,
                            };
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'$this\' for Counter::copyIf requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableThatMayHoldAnotherObjectIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save(bool $copy) {
                            $result = $this;
                            if ($copy) {
                                $result = clone $this;
                            }
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'parameterThatMayBeAssignedThisIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @param static $result
                         * @return $this
                         */
                        public function save(A $result, bool $own) {
                            if ($own) {
                                $result = $this;
                            }
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableWrittenByAForeachIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save() {
                            $result = $this;
                            foreach ([clone $this] as $result) {
                            }
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableWrittenByAListIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save() {
                            $result = $this;
                            [$result] = [clone $this];
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableWrittenByAClosureIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save() {
                            $result = $this;
                            (function () use (&$result): void {
                                $result = clone $this;
                            })();
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableKeptFromAnotherCallIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save(bool $own) {
                            static $result;
                            if ($own) {
                                $result = $this;
                            }
                            /** @var static $result */
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'globalVariableIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save(bool $own) {
                            global $result;
                            if ($own) {
                                $result = $this;
                            }
                            /** @var static $result */
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableWrittenByReferenceIsNotThis' => [
                'code' => '<?php
                    class A {
                        /** @param static $other */
                        private function copyInto(A &$other): void {
                            $other = clone $this;
                        }

                        /**
                         * @return $this
                         */
                        public function save() {
                            $result = $this;
                            $this->copyInto($result);
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableThatExtractMayWriteIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save(array $values) {
                            $result = $this;
                            extract($values);
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableThatAVariableVariableMayWriteIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function save(string $name) {
                            $result = $this;
                            $$name = clone $this;
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'variableThatAVariableVariablePassedByReferenceMayWriteIsNotThis' => [
                'code' => '<?php
                    class A {
                        /** @param mixed $other */
                        private function copyInto(&$other): void {
                            $other = clone $this;
                        }

                        /**
                         * @return $this
                         */
                        public function save(string $name) {
                            $result = $this;
                            $this->copyInto($$name);
                            return $result;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
            ],
            'pseudoMethodOfAMixinOfAnInterfaceIsNotThis' => [
                'code' => '<?php
                    /** @method $this active() */
                    class Query {
                        /** @param array<mixed> $arguments */
                        public function __call(string $method, array $arguments): mixed {
                            return $this;
                        }
                    }

                    /** @mixin Query */
                    interface Queried {}

                    class A {
                        /** @return $this */
                        public function get() {
                            if ($this instanceof Queried) {
                                return $this->active();
                            }
                            return $this;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfOneTypeOfThisThatAnotherImplementsIsNotThis' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return $this
                         */
                        public function get() {
                            if ($this instanceof C || $this instanceof B) {
                                return $this->copy();
                            }
                            return $this;
                        }
                    }

                    class B extends A {
                        /** @return static */
                        public function copy() {
                            return clone $this;
                        }
                    }

                    /** @method $this copy() */
                    class C extends A {
                        /** @param array<mixed> $arguments */
                        public function __call(string $method, array $arguments): mixed {
                            return $this;
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mutationFreeWriteThroughAPseudoMethodReturningThis' => [
                'code' => '<?php
                    /** @method $this named(string $name) */
                    class A {
                        public int $count = 0;

                        /**
                         * @param array<mixed> $arguments
                         * @psalm-mutation-free
                         */
                        public function __call(string $method, array $arguments): mixed {
                            return $this;
                        }

                        /** @psalm-mutation-free */
                        public function init(): void {
                            $this->named("a")->count = 1;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodReturningStaticIsNotThis' => [
                'code' => '<?php
                    /** @method static copy() */
                    class A {
                        /** @param array<mixed> $arguments */
                        public function __call(string $method, array $arguments): mixed {
                            return clone $this;
                        }

                        /** @return $this */
                        public function get() {
                            return $this->copy();
                        }
                    }',
                'error_message' => 'requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackAnArgumentThatIsNotThisIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @return T
                     */
                    function same($value) {
                        return $value;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copy(): static {
                            return same(clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
            ],
            'functionGivingBackOneOfTwoArgumentsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     * @param T $b
                     * @return T
                     */
                    function either($a, $b) {
                        return rand(0, 1) ? $a : $b;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copyMaybe(): static {
                            return either($this, clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'$this\' for Counter::copyMaybe requires returning $this, but this may return another object',
            ],
            'functionGivingBackWhatItsCallbackReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $value
                     * @param callable(): T $make
                     * @return T
                     */
                    function orMake($value, callable $make) {
                        return rand(0, 1) ? $value : $make();
                    }

                    final class Counter {
                        /** @return $this */
                        public function copyMaybe(): static {
                            return orMake($this, fn() => clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'$this\' for Counter::copyMaybe requires returning $this, but this may return another object',
            ],
            'methodGivingBackAClassTemplateIsNotThis' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /**
                         * @param T $_other
                         * @return T
                         */
                        public function get($_other) {
                            return $this->value;
                        }
                    }

                    final class Counter {
                        /** @return $this */
                        public function copy(): static {
                            return (new Box(clone $this))->get($this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
            ],
            'functionWithAConditionalReturnSelectingAnotherArgumentIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template U
                     * @param T $a
                     * @param U $b
                     * @return ($first is true ? T : U)
                     */
                    function choose(bool $first, $a, $b) {
                        return $first ? $a : $b;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copy(): static {
                            return choose(false, $this, clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
            ],
            'staticCallOnSeveralClassesGivingBackThisOnlyInOneIsNotThis' => [
                'code' => '<?php
                    final class Fresh {
                        /** @param mixed $_value */
                        public static function get($_value): Counter {
                            return new Counter();
                        }
                    }

                    final class Same {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function get($value) {
                            return $value;
                        }
                    }

                    final class Counter {
                        /**
                         * @param class-string<Fresh>|class-string<Same> $helper
                         * @return $this
                         */
                        public function via(string $helper): static {
                            return $helper::get($this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:26:36 - The declared return type \'$this\' for Counter::via requires returning $this, but this may return another object',
            ],
            'functionGivingBackANamedVariadicArgumentIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $first
                     * @param T ...$rest
                     * @return T
                     */
                    function pick($first, ...$rest) {
                        return $rest ? $rest[array_key_last($rest)] : $first;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copyMaybe(): static {
                            return pick($this, $this, other: clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'$this\' for Counter::copyMaybe requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackAnUnpackedThisArgumentIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $first
                     * @param T ...$rest
                     * @return T
                     */
                    function pick($first, ...$rest) {
                        return $rest ? $rest[array_key_last($rest)] : $first;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copyMaybe(): static {
                            return pick($this, ...[clone $this]);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'$this\' for Counter::copyMaybe requires returning $this, but this may return another object',
            ],
            'functionWithAConditionalReturnGivingBackAnArgumentThatIsNotThisIsNotThis' => [
                'code' => '<?php
                    /** @template T */
                    final class Proxy {
                        /** @param T $target */
                        public function __construct(public $target) {}
                    }

                    /**
                     * @template TValue
                     * @param TValue $value
                     * @param (callable(TValue): mixed)|null $callback
                     * @return ($callback is null ? Proxy<TValue> : TValue)
                     */
                    function tap($value, $callback = null) {
                        if ($callback === null) {
                            return new Proxy($value);
                        }
                        $callback($value);
                        return $value;
                    }

                    final class Counter {
                        /** @return $this */
                        public function copy(): static {
                            return tap(clone $this, function (Counter $_c): void {});
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:25:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnGivingBackAnotherArgumentThanThisIsNotThis' => [
                'code' => '<?php
                    /** @template T */
                    final class Proxy {
                        /** @param T $target */
                        public function __construct(public $target) {}
                    }

                    final class Helper {
                        /**
                         * @template TValue
                         * @param object $_context
                         * @param TValue $value
                         * @param (callable(TValue): mixed)|null $callback
                         * @return ($callback is null ? Proxy<TValue> : TValue)
                         */
                        public function tap(object $_context, $value, $callback = null) {
                            if ($callback === null) {
                                return new Proxy($value);
                            }
                            $callback($value);
                            return $value;
                        }
                    }

                    final class Counter {
                        /** @return $this */
                        public function copy(Helper $helper): static {
                            return $helper->tap($this, clone $this, function (Counter $_c): void {});
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:28:36 - The declared return type \'$this\' for Counter::copy requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnSelectingAStaticBranchIsNotThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return ($copy is true ? static : $this) */
                        public function get(bool $copy): static {
                            return $copy ? clone $this : $this;
                        }

                        /** @return $this */
                        public function same(): static {
                            return $this->get(true);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnNotKnowingItsBranchIsNotThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return ($copy is true ? static : $this) */
                        public function get(bool $copy): static {
                            return $copy ? clone $this : $this;
                        }

                        /** @return $this */
                        public function same(bool $copy): static {
                            return $this->get($copy);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnSelectingItsThisBranchOnAnotherObjectIsNotThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return ($copy is true ? static : $this) */
                        public function get(bool $copy): static {
                            return $copy ? clone $this : $this;
                        }

                        /** @return $this */
                        public function same(): static {
                            return (new self())->get(false);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnWhoseOtherBranchAcceptsAnotherInstanceIsNotThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($copy is true ? static : $this) */
                        public function get(bool $copy): static {
                            return $copy ? clone $this : $this;
                        }

                        /** @return $this */
                        public function same(): static {
                            return $this->get(false);
                        }
                    }

                    final class CachedRoute extends Route {
                        #[Override]
                        public function get(bool $copy): static {
                            return clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnOnATemplateIsNotThis' => [
                'code' => '<?php
                    final class Route {
                        /**
                         * @template T
                         * @param T $value
                         * @return (T is int ? $this : T)
                         */
                        public function with(mixed $value): mixed {
                            return is_int($value) ? $this : $value;
                        }

                        /** @return $this */
                        public function same(): static {
                            return $this->with(1);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithAConditionalReturnReturningAnotherObjectForItsThisBranchIsNotThis' => [
                'code' => '<?php
                    final class Route {
                        /** @return ($seconds is null ? int : $this) */
                        public function lock(?int $seconds = null): int|static {
                            return $seconds === null ? 0 : clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - The declared return type \'($seconds is null ? int : $this)\' for Route::lock requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodWithANestedConditionalReturnReturningAnotherObjectForItsThisBranchIsNotThis' => [
                'code' => '<?php
                    /** @template TParent */
                    final class ArrayDef {}

                    final class Builder {
                        /**
                         * @template T of \'array\'|\'self\'|\'int\'
                         * @param T $type
                         * @return (T is \'array\' ? ArrayDef<$this> : (T is \'self\' ? $this : int))
                         */
                        public function node(string $type): ArrayDef|int|static {
                            return match ($type) {
                                \'array\' => new ArrayDef(),
                                \'self\' => clone $this,
                                default => 0,
                            };
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36 - The declared return type \'(T is \'array\' ? ArrayDef<$this> : (T is \'self\' ? $this : int))\' for Builder::node requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideReturningAnotherObjectForTheThisBranchOfItsParentIsNotThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($seconds is null ? int : $this) */
                        public function lock(?int $seconds = null): int|static {
                            return $seconds === null ? 0 : $this;
                        }

                        /** @return $this */
                        public function withoutLock(): static {
                            return $this->lock(0);
                        }
                    }

                    final class CachedRoute extends Route {
                        #[Override]
                        public function lock(?int $seconds = null): int|static {
                            return clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:36 - The declared return type \'($seconds is null ? int : $this)\' for CachedRoute::lock requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideRedeclaringAConditionalWhoseThisBranchItsParentDoesNotHaveIsNotThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($copy is true ? int : $this) */
                        public function get(bool $copy): int|static {
                            return $copy ? 0 : $this;
                        }

                        /** @return $this */
                        public function same(): static {
                            return $this->get(false);
                        }
                    }

                    final class SwappedRoute extends Route {
                        /** @return ($copy is true ? $this : static) */
                        #[Override]
                        public function get(bool $copy): static {
                            return $copy ? $this : clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:36 - The declared return type \'($copy is true ? int : $this)\' for SwappedRoute::get requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overrideRedeclaringAConditionalWhoseThisBranchItsGrandparentDoesNotHaveIsNotThis' => [
                'code' => '<?php
                    class Route {
                        /** @return ($copy is true ? int : $this) */
                        public function get(bool $copy): int|static {
                            return $copy ? 0 : $this;
                        }
                    }

                    class SignedRoute extends Route {}

                    final class SwappedRoute extends SignedRoute {
                        /** @return ($copy is true ? $this : static) */
                        #[Override]
                        public function get(bool $copy): static {
                            return $copy ? $this : clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'($copy is true ? int : $this)\' for SwappedRoute::get requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'implementationRedeclaringAConditionalWhoseThisBranchItsInterfaceDoesNotHaveIsNotThis' => [
                'code' => '<?php
                    interface Lockable {
                        /** @return ($copy is true ? int : $this) */
                        public function lock(bool $copy): int|static;
                    }

                    final class Lock implements Lockable {
                        /** @return ($copy is true ? $this : static) */
                        #[Override]
                        public function lock(bool $copy): static {
                            return $copy ? $this : clone $this;
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:36 - The declared return type \'($copy is true ? int : $this)\' for Lock::lock requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatAClosureReturningAnotherObjectReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function copyMaybe(bool $b): static {
                            return run(function () use ($b) {
                                if ($b) {
                                    return $this;
                                }
                                return clone $this;
                            });
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Route::copyMaybe requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatAFirstClassCallableOfAMethodNotReturningThisReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        public function copy(): static {
                            return clone $this;
                        }

                        /** @return $this */
                        public function same(): static {
                            return run($this->copy(...));
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionGivingBackWhatAnArrowFunctionReturningAnotherObjectReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return run(fn() => clone $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatItsCallbackOrADefaultReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @param R $default
                     * @return R
                     */
                    function orDefault(callable $callback, mixed $default): mixed {
                        return rand(0, 1) ? $default : $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return orDefault(fn() => $this, new self());
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatACallbackTakingTheTemplateByReferenceReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(R&): R $callback
                     * @param R $value
                     * @return R
                     */
                    function modify(callable $callback, mixed $value): mixed {
                        $callback($value);
                        return $value;
                    }

                    final class Route {
                        /** @return $this */
                        public function same(): static {
                            return modify(function (Route &$route): Route {
                                $route = clone $this;
                                return $this;
                            }, $this);
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatAClosureNotAlwaysReturningThisReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function same(bool $b): static {
                            return run(function () use ($b) {
                                if ($b) {
                                    return $this;
                                }
                                return;
                            });
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'functionGivingBackWhatAClosureEndingWithoutAReturnReturnsIsNotThis' => [
                'code' => '<?php
                    /**
                     * @template R
                     * @param callable(): R $callback
                     * @return R
                     */
                    function run(callable $callback): mixed {
                        return $callback();
                    }

                    final class Route {
                        /** @return $this */
                        public function same(bool $b): static {
                            return run(function () use ($b) {
                                if ($b) {
                                    return $this;
                                }
                            });
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:36 - The declared return type \'$this\' for Route::same requires returning $this, but this may return another object',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'assigningToAPropertyOfATernaryOfThisWritesThisProps' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /** @psalm-mutation-free */
                        public function reset(bool $v): void {
                            ($v ? $this : $this)->n = 0;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - The context is read-props but property assignment requires write-this-props',
            ],
            'appendingToAPropertyOfATernaryOfThisWritesThisProps' => [
                'code' => '<?php
                    final class Counter {
                        /** @var list<int> */
                        public array $a = [];

                        /** @psalm-mutation-free */
                        public function add(bool $v): void {
                            ($v ? $this : $this)->a[] = 0;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - The context is read-props but property assignment requires write-this-props',
            ],
            'passingAPropertyOfATernaryOfThisByReferenceWritesThisProps' => [
                'code' => '<?php
                    final class Counter {
                        /** @var list<int> */
                        public array $a = [];

                        /** @psalm-mutation-free */
                        public function sortIt(bool $v): void {
                            sort(($v ? $this : $this)->a);
                        }
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - The context is read-props but function call on sort requires write-this-props',
            ],
            'callingAMutatingMethodOnATernaryOfThisWritesThisProps' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;

                        /**
                         * @return $this
                         * @psalm-external-mutation-free
                         */
                        public function inc(): static {
                            $this->n++;
                            return $this;
                        }

                        /** @psalm-mutation-free */
                        public function incIf(bool $v): void {
                            ($v ? $this : $this)->inc();
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29 - The context is read-props but method Counter::inc requires write-this-props',
            ],
            'purityArgumentsGoInBrackets' => [
                'code' => '<?php
                    /** @param Traversable<int, int, pure> $t */
                    function f(Traversable $t): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:32 - Purity arguments are given in brackets, before the type parameters: Traversable[pure]<...> instead of Traversable<..., pure',
            ],
            'emptyPurityBracketsAreNotPure' => [
                'code' => '<?php
                    /** @param Traversable[]<int, int> $t */
                    function f(Traversable $t): void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'tooManyPurityArguments' => [
                'code' => '<?php
                    /** @param Traversable[pure, io]<int, int> $t */
                    function f(Traversable $t): void {}',
                'error_message' => 'Traversable[pure, io]<int, int> has too many purity params, expecting 1',
            ],
            'aTypeArgumentInThePurityPosition' => [
                'code' => '<?php
                    /** @implements IteratorAggregate<int, string, int> */
                    final class Bag implements IteratorAggregate {
                        public function getIterator(): Iterator {
                            return new ArrayIterator([]);
                        }
                    }',
                'error_message' => 'Bag has too many template params when extending IteratorAggregate, expecting 2',
            ],
            'aTypeArgumentTooManyIsNotCountedAgainstThePurityTemplate' => [
                'code' => '<?php
                    /** @param Traversable<int, string, bool> $t */
                    function f(Traversable $t): void {}',
                'error_message' => 'Traversable<int, string, bool> has too many template params, expecting 2',
            ],
            'aMissingTypeArgumentIsNotCountedAgainstThePurityTemplate' => [
                'code' => '<?php
                    /**
                     * @template K
                     * @template V
                     * @psalm-purity-template P
                     */
                    interface Pairs {}

                    /** @param Pairs<int> $p */
                    function f(Pairs $p): void {}',
                'error_message' => 'Pairs has missing template params, expecting 2',
            ],
            'appendingToAPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        public array $items = [];

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        $box->get()->items[] = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - The context is read-props but property assignment requires write-props',
            ],
            'settingAKeyOfAPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        $box->get()->items["k"] = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - The context is read-props but property assignment requires write-props',
            ],
            'appendingToANestedPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Inner {
                        /** @var list<int> */
                        public array $items = [];
                    }

                    final class Box {
                        public function __construct(public Inner $inner) {}

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        $box->get()->inner->items[] = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:25 - The context is read-props but property assignment requires write-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'appendingToAPropertyOfAnotherObjectFromThisWritesProps' => [
                'code' => '<?php
                    final class Inner {
                        /** @var list<int> */
                        public array $items = [];
                    }

                    final class Box {
                        public function __construct(private Inner $inner) {}

                        /** @psalm-mutation-free */
                        public function getInner(): Inner {
                            return $this->inner;
                        }

                        /** @psalm-external-mutation-free */
                        public function add(): void {
                            $this->getInner()->items[] = 5;
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29 - The context is read-props|write-this-props|write-refs but property assignment requires write-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unsettingAnElementOfAPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = [];

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        unset($box->get()->items["k"]);
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:31 - The context is read-props but unsetting a property on a mutable object requires write-props',
            ],
            'concatenatingToAPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        public string $s = "";

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        $box->get()->s .= "x";
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:25 - The context is read-props but property assignment requires write-props',
            ],
            'addingToAnElementOfAPropertyOfACallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        /** @var array<string, int> */
                        public array $items = ["k" => 0];

                        /** @psalm-mutation-free */
                        public function get(): Box {
                            return $this;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        $box->get()->items["k"] += 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - The context is read-props but property assignment requires write-props',
            ],
            'appendingToAPropertyOfAStaticCallResultWritesProps' => [
                'code' => '<?php
                    final class Box {
                        /** @var list<int> */
                        public array $items = [];

                        /** @psalm-pure */
                        public static function of(Box $box): Box {
                            return $box;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function f(Box $box): void {
                        Box::of($box)->items[] = 5;
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:25 - The context is read-props but property assignment requires write-props',
            ],
            'unseededMt19937ReadsRandomness' => [
                'code' => '<?php
                    use Random\Engine\Mt19937;

                    /** @psalm-capabilities write-props */
                    function engine(): Mt19937 {
                        return new Mt19937();
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'randomizerAdvancesItsEngine' => [
                'code' => '<?php
                    use Random\Randomizer;

                    /** @psalm-capabilities read-props|io */
                    function pick(Randomizer $randomizer): int {
                        return $randomizer->getInt(0, 10);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'methodCalledByAnUnknownNameOfAClassWithoutAContractIsImpure' => [
                'code' => '<?php
                    final class Conn {
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props */
                    function call(Conn $conn, string $name): mixed {
                        return $conn->{$name}("k");
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameMayDoWhatTheClassContractAllows' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|io */
                    function call(Conn $conn, string $name): mixed {
                        return $conn->{$name}("k");
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodMayDoWhatTheClassContractAllows' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|io */
                    function call(Conn $conn, string $name): mixed {
                        $callable = [$conn, $name];
                        return $callable("k");
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameMayWriteAReferenceParamPassed' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|write-refs|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|io */
                    function call(Conn $conn, string $name, string &$out): mixed {
                        return $conn->{$name}($out);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameOnAnIntersectionWithAPartWithoutAContractIsImpure' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props */
                    interface Named {
                        /** @psalm-capabilities read-props */
                        public function name(): string;
                    }

                    interface Unknown {
                        /** @psalm-impure */
                        public function run(): void;
                    }

                    /** @psalm-capabilities read-props */
                    function call(Named&Unknown $object, string $name): mixed {
                        return $object->{$name}();
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameOfAMarkerInterfaceIsImpure' => [
                'code' => '<?php
                    interface Marker {}

                    /** @psalm-capabilities read-props */
                    function call(Marker $object, string $name): mixed {
                        return $object->{$name}();
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodOfAMarkerInterfaceIsImpure' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    interface Logs {}

                    interface Marker {}

                    /** @psalm-capabilities read-props|io */
                    function call(Logs&Marker $object, string $name): void {
                        $callable = [$object, $name];
                        $callable();
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCalledByAnUnknownNameOnAnIntersectionMayDoWhatAnyPartAllows' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    interface Logs {}

                    /** @psalm-capabilities read-props|write-this-props */
                    interface Counts {}

                    /** @psalm-capabilities read-props|io */
                    function call(Logs&Counts $object, string $name): mixed {
                        return $object->{$name}();
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:32 - The context is read-props|io but method (Logs&Counts)::{unknown} requires write-props|io',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodOnAnIntersectionMayDoWhatAnyPartAllows' => [
                'code' => '<?php
                    /** @psalm-capabilities io */
                    interface Logs {}

                    /** @psalm-capabilities read-props|write-this-props */
                    interface Counts {}

                    /** @psalm-capabilities read-props|write-props */
                    function call(Counts&Logs $object, string $name): void {
                        $callable = [$object, $name];
                        $callable();
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayOfAMethodOfAnotherPartOfAnIntersectionMayDoWhatItDoes' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props */
                    interface Named {
                        /** @psalm-capabilities read-props */
                        public function name(): string;
                    }

                    /** @psalm-capabilities write-globals */
                    interface Resets {
                        /** @psalm-capabilities write-globals */
                        public function reset(): void;
                    }

                    /** @psalm-capabilities read-props */
                    function resetIt(Named&Resets $object): void {
                        $callable = [$object, "reset"];
                        $callable();
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:25 - The context is read-props but method Resets::reset requires write-globals',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayWithAnUnknownMethodOfThisMayWriteThisProps' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|write-props */
                    final class Counter {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): void {
                            $this->count++;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public function call(string $name): void {
                            [$this, $name]();
                        }
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - The context is read-props|write-props but function call on list{Counter, string} requires write-this-props|write-props',
            ],
            'callableArrayWithAnUnknownMethodOfAVariableMayWriteThisProps' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|write-props */
                    final class Counter {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function increment(): void {
                            $this->count++;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public function call(string $name): void {
                            $callable = [$this, $name];
                            $callable();
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'callableArrayWithAnUnknownMethodOfAnObjectFromGlobalStateWritesGlobals' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|read-globals|write-props|io */
                    function call(string $name): void {
                        /** @var Conn $conn */
                        global $conn;
                        [$conn, $name]("k");
                    }',
                'error_message' => 'requires write-props|write-globals|io',
            ],
            'callableArrayWithAnUnknownMethodMayWriteAPropertyPassed' => [
                'code' => '<?php
                    final class Holder {
                        public string $value = "";
                    }

                    /** @psalm-capabilities read-props|write-refs|io */
                    final class Conn {
                        /** @psalm-capabilities io */
                        public function get(string $k): string {
                            echo $k;
                            return $k;
                        }
                    }

                    /** @psalm-capabilities read-props|io */
                    function call(Conn $conn, string $name, Holder $holder): mixed {
                        $callable = [$conn, $name];
                        return $callable($holder->value);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'pureFunctionCannotReadPropertiesOfAContractedParameter' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class Counter {
                        public int $n = 0;

                        public function inc(): void {
                            $this->n++;
                        }
                    }

                    /** @psalm-pure */
                    function currentCount(Counter $counter): int {
                        return $counter->n;
                    }',
                'error_message' => 'ImpurePropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32 - The context is pure but accessing a property on a mutable object requires read-props',
            ],
            'writeThisPropsCannotReadPropertiesOfAContractedProperty' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class Counter {
                        public int $n = 0;
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    final class Holder {
                        public function __construct(private Counter $counter) {}

                        /** @psalm-capabilities write-this-props */
                        public function current(): int {
                            return $this->counter->n;
                        }
                    }',
                'error_message' => 'ImpurePropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:36 - The context is write-this-props but accessing a property on a mutable object requires read-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'pureFunctionCannotReadNestedPropertiesOfAContractedParameter' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    final class Counter {
                        public int $n = 0;
                    }

                    /** @psalm-capabilities read-props|write-this-props */
                    final class Holder {
                        public function __construct(public Counter $counter) {}
                    }

                    /** @psalm-pure */
                    function currentCount(Holder $holder): int {
                        return $holder->counter->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'objectWhoseConstructorStoresItInGlobalStateIsNotFresh' => [
                'code' => '<?php
                    final class Registered {
                        /** @var list<Registered> */
                        public static array $all = [];
                        public string $label = "";

                        /** @psalm-capabilities read-globals|write-globals */
                        public function __construct() {
                            self::$all[] = $this;
                        }

                        /** @psalm-capabilities write-this-props */
                        public function setLabel(string $label): void {
                            $this->label = $label;
                        }
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function make(): Registered {
                        $object = new Registered();
                        $object->setLabel("a");
                        return $object;
                    }',
                'error_message' => 'method Registered::setLabel requires write-props',
            ],
            'objectWhoseConstructorGivesItToAnotherObjectIsNotFresh' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<object> */
                        public array $items = [];

                        /** @psalm-capabilities read-props|write-this-props */
                        public function add(object $item): void {
                            $this->items[] = $item;
                        }
                    }

                    final class Joined {
                        public string $label = "";

                        /** @psalm-capabilities write-props */
                        public function __construct(Registry $registry) {
                            $registry->add($this);
                        }

                        /** @psalm-capabilities write-this-props */
                        public function setLabel(string $label): void {
                            $this->label = $label;
                        }
                    }

                    /** @psalm-capabilities write-props */
                    function make(Registry $registry): Joined {
                        $object = new Joined($registry);
                        $object->label = "a";
                        return $object;
                    }

                    /** @psalm-capabilities write-this-props */
                    function makeLabelled(Registry $registry): Joined {
                        $object = new Joined($registry);
                        $object->setLabel("a");
                        return $object;
                    }',
                'error_message' => 'constructor Joined::__construct requires write-props',
            ],
            'propertiesOfObjectsWhoseConstructorStoresThemInGlobalStateCostReadProps' => [
                'code' => '<?php
                    final class Registered {
                        /** @var list<Registered> */
                        public static array $all = [];
                        public int $n = 0;

                        /** @psalm-capabilities read-globals|write-globals */
                        public function __construct() {
                            self::$all[] = $this;
                        }
                    }

                    /** @psalm-capabilities read-globals|write-globals */
                    function make(): int {
                        $object = new Registered();
                        return $object->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'propertiesOfAPropertyOfAFreshObjectCostReadProps' => [
                'code' => '<?php
                    final class Counter {
                        public int $n = 0;
                        public ?Counter $next = null;
                    }

                    /** @psalm-pure */
                    function nextCount(Counter $shared): int {
                        $counter = new Counter();
                        $counter->next = $shared;
                        return $counter->next->n;
                    }',
                'error_message' => 'ImpurePropertyFetch',
            ],
            'unannotatedConstructorStoringThisInAStaticPropertyIsNotTrivial' => [
                'code' => '<?php
                    final class Registered {
                        /** @var list<Registered> */
                        public static array $all = [];
                        public int $n = 0;

                        public function __construct() {
                            self::$all[] = $this;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Registered {
                        return new Registered();
                    }',
                'error_message' => 'constructor Registered::__construct requires',
            ],
            'unannotatedConstructorStoringThisInAGlobalIsNotTrivial' => [
                'code' => '<?php
                    final class Global_ {
                        public int $n = 0;

                        public function __construct() {
                            $GLOBALS["last"] = $this;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Global_ {
                        return new Global_();
                    }',
                'error_message' => 'constructor Global_::__construct requires',
            ],
            'unannotatedConstructorCallingAFunctionIsNotTrivial' => [
                'code' => '<?php
                    final class Stamped {
                        public int $at = 0;

                        public function __construct() {
                            $this->at = time();
                        }
                    }

                    /** @psalm-pure */
                    function make(): Stamped {
                        return new Stamped();
                    }',
                'error_message' => 'constructor Stamped::__construct requires',
            ],
            'unannotatedConstructorWithAByReferenceParameterIsNotTrivial' => [
                'code' => '<?php
                    final class Linked {
                        public int $n = 0;

                        /** @param list<int> $sink */
                        public function __construct(array &$sink) {
                            $this->n = 1;
                        }
                    }

                    /** @psalm-pure */
                    function make(): Linked {
                        $sink = [];
                        return new Linked($sink);
                    }',
                'error_message' => 'constructor Linked::__construct requires',
            ],
            'dateTimeImmutableConstructorRequiresTime' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function make(): DateTimeImmutable {
                        return new DateTimeImmutable();
                    }',
                'error_message' => 'constructor DateTimeImmutable::__construct requires time',
            ],
            'dateTimeConstructorRequiresTime' => [
                'code' => '<?php
                    /** @psalm-pure */
                    function make(): DateTime {
                        return new DateTime("2020-01-01");
                    }',
                'error_message' => 'constructor DateTime::__construct requires time',
            ],
            'inheritedTrivialConstructorRunsTheSetHookOfARedeclaredProperty' => [
                'code' => '<?php
                    class Base {
                        public function __construct(public string $label) {}
                    }

                    final class Hooked extends Base {
                        public string $label {
                            set {
                                echo $value;
                                $this->label = $value;
                            }
                        }
                    }

                    /** @psalm-pure */
                    function makeHooked(): Hooked {
                        return new Hooked("a");
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'constructorAssigningAnInterpolatedStringIsNotTrivial' => [
                'code' => '<?php
                    final class A {
                        public string $label;

                        public function __construct(Stringable $value) {
                            $this->label = "{$value}";
                        }
                    }

                    /** @psalm-pure */
                    function makeA(Stringable $value): A {
                        return new A($value);
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'newStaticOfAnExtendableClassIsNotFresh' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Base {
                        public string $label = "";

                        /** @psalm-mutation-free */
                        public function __construct() {}

                        /** @psalm-capabilities write-this-props */
                        public function setLabel(string $label): void {
                            $this->label = $label;
                        }

                        /** @psalm-pure */
                        public static function make(): static {
                            $object = new static();
                            $object->setLabel("a");
                            return $object;
                        }
                    }',
                'error_message' => 'method Base::setLabel requires write-props',
            ],
            'freshObjectHoldingGlobalStateWritesGlobalStateThroughIt' => [
                'code' => '<?php
                    final class Registry {
                        /** @var list<object> */
                        public array $items = [];

                        /** @psalm-capabilities read-props|write-this-props */
                        public function add(object $item): void {
                            $this->items[] = $item;
                        }
                    }

                    final class Holder {
                        public static ?Registry $global = null;
                        public ?Registry $registry;

                        /** @psalm-capabilities read-globals */
                        public function __construct() {
                            $this->registry = self::$global;
                        }

                        /** @psalm-capabilities read-props|write-props */
                        public function addToRegistry(object $item): void {
                            $this->registry?->add($item);
                        }
                    }

                    /** @psalm-capabilities read-globals|write-props */
                    function add(): void {
                        $holder = new Holder();
                        $holder->addToRegistry(new stdClass());
                    }',
                'error_message' => 'method Holder::addToRegistry requires write-props|write-globals',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'theCloneOfAnObjectReachedFromGlobalStateHoldsGlobalState' => [
                'code' => '<?php
                    final class Inner {
                        public int $n = 0;
                    }

                    final class Config {
                        public string $env = "prod";
                        public Inner $inner;
                        public static ?Config $instance = null;

                        /** @psalm-mutation-free */
                        public function __construct() {
                            $this->inner = new Inner();
                        }
                    }

                    /** @psalm-capabilities read-props|write-props|read-globals */
                    function tamper(): void {
                        $config = Config::$instance;
                        if ($config !== null) {
                            $copy = clone $config;
                            $copy->inner->n = 1;
                        }
                    }',
                'error_message' => 'property assignment to Inner::$n on an object reached from global state requires write-props|write-globals',
            ],
            'writingAnElementOfAnArrayAccessPropertyChargesItsOffsetSet' => [
                'code' => '<?php
                    /** @implements ArrayAccess<string, int> */
                    final class Bag implements ArrayAccess {
                        /** @var array<string, int> */
                        private array $items = [];

                        /** @psalm-mutation-free */
                        public function offsetExists(mixed $offset): bool {
                            return isset($this->items[$offset]);
                        }

                        /** @psalm-mutation-free */
                        public function offsetGet(mixed $offset): int {
                            return $this->items[$offset] ?? 0;
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function offsetSet(mixed $offset, mixed $value): void {
                            if ($offset !== null) {
                                $this->items[$offset] = $value;
                            }
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function offsetUnset(mixed $offset): void {
                            unset($this->items[$offset]);
                        }
                    }

                    final class Holder {
                        /** @psalm-mutation-free */
                        public function __construct(private readonly Bag $bag) {}

                        /** @psalm-mutation-free */
                        public function add(string $key): void {
                            $this->bag[$key] = 1;
                        }
                    }',
                'error_message' => 'ImpureMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:36:29 - The context is read-props but method Bag::offsetSet requires write-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsettingAnElementOfAnArrayPropertyWritesTheProperty' => [
                'code' => '<?php
                    final class Holder {
                        /** @var array<string, int> */
                        private array $items = [];

                        /** @psalm-capabilities read-props|write-props */
                        public function remove(): void {
                            unset($this->items["x"]);
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'pureAloneStillForbidsReadingProps' => [
                'code' => '<?php
                    interface Message {
                        /**
                         * @pure
                         */
                        public function body(): string;
                    }

                    final class MyMessage implements Message {
                        public function __construct(private string $body) {}

                        public function body(): string {
                            return $this->body;
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:33 - Message::body is pure, but MyMessage::body additionally requires read-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmCapabilitiesWithPureIsTheContract' => [
                'code' => '<?php
                    interface Counter {
                        /**
                         * @pure
                         * @psalm-capabilities read-props
                         */
                        public function next(): int;
                    }

                    final class MyCounter implements Counter {
                        private int $n = 0;

                        public function next(): int {
                            return ++$this->n;
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33 - Counter::next is read-props, but MyCounter::next additionally requires write-this-props',
            ],
            'conditionalPsalmCapabilitiesWinOverPure' => [
                'code' => '<?php
                    /**
                     * @pure
                     * @psalm-capabilities ($p is null ? io : pure)
                     */
                    function show(?int $p): int {
                        if ($p === null) {
                            echo "none";
                        }
                        return 0;
                    }

                    /** @psalm-pure */
                    function quiet(): int {
                        return show(1);
                    }

                    /** @psalm-pure */
                    function loud(): int {
                        return show(null);
                    }',
                'error_message' => 'ImpureFunctionCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:32 - The context is pure but function call on show requires io',
            ],
            'psalmCapabilitiesWithPureChecksTheBody' => [
                'code' => '<?php
                    /**
                     * @pure
                     * @psalm-capabilities read-props
                     */
                    function greet(string $name): void {
                        echo $name;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'phpStormPureAloneStillForbidsReadingProps' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace {
                        interface Message {
                            #[\\JetBrains\\PhpStorm\\Pure]
                            public function body(): string;
                        }

                        final class MyMessage implements Message {
                            public function __construct(private string $body) {}

                            public function body(): string {
                                return $this->body;
                            }
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:37 - Message::body is pure, but MyMessage::body additionally requires read-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmPureAttributeStillWinsOverPsalmCapabilities' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace Psalm {
                        #[\\Attribute]
                        final class Pure {}
                    }

                    namespace {
                        interface Message {
                            /** @psalm-capabilities read-props */
                            #[\\Psalm\\Pure]
                            public function body(): string;
                        }

                        final class MyMessage implements Message {
                            public function __construct(private string $body) {}

                            public function body(): string {
                                return $this->body;
                            }
                        }
                    }',
                'error_message' => 'ImmutableDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:37 - Message::body is pure, but MyMessage::body additionally requires read-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'phpStormImmutableAloneIsStillReadProps' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace {
                        #[\\JetBrains\\PhpStorm\\Immutable]
                        final class Counter {
                            private int $n = 0;

                            public function next(): int {
                                return ++$this->n;
                            }
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => ['InaccessibleProperty'],
                'php_version' => '8.0',
            ],
            'psalmAttributeBeforePhpStormImmutableStillNarrows' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace Psalm {
                        #[\\Attribute]
                        final class ExternalMutationFree {}
                    }

                    namespace {
                        #[\\Psalm\\ExternalMutationFree]
                        #[\\JetBrains\\PhpStorm\\Immutable]
                        final class Counter {
                            private int $n = 0;

                            public function next(): int {
                                return ++$this->n;
                            }
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => ['InaccessibleProperty'],
                'php_version' => '8.0',
            ],
            'psalmAttributeAfterPhpStormImmutableStillNarrows' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace Psalm {
                        #[\\Attribute]
                        final class ExternalMutationFree {}
                    }

                    namespace {
                        #[\\JetBrains\\PhpStorm\\Immutable]
                        #[\\Psalm\\ExternalMutationFree]
                        final class Counter {
                            private int $n = 0;

                            public function next(): int {
                                return ++$this->n;
                            }
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
                'error_levels' => ['InaccessibleProperty'],
                'php_version' => '8.0',
            ],
            'externalMutationFreeAttributeOfAFunction' => [
                'code' => '<?php
                    namespace Psalm {
                        #[\\Attribute]
                        final class ExternalMutationFree {}
                    }

                    namespace {
                        #[\\Psalm\\ExternalMutationFree]
                        function run(): void {
                            echo 1;
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'psalmAttributeBeforePhpStormPureStillNarrows' => [
                'code' => '<?php
                    namespace JetBrains\\PhpStorm {
                        #[\\Attribute]
                        final class Pure {}

                        #[\\Attribute]
                        final class Immutable {}
                    }

                    namespace Psalm {
                        #[\\Attribute]
                        final class ExternalMutationFree {}
                    }

                    namespace {
                        final class Counter {
                            private int $n = 0;

                            #[\\Psalm\\ExternalMutationFree]
                            #[\\JetBrains\\PhpStorm\\Pure]
                            public function next(): int {
                                return ++$this->n;
                            }
                        }
                    }',
                'error_message' => 'ImpureVariable - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:42 - The context is pure but $this requires read-props',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testEachPropertyWriteIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class C {
                public int $n = 0;
                public ?C $o = null;
                public static ?C $g = null;

                /** @psalm-capabilities read-props */
                public function own(): void { $this->n = 1; }

                /** @psalm-capabilities read-props */
                public function unsetOwn(): void { unset($this->o); }
            }

            /** @psalm-capabilities read-props */
            function assign(C $c): void { $c->n = 1; }
            /** @psalm-capabilities read-props */
            function increment(C $c): void { $c->n++; }
            /** @psalm-capabilities read-props */
            function compound(C $c): void { $c->n += 1; }
            /** @psalm-capabilities read-props */
            function coalesce(C $c): void { $c->n ??= 1; }
            /** @psalm-capabilities read-props */
            function destructure(C $c): void { [$c->n] = [1]; }
            /** @psalm-capabilities read-props */
            function nested(C $c): void { if ($c->o) { $c->o->n = 1; } }
            /** @psalm-capabilities read-props */
            function union(C|stdClass $c): void { $c->n = 1; }
            /** @psalm-capabilities read-props */
            function remove(C $c): void { unset($c->o); }
            /** @psalm-capabilities read-props|read-globals */
            function globalState(): void { if (C::$g) { C::$g->n = 1; } }
            /** @psalm-capabilities read-props|read-globals */
            function removeGlobal(): void { if (C::$g) { unset(C::$g->o); } }
            /** @psalm-capabilities read-props */
            function dynamic(C $c, string $p): void { $c->$p = 1; }
            /** @psalm-capabilities read-props */
            function untyped(mixed $c): void { $c->n = 1; }
            /** @psalm-capabilities read-props */
            function make(): C { return new C(); }
            /** @psalm-capabilities read-props */
            function onCallResult(): void { make()->n = 1; }
            /** @psalm-capabilities read-props */
            function fresh(): void { $c = new C(); $c->n = 1; unset($c->o); }
        ');

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): array => [$issue->line_from, $issue->message],
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'ImpurePropertyAssignment',
            )),
        );
        sort($issues);

        self::assertSame(
            [
                [8, 'The context is read-props but property assignment to C::$n requires write-this-props'],
                [11, 'The context is read-props but unsetting a property on a mutable object requires write-this-props'],
                [15, 'The context is read-props but property assignment to C::$n requires write-props'],
                [17, 'The context is read-props but property assignment to C::$n requires write-props'],
                [19, 'The context is read-props but property assignment to C::$n requires write-props'],
                [21, 'The context is read-props but property assignment to C::$n requires write-props'],
                [23, 'The context is read-props but property assignment to C::$n requires write-props'],
                [25, 'The context is read-props but property assignment to C::$n requires write-props'],
                [27, 'The context is read-props but property assignment to C::$n requires write-props'],
                [29, 'The context is read-props but property assignment to C::$o requires write-props'],
                [31, 'The context is read-props|read-globals but property assignment to C::$n'
                    . ' on an object reached from global state requires write-props|write-globals'],
                [33, 'The context is read-props|read-globals but property assignment to C::$o'
                    . ' on an object reached from global state requires write-props|write-globals'],
                [35, 'The context is read-props but property assignment requires write-props'],
                [37, 'The context is read-props but property assignment requires write-props'],
                [41, 'The context is read-props but property assignment requires write-props'],
            ],
            $issues,
        );
    }

    public function testNewObjectIsFreshOnlyInThePassOfTheLoopThatKnowsItsClass(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, '<?php
            /** @psalm-external-mutation-free */
            final class A {
                private int $i = 0;
                public function inc(): int { return ++$this->i; }
            }
            final class Shared {
                public static ?Shared $last = null;
                private int $i = 0;
                public function __construct() { self::$last = $this; }
                /** @psalm-external-mutation-free */
                public function inc(): int { return ++$this->i; }
            }
            /** @psalm-pure */
            function f(): int {
                $class = A::class;
                $n = 0;
                foreach ([1, 2] as $_) {
                    $n += (new $class())->inc();
                    $class = Shared::class;
                }
                return $n;
            }
        ');

        $this->analyzeFile($file_path, new Context());

        self::assertContains(
            'The context is pure but method Shared::inc requires write-props|write-globals',
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testWritesOfWhatAnyCalleeReadsFromGlobalStateAreReported(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Box {
                public int $n = 0;
                public static ?Box $shared = null;
            }
            /** @psalm-capabilities read-globals */
            function shared(): Box { return Box::$shared ?? new Box(); }
            final class A {
                public ?Box $box = null;
                /** @psalm-capabilities read-globals|write-this-props */
                public function __construct() { $this->box = shared(); }
                /** @psalm-capabilities read-globals */
                public function __invoke(): Box { return shared(); }
                /** @psalm-capabilities read-globals */
                public function get(): Box { return shared(); }
                /** @psalm-capabilities read-globals */
                public static function make(): Box { return shared(); }
            }
            final class B {
                public ?Box $box = null;
                /** @psalm-pure */
                public function __construct() { $this->box = new Box(); }
                /** @psalm-pure */
                public function __invoke(): Box { return new Box(); }
                /** @psalm-pure */
                public function get(): Box { return new Box(); }
                /** @psalm-pure */
                public static function make(): Box { return new Box(); }
            }

            /** @psalm-capabilities read-props|write-props|read-globals */
            function functionCall(): void { $box = shared(); $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function methodAB(A|B $o): void { $box = $o->get(); $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function methodBA(B|A $o): void { $box = $o->get(); $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function nullsafeAB(A|B|null $o): void { $box = $o?->get(); if ($box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function nullsafeBA(B|A|null $o): void { $box = $o?->get(); if ($box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function invokeAB(A|B $o): void { $box = $o(); $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function invokeBA(B|A $o): void { $box = $o(); $box->n = 1; }
            /**
             * @param (Closure[read-globals](): Box)|(pure-Closure(): Box) $f
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function closureAB(Closure $f): void { $box = $f(); $box->n = 1; }
            /**
             * @param (pure-Closure(): Box)|(Closure[read-globals](): Box) $f
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function closureBA(Closure $f): void { $box = $f(); $box->n = 1; }
            /**
             * @param class-string<A>|class-string<B> $c
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function staticAB(string $c): void { $box = $c::make(); $box->n = 1; }
            /**
             * @param class-string<B>|class-string<A> $c
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function staticBA(string $c): void { $box = $c::make(); $box->n = 1; }
            /**
             * @param class-string<A>|class-string<B> $c
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function newAB(string $c): void { $o = new $c(); if ($o->box) { $o->box->n = 1; } }
            /**
             * @param class-string<B>|class-string<A> $c
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function newBA(string $c): void { $o = new $c(); if ($o->box) { $o->box->n = 1; } }
            /**
             * @param list<int> $list
             * @psalm-capabilities read-props|write-props|read-globals
             */
            function loop(array $list, B $b, A $a): void {
                $o = $b;
                foreach ($list as $_) {
                    $box = $o->get();
                    $box->n = 1;
                    $o = $a;
                }
            }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function noGlobalState(B $o): void { $box = $o->get(); $box->n = 1; }

            trait Bumps {
                /** @psalm-capabilities read-props|write-props|read-globals */
                public function bump(): void { $box = $this->box(); $box->n = 1; }
            }
            final class PureFirst {
                use Bumps;
                /** @psalm-pure */
                private function box(): Box { return new Box(); }
            }
            final class GlobalSecond {
                use Bumps;
                /** @psalm-capabilities read-globals */
                private function box(): Box { return shared(); }
            }
        ');

        $this->analyzeFile($file_path, new Context());

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            self::assertStringContainsString('on an object reached from global state', $issue->message);
            $lines[] = $issue->line_from;
        }
        sort($lines);

        // every function that writes but noGlobalState(), and the trait for the class whose box() reads globals
        self::assertSame([32, 34, 36, 38, 40, 42, 44, 49, 54, 59, 64, 69, 74, 83, 92], $lines);
    }

    public function testItemsOfWhatIsReachedFromGlobalStateAreReportedWhereTheyMayBeWritten(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Box {
                public int $n = 0;
                public Suit $suit = Suit::Hearts;
                public static ?Box $shared = null;
            }
            final class Bumper {
                /** @psalm-capabilities write-props */
                public function __set(string $name, Box $box): void { $box->n = 1; }
            }
            /** @psalm-capabilities write-props */
            function bump(Box $box): int { $box->n = 1; return 1; }
            final class Registry {
                /** @var non-empty-list<Box> */
                public static array $list;
                /** @var non-empty-list<non-empty-list<Box>> */
                public static array $lists;
                /** @var non-empty-list<int> */
                public static array $ids = [1];
                /** @var WeakMap<Box, int> */
                public static WeakMap $keys;
                /** @var non-empty-list<Suit> */
                public static array $suits;
            }
            enum Suit { case Hearts; }
            /** @psalm-capabilities write-props|write-refs */
            function set(int &$id, Box $box): void { $id = 2; $box->n = 1; }
            final class Counter {
                private int $n = 0;
                /** @psalm-capabilities read-props|write-this-props */
                public function add(int $id): void { $this->n += $id; }
                /** @psalm-capabilities read-props|write-this-props */
                public function addSuit(Suit $suit): void { $this->n += $suit === Suit::Hearts ? 1 : 2; }
            }
            /**
             * @return non-empty-list<Box>
             * @psalm-capabilities read-globals
             */
            function shared(): array { return [Box::$shared ?? new Box()]; }
            /**
             * @return non-empty-list<non-empty-list<Box>>
             * @psalm-capabilities read-globals
             */
            function sharedLists(): array { return [shared()]; }
            /**
             * @return non-empty-list<Box>
             * @psalm-pure
             */
            function fresh(): array { return [new Box()]; }
            /**
             * @return non-empty-list<non-empty-list<Box>>
             * @psalm-pure
             */
            function freshLists(): array { return [fresh()]; }

            /** @psalm-capabilities read-props|write-props|read-globals */
            function unpackCall(): void { array_map("bump", ...sharedLists()); }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function unpackProperty(): void { array_map("bump", ...Registry::$lists); }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function unpackVariable(): void { $lists = sharedLists(); array_map("bump", ...$lists); }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function unpackFresh(): void { array_map("bump", ...freshLists()); }
            /**
             * @psalm-capabilities read-props|write-props|read-globals
             * @psalm-suppress UndefinedMagicPropertyAssignment
             */
            function setFromCall(Bumper $b): void { foreach (shared() as $b->box) {} }
            /**
             * @psalm-capabilities read-props|write-props|read-globals
             * @psalm-suppress UndefinedMagicPropertyAssignment
             */
            function setFromProperty(Bumper $b): void { foreach (Registry::$list as $b->box) {} }
            /**
             * @psalm-capabilities read-props|write-props|read-globals
             * @psalm-suppress UndefinedMagicPropertyAssignment
             */
            function setFromVariable(Bumper $b): void { $list = shared(); foreach ($list as $b->box) {} }
            /**
             * @psalm-capabilities read-props|write-props|read-globals
             * @psalm-suppress UndefinedMagicPropertyAssignment
             */
            function setFromFresh(Bumper $b): void { foreach (fresh() as $b->box) {} }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateCall(): void { foreach (shared() as $box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateProperty(): void { foreach (Registry::$list as $box) { bump($box); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateNested(): void { foreach (Registry::$lists as $list) { foreach ($list as $box) { bump($box); } } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateKeys(): void { foreach (Registry::$keys as $box => $_) { bump($box); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateWithVar(): void { /** @var Box $box */ foreach (shared() as $box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateListWithVar(): void { $list = shared(); /** @var list<Box> $list */ foreach ($list as $box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateByRef(): void { $list = shared(); foreach ($list as &$box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateClones(): void { foreach (shared() as $box) { $copy = clone $box; $copy->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateReplaced(): void { foreach (shared() as $box) { $box = new Box(); $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function replaceItems(): void { $list = shared(); foreach ($list as &$box) { $box = new Box(); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateFresh(): void { foreach (fresh() as $box) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateIds(Counter $c): void { foreach (Registry::$ids as $id) { $c->add($id); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function readSuit(Counter $c): void { $c->addSuit(Registry::$suits[0]); }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function readPropertyOfItem(Counter $c): void { foreach (Registry::$list as $box) { $c->add($box->n); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function readPropertyOfDestructured(Counter $c): void { [$box] = Registry::$list; $c->add($box->n); }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function readSuitOfItem(Counter $c): void { foreach (Registry::$list as $box) { $c->addSuit($box->suit); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function iterateSuits(Counter $c): void { foreach (Registry::$suits as $suit) { $c->addSuit($suit); } }
            /** @psalm-capabilities read-globals|write-refs */
            function iterateIdsByRef(): void { foreach (Registry::$ids as &$id) { $id = 2; } }
            /** @psalm-capabilities read-globals|write-refs */
            function iterateCopiedIdsByRef(): void { $ids = Registry::$ids; foreach ($ids as &$id) { $id = 2; } }
            /** @psalm-capabilities read-props|write-props|read-globals|write-refs */
            function writeIteratedByRef(Box $b): void { foreach (Registry::$ids as &$id) { set($id, $b); } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function destructure(): void { [$box] = shared(); $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function destructureNested(): void { [[$box]] = Registry::$lists; $box->n = 1; }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function destructureItems(): void { foreach (Registry::$lists as [$box]) { $box->n = 1; } }
            /** @psalm-capabilities read-props|write-props|read-globals */
            function destructureFresh(): void { [$box] = fresh(); $box->n = 1; }
        ');

        $this->analyzeFile($file_path, new Context());

        $code = explode("\n", $this->file_provider->getContents($file_path));
        $reported = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            self::assertStringContainsString('write-globals', $issue->message);
            self::assertSame(1, preg_match('/function (\w+)/', $code[$issue->line_from - 1], $match));
            $reported[$match[1]] = $issue->type;
        }

        self::assertSame(
            [
                'unpackCall' => 'ImpureFunctionCall',
                'unpackProperty' => 'ImpureFunctionCall',
                'unpackVariable' => 'ImpureFunctionCall',
                'setFromCall' => 'ImpureMethodCall',
                'setFromProperty' => 'ImpureMethodCall',
                'setFromVariable' => 'ImpureMethodCall',
                'iterateCall' => 'ImpurePropertyAssignment',
                'iterateProperty' => 'ImpureFunctionCall',
                'iterateNested' => 'ImpureFunctionCall',
                'iterateKeys' => 'ImpureFunctionCall',
                'iterateWithVar' => 'ImpurePropertyAssignment',
                'iterateListWithVar' => 'ImpurePropertyAssignment',
                'iterateByRef' => 'ImpurePropertyAssignment',
                'iterateIdsByRef' => 'ImpureGlobalVariable',
                'writeIteratedByRef' => 'ImpureFunctionCall',
                'destructure' => 'ImpurePropertyAssignment',
                'destructureNested' => 'ImpurePropertyAssignment',
                'destructureItems' => 'ImpurePropertyAssignment',
            ],
            $reported,
        );
    }

    public function testComparisonWithAValueThatMayBeAStringCallsToString(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            final class Name {
                /** @psalm-capabilities io */
                public function __toString(): string { echo "x"; return "x"; }
            }

            /**
             * @param scalar $v
             * @psalm-pure
             */
            function scalarEqual(Name $n, $v): bool { return $n == $v; }
            /**
             * @param mixed $v
             * @psalm-pure
             */
            function mixedEqual(Name $n, $v): bool { return $v == $n; }
            /**
             * @param scalar $v
             * @psalm-pure
             */
            function scalarSmaller(Name $n, $v): bool { return $n < $v; }
            /**
             * @param mixed $v
             * @psalm-pure
             */
            function mixedSmaller(Name $n, $v): bool { return $v < $n; }
            /**
             * @param scalar $v
             * @psalm-pure
             */
            function scalarSpaceship(Name $n, $v): int { return $n <=> $v; }
            /**
             * @param mixed $v
             * @psalm-pure
             */
            function mixedSpaceship(Name $n, $v): int { return $v <=> $n; }
            /**
             * @param scalar $v
             * @psalm-pure
             */
            function scalarCase(Name $n, $v): bool { switch ($n) { case $v: return true; } return false; }
            /**
             * @param mixed $v
             * @psalm-pure
             */
            function mixedCase(Name $n, $v): bool { switch ($v) { case $n: return true; } return false; }
        ');

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'ImpureMethodCall'
                    && $issue->message === 'The context is pure but possibly-mutating method Name::__toString requires io',
            )),
        );
        sort($lines);

        self::assertSame([11, 16, 21, 26, 31, 36, 41, 46], $lines);
    }

    public function testATypeArgumentTooManyIsNotAPurityArgument(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php
            /**
             * @template T
             * @psalm-purity-template P
             */
            interface Doer {}

            /** @param Traversable<int, string, bool> $a */
            function traversable(Traversable $a): void {}
            /** @param Iterator<int, string, bool> $a */
            function iterator(Iterator $a): void {}
            /** @param Generator<int, string, bool, void, int> $a */
            function generator(Generator $a): void {}
            /** @param Doer<int, string> $a */
            function doer(Doer $a): void {}
            /** @param Doer[pure, io]<int> $a */
            function doerPurity(Doer $a): void {}

            /** @implements Doer<int, string> */
            final class StringDoer implements Doer {}

            /** @implements Doer[pure, io]<int> */
            final class IntDoer implements Doer {}

            /**
             * @template T of Closure[P](): void
             * @psalm-purity-template P
             */
            interface Runs {}

            /** @param Runs<Closure(): void, int> $r */
            function runs(Runs $r): void {}

            /** @template-covariant T */
            interface Source {
                /** @return Doer<int, T> */
                public function doer(): Doer;
            }
        ');

        $this->analyzeFile($file_path, new Context());

        $issues = array_map(
            static fn(IssueData $issue): array => [$issue->line_from, $issue->type . ': ' . $issue->message],
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        self::assertSame(
            [
                [8, 'TooManyTemplateParams: Traversable<int, string, bool> has too many template params, expecting 2'],
                [10, 'TooManyTemplateParams: Iterator<int, string, bool> has too many template params, expecting 2'],
                [12, 'TooManyTemplateParams: Generator<int, string, bool, void, int> has too many template params,'
                    . ' expecting 4'],
                [14, 'TooManyTemplateParams: Doer<int, string> has too many template params, expecting 1'],
                [16, 'TooManyTemplateParams: Doer[pure, io]<int> has too many purity params, expecting 1'],
                [20, 'TooManyTemplateParams: StringDoer has too many template params when extending Doer,'
                    . ' expecting 1'],
                [23, 'TooManyTemplateParams: IntDoer has too many purity params when extending Doer, expecting 1'],
                [31, 'TooManyTemplateParams: Runs<Closure[impure]():void, int> has too many template params,'
                    . ' expecting 1'],
                // an argument past the templates is invariant, as for a class without purity templates
                [36, 'InvalidTemplateParam: Template param T of Source is marked covariant and cannot be used here'],
                [36, 'TooManyTemplateParams: Doer<int, T:Source as mixed> has too many template params, expecting 1'],
            ],
            $issues,
        );
    }

    public function testBuiltinsOfTheImpureFunctionsListAreImpureCalledOrPassedByName(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = (string) getcwd() . '/src/somefile.php';
        $calls = [
            'microtime' => 'microtime(true)',
            'gettimeofday' => 'gettimeofday(true)',
            'getenv' => 'getenv($s)',
            'str_shuffle' => 'str_shuffle($s)',
            'realpath' => 'realpath($s)',
            'uniqid' => 'uniqid($s)',
        ];
        $code = '<?php
            /**
             * @psalm-pure
             * @param pure-callable $f
             */
            function takesPure(callable $f): int { return 0; }
            /** @psalm-pure */
            function call(string $s): int {';
        $expected = [];

        foreach ($calls as $function_id => $call) {
            $code .= "\n" . '$_ = ' . $call . ';';
            $code .= "\n" . 'takesPure("' . $function_id . '");';
            $expected[] = 'ImpureFunctionCall: $_ = ' . $call . ';';
            $expected[] = 'ArgumentTypeCoercion: takesPure("' . $function_id . '");';
        }

        $this->addFile($file_path, $code . "\nreturn 0;\n}");
        $this->analyzeFile($file_path, new Context(), false);

        $lines = explode("\n", $code);

        $this->assertSame($expected, array_map(
            static fn(IssueData $issue): string => $issue->type . ': ' . $lines[$issue->line_from - 1],
            IssueBuffer::getIssuesDataForFile($file_path),
        ));
    }

    public function testPureNewAndStaticCallsKeepPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public ?int $x = null; }

                final class S {
                    /** @psalm-pure */
                    public function __construct() {}
                    /** @psalm-pure */
                    public static function s(): int { return 1; }
                }

                /** @psalm-capabilities write-globals */
                function touchGlobals(): void {}

                function keepNew(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    new S();
                    return $a->x;
                }

                function keepStatic(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    S::s();
                    return $a->x;
                }

                function keepAfterGlobals(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    touchGlobals();
                    return $a->x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPureMagicStaticCallKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public ?int $x = null; }

                /** @psalm-no-seal-methods */
                final class Magic {
                    /** @psalm-pure */
                    public static function __callStatic(string $name, array $args): int { return 1; }
                }

                function keep(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    Magic::noop();
                    return $a->x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAClosureCallForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:9:28');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function f(Owner $owner, Closure $clear): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $clear();
                    return $owner->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesACallOfAMethodOfAnObjectForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:15:28');
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function f(Owner $owner, object $db): Child {
                    if ($owner->child === null || $db->error) {
                        return new Child();
                    }

                    $db->query("SELECT 1");

                    if ($db->error) {
                        echo "error";
                    }

                    return $owner->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesACallOfAnUnknownMethodNameForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:10:28');
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                class Service {}
                function f(Owner $owner, Service $service, string $name): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $service->$name();
                    return $owner->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testACallOfAMethodOfAnObjectKeepsStaticPropertyRefinements(): void
    {
        Config::getInstance()->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Registry { public static ?string $name = null; }
                function f(object $a): string {
                    if (Registry::$name === null) {
                        return "";
                    }
                    $a->run();
                    return Registry::$name;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAnUnknownMethodNameOfAClassWithAContractForgetsWhatItMayWrite(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:14:28');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                /** @psalm-capabilities write-props */
                abstract class Writer {
                    /** @psalm-capabilities write-props */
                    abstract public function run(): void;
                }
                function f(Owner $o, Writer $w, string $m): Child {
                    if ($o->child === null) {
                        return new Child();
                    }
                    $w->$m();
                    return $o->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAStaticCallOnAClassStringForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:10:28');
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                /** @param class-string $class */
                function f(Owner $o, string $class): Child {
                    if ($o->child === null) {
                        return new Child();
                    }
                    $class::query();
                    return $o->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAStaticCallOfAnUnknownMethodNameForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:10:28');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                final class Service {}
                function f(Owner $o, string $m): Child {
                    if ($o->child === null) {
                        return new Child();
                    }
                    Service::$m();
                    return $o->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAStaticCallOfAnUnknownMethodOfAPureClassKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                /** @psalm-pure */
                final class Service {}
                function f(Owner $o, string $m): Child {
                    if ($o->child === null) {
                        return new Child();
                    }
                    Service::$m();
                    return $o->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesACallOfAMethodOfASuppressedMissingClassForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement - somefile.php:11:28');
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('UndefinedDocblockClass', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function f(Owner $owner, object $o): Child {
                    /** @var Missing $service */
                    $service = $o;
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $service->run();
                    return $owner->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAPureMethodOfATemplateKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Reader {
                    /** @psalm-pure */
                    public function ready(): bool;
                }
                final class Child {}
                final class Owner { public ?Child $child = null; }
                /**
                 * @template T of Reader
                 * @param T $reader
                 */
                function f(Owner $owner, Reader $reader): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $reader->ready();
                    return $owner->child;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAMethodMissingFromAFinalClassOfAUnionKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('PossiblyUndefinedMethod', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class WithReady {
                    /** @psalm-pure */
                    public function ready(): bool {
                        return true;
                    }
                }
                final class WithoutReady {}
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function f(Owner $owner, WithReady|WithoutReady $r): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $r->ready();
                    return $owner->child;
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAForeachKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                /** @param ArrayObject<int, int>|EmptyIterator $it */
                function f(Owner $owner, ArrayObject|EmptyIterator $it): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    foreach ($it as $v) {
                        echo $v;
                    }
                    return $owner->child;
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesTheArgumentsOfACallOfAMethodOfAnObjectSeePropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function name(Child $child): string {
                    return "child";
                }
                function f(Owner $owner, object $o): void {
                    /** @var Missing $service */
                    $service = $o;
                    if ($owner->child === null) {
                        return;
                    }
                    $service->run(name($owner->child));
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['UndefinedDocblockClass', 'UndefinedDocblockClass'],
            array_map(static fn(IssueData $issue): string => $issue->type, IssueBuffer::getIssuesDataForFile($file_path)),
        );
    }

    public function testWithoutRememberedPropertiesACallableOfAMethodOfAnObjectKeepsPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;
        Config::getInstance()->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner { public ?Child $child = null; }
                function f(Owner $owner, object $service): Child {
                    if ($owner->child === null) {
                        return new Child();
                    }
                    $run = $service->run(...);
                    return $owner->child;
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWithoutRememberedPropertiesAWriteToAnotherObjectForgetsDirectGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                }
                final class Other {
                    private int $n = 0;
                    public function touch(): void { ++$this->n; }
                }
                function afterTouch(Owner $owner, Other $other): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    $other->touch();
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCallToAShallowScannedMethodForgetsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'dependency.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                }
                final class Clearer {
                    public function clear(Owner $owner): void { $owner->child = null; }
                }',
        );
        $this->project_analyzer->getCodebase()->scanner->addFilesToShallowScan(['dependency.php' => 'dependency.php']);

        $this->addFile(
            'somefile.php',
            '<?php
                function afterClear(Owner $owner, Clearer $clearer): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    $clearer->clear($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testFunctionCallingAShallowScannedMethodOfItsParameterForgetsItsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'dependency.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                    public function clear(): void { $this->child = null; }
                }
                final class Clearer {
                    public static function clear(Owner $owner): void { $owner->child = null; }
                    /** @psalm-pure */
                    public static function count(Owner $owner): int { return 1; }
                }',
        );
        $this->project_analyzer->getCodebase()->scanner->addFilesToShallowScan(['dependency.php' => 'dependency.php']);

        $this->addFile(
            'somefile.php',
            '<?php
                function clearIt(Owner $owner): void {
                    $owner->clear();
                }

                function afterClear(Owner $owner): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    clearIt($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testFunctionPassingItsParameterToAShallowScannedMethodForgetsItsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'dependency.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                    public function clear(): void { $this->child = null; }
                }
                final class Clearer {
                    public static function clear(Owner $owner): void { $owner->child = null; }
                    /** @psalm-pure */
                    public static function count(Owner $owner): int { return 1; }
                }',
        );
        $this->project_analyzer->getCodebase()->scanner->addFilesToShallowScan(['dependency.php' => 'dependency.php']);

        $this->addFile(
            'somefile.php',
            '<?php
                function clearIt(Owner $owner): void {
                    Clearer::clear($owner);
                }

                function afterClear(Owner $owner): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    clearIt($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testObjectPassedToAShallowScannedStaticMethodForgetsItsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'dependency.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                    public function clear(): void { $this->child = null; }
                }
                final class Clearer {
                    public static function clear(Owner $owner): void { $owner->child = null; }
                    /** @psalm-pure */
                    public static function count(Owner $owner): int { return 1; }
                }',
        );
        $this->project_analyzer->getCodebase()->scanner->addFilesToShallowScan(['dependency.php' => 'dependency.php']);

        $this->addFile(
            'somefile.php',
            '<?php
                function afterClear(Owner $owner): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    Clearer::clear($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testObjectPassedToAPureShallowScannedMethodKeepsItsGetters(): void
    {
        $this->addFile(
            'dependency.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                    public function clear(): void { $this->child = null; }
                }
                final class Clearer {
                    public static function clear(Owner $owner): void { $owner->child = null; }
                    /** @psalm-pure */
                    public static function count(Owner $owner): int { return 1; }
                }',
        );
        $this->project_analyzer->getCodebase()->scanner->addFilesToShallowScan(['dependency.php' => 'dependency.php']);

        $this->addFile(
            'somefile.php',
            '<?php
                function countIt(Owner $owner): void {
                    Clearer::count($owner);
                }

                function afterCount(Owner $owner): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    Clearer::count($owner);
                    countIt($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testFunctionPassingItsParameterToAnInterfaceMethodForgetsItsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                }
                interface Clearer {
                    public function clear(Owner $owner): void;
                }

                function clearIt(Clearer $clearer, Owner $owner): void {
                    $clearer->clear($owner);
                }

                function afterClear(Owner $owner, Clearer $clearer): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    clearIt($clearer, $owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCallToAWriteCachesMethodWithoutBodyForgetsGetters(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Child {}
                final class Owner {
                    public ?Child $child = null;
                    /** @psalm-mutation-free */
                    public function getChild(): ?Child { return $this->child; }
                }
                interface Warmer {
                    /** @psalm-capabilities read-props|write-caches */
                    public function warm(Owner $owner): void;
                }

                function afterWarm(Owner $owner, Warmer $warmer): Child {
                    if ($owner->getChild() === null) {
                        return new Child();
                    }
                    $warmer->warm($owner);
                    return $owner->getChild();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testItemOfAnArrayObjectPassedByReferenceForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Holder { public ?string $x = null; }

                /** @param ArrayObject<string, mixed> $o */
                function matchedX(ArrayObject $o, Holder $h): string {
                    if ($h->x === null) {
                        return "";
                    }
                    preg_match("/x/", "s", $o["x"]);
                    return $h->x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteGlobalsCallForgetsStaticPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public static ?int $x = null; }

                /** @psalm-capabilities write-globals */
                function touchGlobals(): void { A::$x = null; }

                function forget(): int {
                    if (A::$x === null) {
                        return 0;
                    }
                    touchGlobals();
                    return A::$x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteCachesCallForgetsStaticPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public static ?int $x = null; }

                /** @psalm-capabilities write-caches */
                function touchCaches(): void { A::$x = null; }

                function forget(): int {
                    if (A::$x === null) {
                        return 0;
                    }
                    touchCaches();
                    return A::$x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteCachesCallForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public ?int $x = null; }

                /** @psalm-capabilities write-caches */
                function touchCaches(A $a): void { $a->x = null; }

                function forget(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    touchCaches($a);
                    return $a->x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNewOfOneOfSeveralClassesForgetsWhatAnyConstructorWrites(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public static ?int $x = null; }
                final class Writer {
                    public function __construct() { A::$x = null; }
                }
                final class Quiet {
                    /** @psalm-pure */
                    public function __construct() {}
                }

                /** @param class-string<Writer>|class-string<Quiet> $class */
                function forget(string $class): int {
                    if (A::$x === null) {
                        return 0;
                    }
                    new $class();
                    return A::$x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteGlobalsCallForgetsSuperGlobalRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-capabilities read-globals, write-globals */
                function touchGlobals(): void { $_GET["x"] = "a"; }

                function forget(): int {
                    $_GET["x"] = 1;
                    touchGlobals();
                    return $_GET["x"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteGlobalsStaticCallForgetsSuperGlobalRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class S {
                    /** @psalm-capabilities read-globals, write-globals */
                    public static function touchGlobals(): void { $_GET["x"] = "a"; }
                }

                function forget(): int {
                    $_GET["x"] = 1;
                    S::touchGlobals();
                    return $_GET["x"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCallsThatCannotWriteGlobalsKeepSuperGlobalRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public ?int $x = null; }

                /** @psalm-capabilities read-globals */
                function readGlobals(): int { return count($_GET); }

                /** @psalm-capabilities read-props, write-props */
                function writeProps(A $a): void { $a->x = 2; }

                /** @psalm-pure */
                function pure(): int { return 1; }

                function keepAfterReadGlobals(): int {
                    $_GET["x"] = 1;
                    readGlobals();
                    return $_GET["x"];
                }

                function keepAfterWriteProps(A $a): int {
                    $_GET["x"] = 1;
                    writeProps($a);
                    return $_GET["x"];
                }

                function keepAfterPure(): int {
                    $_GET["x"] = 1;
                    pure();
                    return $_GET["x"];
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testWriteGlobalsMethodCallForgetsStaticPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public static ?int $x = null; }

                final class G {
                    /** @psalm-capabilities write-globals */
                    public function touch(): void { A::$x = null; }
                }

                function forget(G $g): int {
                    if (A::$x === null) {
                        return 0;
                    }
                    $g->touch();
                    return A::$x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMethodCallsThatCannotWriteGlobalsKeepStaticPropertyRefinements(): void
    {
        Config::getInstance()->remember_property_assignments_after_call = false;

        // refined inside the `if`, as refining a static property by an early return alone
        // already turns it into mixed, which would hide whether the call kept the refinement
        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public static ?int $x = null; }

                final class ReadGlobals {
                    /** @psalm-capabilities read-globals */
                    public function touch(): ?int { return A::$x; }
                }

                final class MutationFree {
                    private int $n = 0;
                    /** @psalm-mutation-free */
                    public function touch(): int { return $this->n; }
                }

                final class WriteOwnProps {
                    private int $n = 0;
                    /** @psalm-capabilities read-props, write-this-props */
                    public function touch(): void { $this->n++; }
                }

                function keepAfterReadGlobals(ReadGlobals $g): int {
                    if (A::$x !== null) {
                        $g->touch();
                        return A::$x;
                    }
                    return 0;
                }

                function keepAfterMutationFree(MutationFree $g): int {
                    if (A::$x !== null) {
                        $g->touch();
                        return A::$x;
                    }
                    return 0;
                }

                function keepAfterWriteOwnProps(WriteOwnProps $g): int {
                    if (A::$x !== null) {
                        $g->touch();
                        return A::$x;
                    }
                    return 0;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testEveryCapabilityNameIsAType(): void
    {
        foreach (Capabilities::NAMES as $name => $capabilities) {
            $type = Type::parseString($name);

            $this->assertTrue(Capabilities::isPurityType($type), $name);
            $this->assertSame($capabilities, Capabilities::fromType($type), $name);
        }
    }

    public function testCapabilityNamesDenoteOneCapabilityEach(): void
    {
        $this->assertSame(Capabilities::WRITE_PROPS, Capabilities::fromList('write-props'));
        $this->assertSame(Capabilities::WRITE_THIS_PROPS, Capabilities::fromList('write-this-props'));
        $this->assertSame(Capabilities::WRITE_GLOBALS, Capabilities::fromList('write-globals'));
        $this->assertSame(
            Capabilities::READ_PROPS | Capabilities::WRITE_PROPS | Capabilities::IO,
            Capabilities::fromList('read-props, write-props|io'),
        );
        $this->assertSame(Capabilities::TIME, Capabilities::fromList('time'));
        $this->assertSame(Capabilities::IO | Capabilities::TIME, Capabilities::fromList('time|io'));

        $this->assertSame('pure', Capabilities::toString(Capabilities::NONE));
        $this->assertSame('impure', Capabilities::toString(Capabilities::ALL));
        $this->assertSame('write-props', Capabilities::toString(Capabilities::WRITE_PROPS));
        $this->assertSame('write-globals', Capabilities::toString(Capabilities::WRITE_GLOBALS));
        $this->assertSame('time', Capabilities::toString(Capabilities::TIME));
        $this->assertSame('io|time', Capabilities::toString(Capabilities::IO | Capabilities::TIME));
        $this->assertSame('impure', Capabilities::toString(Capabilities::NAMES['impure']));
        $this->assertSame('psalm-capabilities time', Capabilities::toFunctionAnnotation(Capabilities::TIME));
        $this->assertSame(
            'psalm-capabilities read-props|time',
            Capabilities::toClassAnnotation(Capabilities::READ_PROPS | Capabilities::TIME),
        );
        $this->assertSame(Capabilities::ALL, Capabilities::toNamedLevel(Capabilities::TIME));
        $this->assertSame(
            'read-props|write-this-props|write-refs',
            Capabilities::toString(Capabilities::EXTERNAL_MUTATION_FREE),
        );
        $this->assertSame(
            'write-props|io',
            Capabilities::toString(
                Capabilities::READ_PROPS | Capabilities::WRITE_PROPS | Capabilities::IO,
                Capabilities::READ_PROPS,
            ),
        );
    }

    public function testWritePropsStaticCallForgetsPropertyRefinements(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('NullableReturnStatement');
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class A { public ?int $x = null; }

                final class S {
                    /** @psalm-capabilities write-props */
                    public static function w(A $a): void { $a->x = null; }
                }

                function forget(A $a): int {
                    if ($a->x === null) {
                        return 0;
                    }
                    S::w($a);
                    return $a->x;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPureClassMethodCallsAreRememberedLikeImmutableOnes(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        // without this setting, only the results of the mutation-free methods of immutable
        // classes are remembered: a pure class, which cannot have state at all, is one
        Config::getInstance()->remember_property_assignments_after_call = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-immutable */
                final class ImmutableResult {
                    public function __construct(private ?string $error) {}

                    public function getError(): ?string {
                        return $this->error;
                    }
                }

                /** @psalm-pure */
                final class PureResult {
                    public function getError(): ?string {
                        return null;
                    }
                }

                function immutableError(ImmutableResult $result): string {
                    if ($result->getError() !== null) {
                        return $result->getError();
                    }
                    return "";
                }

                function pureError(PureResult $result): string {
                    if ($result->getError() !== null) {
                        return $result->getError();
                    }
                    return "";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }
}

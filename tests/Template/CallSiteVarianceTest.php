<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;

use const DIRECTORY_SEPARATOR;

final class CallSiteVarianceTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    private const BOX = '<?php
        class Node {}
        final class LeafNode extends Node {}
        final class OtherNode extends Node {}

        /** @template T of Node */
        class Box {
            /** @var T */
            public $value;

            /** @param T $value */
            public function __construct($value) {
                $this->value = $value;
            }

            /** @return T */
            public function get() {
                return $this->value;
            }

            /** @param T $value */
            public function set($value): void {
                $this->value = $value;
            }

            /** @return Box<T> */
            public function copy(): Box {
                return new Box($this->value);
            }

            /**
             * @template U
             * @param callable(T): U $f
             * @return U
             */
            public function map(callable $f) {
                return $f($this->value);
            }
        }

        /**
         * @template T of Node
         * @extends Box<T>
         */
        final class SubBox extends Box {}
        ';

    private const EVENT_SOURCE = '<?php
        class Event {}
        class OrderEvent extends Event {}
        final class OrderPlaced extends OrderEvent {}

        /** @template TEvent of Event */
        interface Listener {}

        /** @template-covariant TEvent of Event */
        interface ScheduledEvent {}

        /** @template TEvent of Event */
        interface EventSource {
            /** @param Listener<contravariant TEvent> $listener */
            public function subscribe(Listener $listener): void;

            /**
             * @template TListener of Listener<contravariant TEvent>
             * @param TListener $listener
             */
            public function unsubscribe(Listener $listener): void;

            /** @param callable(Listener<contravariant TEvent>): void $visit */
            public function forEachListener(callable $visit): void;

            /** @param callable(EventSource<TEvent>): void $hook */
            public function onClose(callable $hook): void;

            /**
             * @template TEvents of list<TEvent>
             * @param TEvents $events
             */
            public function dispatchAll(array $events): void;

            /**
             * @template TScheduledEvent of ScheduledEvent<TEvent>
             * @param TScheduledEvent $event
             */
            public function schedule(ScheduledEvent $event): void;
        }
        ';

    public function testAStarArgumentOfABoundedTemplateStandsForItsBound(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                interface Animal {}
                /** @template T of Animal */
                class Box {
                    /** @return T */
                    public function get() { throw new Exception(); }
                }

                /** @extends Box<*> */
                final class StarBounded extends Box {}

                /**
                 * @template K of array-key
                 * @template V of list<K>
                 */
                class Pair {
                    /** @return V */
                    public function values() { throw new Exception(); }
                }

                /** @extends Pair<int, *> */
                final class StarDependent extends Pair {}

                function f(StarBounded $box, StarDependent $pair): void {
                    $animal = $box->get();
                    /** @psalm-check-type-exact $animal = Animal */;
                    $values = $pair->values();
                    /** @psalm-check-type-exact $values = list<int> */;
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                'InvalidDocblock: The * type argument of Box<*> is not allowed in @template-extends',
                'InvalidDocblock: The * type argument of Pair<int, *> is not allowed in @template-extends',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAStarArgumentStandsForItsBoundWithTheEarlierStarsApplied(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                /**
                 * @template K of int
                 * @template V of list<K>
                 */
                class Pair {
                    /** @return V */
                    public function values() { throw new Exception(); }
                }

                /** @extends Pair<*, *> */
                final class StarBoth extends Pair {}

                function f(StarBoth $pair): void {
                    $values = $pair->values();
                    /** @psalm-check-type-exact $values = list<int> */;
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            ['InvalidDocblock: The * type argument of Pair<*, *> is not allowed in @template-extends'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAParentWrittenAgainWithoutAStarKeepsItsArguments(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                /** @template T */
                class Box {
                    /** @return T */
                    public function get() { throw new Exception(); }
                }

                /**
                 * @template-extends Box<*>
                 * @extends Box<int>
                 */
                final class IntBox extends Box {}

                function f(IntBox $box): void {
                    $value = $box->get();
                    /** @psalm-check-type-exact $value = int */;
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            ['InvalidDocblock: The * type argument of Box<*> is not allowed in @template-extends'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testARejectedArgumentOfAParentIsNotAMissingTemplateParam(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                /** @template T */
                class Box {
                    /** @return T */
                    public function get() { throw new Exception(); }
                }
                /** @template T */
                interface Sink {}
                /** @template T */
                trait Holder {}

                /** @extends Box<covariant stdClass> */
                final class A extends Box {}

                /** @extends Box<*> */
                final class B extends Box {}

                /** @implements Sink<contravariant stdClass> */
                final class C implements Sink {}

                /** @implements Sink<*> */
                final class D implements Sink {}

                final class E {
                    /** @use Holder<covariant stdClass> */
                    use Holder;
                }

                final class F {
                    /** @use Holder<*> */
                    use Holder;
                }

                function f(A $a): void {
                    $x = $a->get();
                    /** @psalm-check-type-exact $x = stdClass */;
                }
                PHP,
        );
        $this->analyzeFile($file_path, new Context(), false);
        $this->project_analyzer->consolidateAnalyzedData();

        $this->assertSame(
            [
                'InvalidDocblock: The variance of a type argument of Box<covariant stdClass> is not allowed in '
                    . '@template-extends',
                'InvalidDocblock: The * type argument of Box<*> is not allowed in @template-extends',
                'InvalidDocblock: The variance of a type argument of Sink<contravariant stdClass> is not allowed in '
                    . '@template-implements',
                'InvalidDocblock: The * type argument of Sink<*> is not allowed in @template-implements',
                'InvalidDocblock: The variance of a type argument of Holder<covariant stdClass> is not allowed in '
                    . '@template-use',
                'InvalidDocblock: The * type argument of Holder<*> is not allowed in @template-use',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'boundReturningACovariantSiblingReadsItsHeldType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(): T
                     */
                    final class Pair {
                        /** @return U */
                        public function maker(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(): Dog> $p */
                    function a(Pair $p): void {
                        $m = $p->maker();
                        /** @psalm-check-type-exact $m = callable():Dog */;
                    }',
            ],
            'boundTakingACallableOfACovariantSiblingTakesACallableOfItsHeldType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(callable(T): void): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(callable(Dog): void): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $h(function (Dog $_d): void {});
                    }',
            ],
            'boundReturningACovariantSiblingAfterABoundCallingItReadsItsHeldType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     * @template V of callable(): T
                     */
                    final class Triple {
                        /** @return V */
                        public function maker(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Triple<covariant Dog, contravariant callable(Animal): void, contravariant callable(): Dog> $p */
                    function a(Triple $p): void {
                        $m = $p->maker();
                        /** @psalm-check-type-exact $m = callable():Dog */;
                    }',
            ],
            'boundTakingACallableOfAContravariantSiblingReadsItsLowerBound' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<contravariant Dog, contravariant callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        /** @psalm-check-type-exact $h = callable(Dog): void */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boundTakingACallableOfAStarSiblingTakesNever' => [
                'code' => '<?php
                    class Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<*, contravariant callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        /** @psalm-check-type-exact $h = callable(never): void */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boundReturningTheCovariantSiblingItTakesKeepsTheReturnedType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): T
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(Dog): Dog> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        /** @psalm-check-type-exact $h = callable(never): Dog */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boundListingCallablesOfAContravariantSiblingReadsItsLowerBound' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of list<callable(T): void>
                     */
                    final class ListPair {
                        /** @return U */
                        public function handlers(): array {
                            throw new Exception();
                        }
                    }

                    /** @param ListPair<contravariant Dog, contravariant list<callable(Animal): void>> $p */
                    function a(ListPair $p): void {
                        $h = $p->handlers();
                        /** @psalm-check-type-exact $h = list<callable(Dog): void> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'boundNamingAContravariantSiblingReadsTheBoundOfItsTemplate' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template U of Animal
                     * @template T of U
                     */
                    final class Pair2 {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @param Pair2<contravariant Dog, contravariant Dog> $p */
                    function b(Pair2 $p): void {
                        $g = $p->get();
                        /** @psalm-check-type-exact $g = Animal */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'contravariantNeverAcceptsEveryArgument' => [
                'code' => '<?php
                    class Cat {}
                    class Dog {}

                    /** @template T */
                    final class Box {}

                    /** @template-contravariant T */
                    final class Sink {}

                    /** @param Box<contravariant never> $b */
                    function takesNever(Box $b): void {}

                    /** @param Sink<never> $s */
                    function takesNeverSink(Sink $s): void {}

                    /**
                     * @param Box<*> $star
                     * @param Box<covariant Cat> $cov
                     * @param Box<contravariant Dog> $contra
                     * @param Box<Cat> $inv
                     * @param Sink<contravariant Cat> $sinkCov
                     * @param Sink<Cat> $sink
                     */
                    function test(Box $star, Box $cov, Box $contra, Box $inv, Sink $sinkCov, Sink $sink): void {
                        takesNever($star);
                        takesNever($cov);
                        takesNever($contra);
                        takesNever($inv);
                        takesNeverSink($sinkCov);
                        takesNeverSink($sink);
                    }',
            ],
            'covariantArgumentAcceptsAnImplementationOfASubtype' => [
                'code' => '<?php
                    class Node {}
                    final class LeafNode extends Node {}

                    /** @template T of Node */
                    interface Handler {
                        /** @param T $node */
                        public function handle(Node $node): void;
                    }

                    /** @implements Handler<LeafNode> */
                    final class LeafHandler implements Handler {
                        public function handle(Node $node): void {}
                    }

                    /** @param class-string<Handler<covariant Node>> $name */
                    function report(string $name): void {}

                    /** @param Handler<covariant Node> $h */
                    function take(Handler $h): void {}

                    report(LeafHandler::class);
                    take(new LeafHandler());',
            ],
            'covariantArgumentAcceptsSubtypeArguments' => [
                'code' => self::BOX . '
                    /** @param Box<covariant Node> $box */
                    function take(Box $box): void {}

                    /**
                     * @param Box<LeafNode> $leaf
                     * @param Box<covariant LeafNode> $covariant_leaf
                     * @param SubBox<LeafNode> $sub_leaf
                     */
                    function f(Box $leaf, Box $covariant_leaf, SubBox $sub_leaf): void {
                        take($leaf);
                        take($covariant_leaf);
                        take($sub_leaf);
                    }',
            ],
            'contravariantArgumentAcceptsSupertypeArguments' => [
                'code' => self::BOX . '
                    /** @param Box<contravariant LeafNode> $box */
                    function take(Box $box): void {}

                    /**
                     * @param Box<Node> $node
                     * @param Box<contravariant Node> $contravariant_node
                     * @param SubBox<contravariant Node> $sub_node
                     */
                    function f(Box $node, Box $contravariant_node, SubBox $sub_node): void {
                        take($node);
                        take($contravariant_node);
                        take($sub_node);
                    }',
            ],
            'invariantArgumentFitsBothProjectionsAndAStar' => [
                'code' => self::BOX . '
                    /** @param Box<covariant Node> $box */
                    function takeCovariant(Box $box): void {}

                    /** @param Box<contravariant Node> $box */
                    function takeContravariant(Box $box): void {}

                    /** @param Box<*> $box */
                    function takeAny(Box $box): void {}

                    /**
                     * @param Box<Node> $node
                     * @param Box<covariant Node> $covariant
                     * @param Box<contravariant Node> $contravariant
                     */
                    function f(Box $node, Box $covariant, Box $contravariant): void {
                        takeCovariant($node);
                        takeContravariant($node);
                        takeAny($covariant);
                        takeAny($contravariant);
                    }',
            ],
            'invariantArgumentIsThePlainArgument' => [
                'code' => self::BOX . '
                    /** @param Box<Node> $box */
                    function takePlain(Box $box): void {}

                    /** @param Box<invariant Node> $box */
                    function takeInvariant(Box $box): void {}

                    /**
                     * @param Box<Node> $plain
                     * @param Box<invariant Node> $invariant
                     */
                    function f(Box $plain, Box $invariant): void {
                        takePlain($invariant);
                        takeInvariant($plain);
                    }

                    /** @return Box<invariant Node> */
                    function box(): Box {
                        return new Box(new LeafNode());
                    }

                    $box = box();',
                'assertions' => [
                    '$box===' => 'Box<Node>',
                ],
            ],
            'covariantArgumentReadsTheTypeItHolds' => [
                'code' => self::BOX . '
                    /** @return Box<covariant Node> */
                    function box(): Box {
                        return new Box(new LeafNode());
                    }

                    $box = box();
                    $read = $box->get();
                    $property = $box->value;
                    $copy = $box->copy();
                    $mapped = $box->map(function ($node) {
                        return $node;
                    });',
                'assertions' => [
                    '$box===' => 'Box<covariant Node>',
                    '$read===' => 'Node',
                    '$property===' => 'Node',
                    '$copy===' => 'Box<covariant Node>',
                    '$mapped===' => 'Node',
                ],
            ],
            'covariantArgumentForAParameterOfAFunctionTemplateBoundsTheTemplate' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Coll {}

                    /**
                     * @template T
                     * @param Coll<T> $c
                     * @return T
                     */
                    function first(Coll $c) {
                        throw new Exception();
                    }

                    /** @var Coll<covariant Dog> */
                    $cov = new Coll();
                    $first = first($cov);',
                'assertions' => [
                    '$first===' => 'Dog',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'firstClassCallableGivenToAContravariantArgumentTakesTheBound' => [
                'code' => '<?php
                    class Node {}
                    class LeafNode extends Node {}

                    /**
                     * @template T
                     * @param T $v
                     * @return T
                     */
                    function identity($v) { return $v; }

                    /** @template T of Node */
                    final class Checker
                    {
                        /**
                         * @template U
                         * @param callable(T): U $f
                         * @return list<U>
                         */
                        public function map(callable $f): array { return []; }
                    }

                    /**
                     * @param Checker<contravariant LeafNode> $c
                     * @param Checker<*> $s
                     */
                    function test(Checker $c, Checker $s): void {
                        $a = $c->map(identity(...));
                        /** @psalm-check-type-exact $a = list<Node> */
                        $b = $s->map(identity(...));
                        /** @psalm-check-type-exact $b = list<Node> */
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.1',
            ],
            'contravariantArgumentHoldingTheBoundOfTheTemplateIsExactlyIt' => [
                'code' => '<?php
                    class Node {}
                    class LeafNode extends Node { public int $x = 0; }

                    /** @template T of LeafNode */
                    final class Holder
                    {
                        /** @param (T is Node ? int : string) $c */
                        public function cond(mixed $c): void {}

                        /**
                         * @param properties-of<T> $p
                         */
                        public function props(array $p): void {}
                    }

                    /** @template T of array{a: int, b: int} */
                    final class Keys
                    {
                        /**
                         * @template K of key-of<T>
                         * @param K $k
                         */
                        public function key(string $k): void {}
                    }

                    /**
                     * @param Holder<contravariant LeafNode> $contra
                     * @param Keys<contravariant array{a: int, b: int}> $kcontra
                     */
                    function test(Holder $contra, Keys $kcontra): void {
                        $contra->cond(1);
                        $contra->props(["x" => 1]);
                        $kcontra->key("a");
                    }',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'contravariantArgumentReadsTheBound' => [
                'code' => self::BOX . '
                    /** @return Box<contravariant LeafNode> */
                    function box(): Box {
                        return new Box(new Node());
                    }

                    /** @param Box<covariant Node> $box */
                    function takeCovariant(Box $box): void {}

                    $box = box();
                    $read = $box->get();
                    $property = $box->value;
                    $copy = $box->copy();
                    $mapped = $box->map(function ($node) {
                        return $node;
                    });
                    $box->set(new LeafNode());
                    $box->value = new LeafNode();
                    takeCovariant($box);',
                'assertions' => [
                    '$read===' => 'Node',
                    '$property===' => 'Node',
                    '$copy===' => 'Box<*>',
                    '$mapped===' => 'Node',
                ],
            ],
            'projectedArgumentOfAChildClass' => [
                'code' => self::BOX . '
                    /** @return SubBox<covariant Node> */
                    function covariantBox(): SubBox {
                        return new SubBox(new LeafNode());
                    }

                    /** @return SubBox<contravariant LeafNode> */
                    function contravariantBox(): SubBox {
                        return new SubBox(new Node());
                    }

                    $covariant_read = covariantBox()->get();
                    $contravariant_read = contravariantBox()->get();
                    contravariantBox()->set(new LeafNode());',
                'assertions' => [
                    '$covariant_read===' => 'Node',
                    '$contravariant_read===' => 'Node',
                ],
            ],
            'contravariantArgumentBoundsATemplateFromAbove' => [
                'code' => self::BOX . '
                    /**
                     * @template T of Node
                     * @param Box<contravariant T> $box
                     * @param T $value
                     * @return T
                     */
                    function fill(Box $box, Node $value): Node {
                        $box->set($value);

                        return $value;
                    }

                    $filled = fill(new Box(new Node()), new LeafNode());',
                'assertions' => [
                    '$filled===' => 'LeafNode',
                ],
            ],
            'contravariantArgumentOfAMemberReadThroughACovariantOne' => [
                'code' => '<?php
                    /** @template T */
                    final class Cell {
                        /** @var Cell<contravariant T>|null */
                        public $wider;

                        /** @return Cell<contravariant T> */
                        public function widen(): Cell {
                            throw new RuntimeException();
                        }
                    }

                    /** @return Cell<covariant int> */
                    function cell(): Cell {
                        throw new RuntimeException();
                    }

                    $widened = cell()->widen();
                    $wider = cell()->wider;',
                'assertions' => [
                    '$widened===' => 'Cell<*>',
                    '$wider===' => 'Cell<*>|null',
                ],
            ],
            'contravariantArgumentOfAParameterTakesWhatIsReadFromACovariantReceiver' => [
                'code' => self::EVENT_SOURCE . '
                    /**
                     * @param EventSource<covariant OrderEvent> $orders
                     * @param Listener<OrderEvent> $audit
                     */
                    function wire(EventSource $orders, Listener $audit): void
                    {
                        $orders->subscribe($audit);
                    }',
            ],
            'templateBoundedByAContravariantArgumentTakesWhatIsReadFromACovariantReceiver' => [
                'code' => self::EVENT_SOURCE . '
                    /**
                     * @param EventSource<covariant OrderEvent> $orders
                     * @param Listener<OrderEvent> $audit
                     */
                    function wire(EventSource $orders, Listener $audit): void
                    {
                        $orders->unsubscribe($audit);
                    }',
            ],
            'closureGivenACallableOfACovariantReceiverTakesWhatIsReadFromIt' => [
                'code' => self::EVENT_SOURCE . '
                    /** @param EventSource<covariant OrderEvent> $orders */
                    function wire(EventSource $orders): void {
                        $orders->forEachListener(function (Listener $listener): void {
                            /** @psalm-check-type-exact $listener = Listener<*> */
                        });
                    }',
            ],
            'closureGivenACallableOfStaticTakesWhatIsReadFromIt' => [
                'code' => '<?php
                    class Event {}
                    final class OrderEvent extends Event {}

                    /**
                     * @template T of Event
                     * @template-contravariant U of Event
                     */
                    final class Source {
                        /** @param callable(static<T, T>): void $f */
                        public function each(callable $f): void {}
                    }

                    /** @param Source<covariant OrderEvent, Event> $source */
                    function f(Source $source): void {
                        $source->each(function ($inner): void {
                            /** @psalm-check-type-exact $inner = Source<covariant OrderEvent, *> */
                        });
                    }',
            ],
            'covariantArgumentsOfOneTemplateBindItsUnion' => [
                'code' => self::BOX . '
                    /**
                     * @template T of Node
                     * @param Box<covariant T> $first
                     * @param Box<covariant T> $second
                     * @return T
                     */
                    function either(Box $first, Box $second): Node {
                        return $first->get();
                    }

                    $leaf = either(new Box(new LeafNode()), new Box(new LeafNode()));
                    $node = either(new Box(new LeafNode()), new Box(new OtherNode()));',
                'assertions' => [
                    '$leaf===' => 'LeafNode',
                    '$node===' => 'LeafNode|OtherNode',
                ],
            ],
            'covariantArgumentInNestedPositions' => [
                'code' => self::BOX . '
                    /** @param list<Box<covariant Node>> $boxes */
                    function takeList(array $boxes): void {}

                    /** @param Box<covariant Node>|null $box */
                    function takeNullable(?Box $box): void {}

                    /** @param class-string<Box<covariant Node>> $class */
                    function takeClass(string $class): void {}

                    /** @extends Box<LeafNode> */
                    final class LeafBox extends Box {}

                    /** @param list<Box<LeafNode>> $boxes */
                    function f(array $boxes): void {
                        takeList($boxes);
                        takeNullable($boxes[0] ?? null);
                        takeClass(LeafBox::class);
                    }',
            ],
            'covariantArgumentInAReturnTypeAndAProperty' => [
                'code' => self::BOX . '
                    /** @return Box<covariant Node> */
                    function box(): Box {
                        return new Box(new LeafNode());
                    }

                    final class Holder {
                        /** @var Box<covariant Node> */
                        public $box;

                        /** @param Box<LeafNode> $box */
                        public function __construct(Box $box) {
                            $this->box = $box;
                        }
                    }',
            ],
            'covariantTemplateInACovariantArgument' => [
                'code' => self::BOX . '
                    /** @template-covariant T of Node */
                    final class Producer {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /** @return Box<covariant T> */
                        public function box(): Box {
                            return new Box($this->value);
                        }
                    }',
            ],
            'argumentOfTheDeclaredVarianceIsTheSameType' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Source {
                        /** @return T */
                        public function get();
                    }

                    /** @template-contravariant T */
                    interface Sink {
                        /** @param T $value */
                        public function put($value): void;
                    }

                    /** @return Source<covariant Exception> */
                    function covariantSource(): Source {
                        throw new RuntimeException();
                    }

                    /** @return Source<Exception> */
                    function source(): Source {
                        throw new RuntimeException();
                    }

                    /** @return Sink<contravariant Exception> */
                    function contravariantSink(): Sink {
                        throw new RuntimeException();
                    }

                    $source = rand(0, 1) ? covariantSource() : source();
                    $sink = contravariantSink();
                    $sink->put($source->get());',
                'assertions' => [
                    '$source===' => 'Source<Exception>',
                    '$sink===' => 'Sink<Exception>',
                ],
            ],
            'argumentOfTheDeclaredVarianceTakesWhatTheTemplateTakes' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @psalm-immutable
                     */
                    final class Holder {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /**
                         * @param T $value
                         * @return Holder<T>
                         */
                        public function with($value): Holder {
                            return new Holder($value);
                        }
                    }

                    /** @param Holder<covariant Exception> $holder */
                    function f(Holder $holder): void {
                        $holder->with(new Exception());
                    }',
            ],
            'contravariantArgumentTakesAnIndexedAccessOfTheTypeItHolds' => [
                'code' => '<?php
                    /**
                     * @template T of array{a: int, b: string}
                     * @template K of key-of<T>
                     */
                    final class Slot {
                        /** @param T[K] $value */
                        public function set($value): void {}
                    }

                    /** @param Slot<contravariant array{a: int, b: string}, "a"> $slot */
                    function f(Slot $slot): void {
                        $slot->set(1);
                    }',
            ],
            'combiningProjectedArguments' => [
                'code' => '<?php
                    /** @template T */
                    final class Cell {}

                    /** @return Cell<covariant 5> */
                    function covariantFive(): Cell {
                        throw new RuntimeException();
                    }

                    /** @return Cell<covariant 6> */
                    function covariantSix(): Cell {
                        throw new RuntimeException();
                    }

                    /** @return Cell<contravariant 5> */
                    function contravariantFive(): Cell {
                        throw new RuntimeException();
                    }

                    /** @return Cell<contravariant 6> */
                    function contravariantSix(): Cell {
                        throw new RuntimeException();
                    }

                    /** @return Cell<5> */
                    function five(): Cell {
                        throw new RuntimeException();
                    }

                    $covariant = rand(0, 1) ? covariantFive() : covariantSix();
                    $contravariant = rand(0, 1) ? contravariantFive() : contravariantSix();
                    $mixed = rand(0, 1) ? five() : covariantFive();',
                'assertions' => [
                    '$covariant===' => 'Cell<covariant 5|6>',
                    '$contravariant===' => 'Cell<contravariant 5>|Cell<contravariant 6>',
                    '$mixed===' => 'Cell<5>|Cell<covariant 5>',
                ],
            ],
            'narrowingKeepsTheVariance' => [
                'code' => self::BOX . '
                    /** @return Box<covariant Node>|Node */
                    function boxOrNode() {
                        return new Node();
                    }

                    $box = boxOrNode();

                    if (!$box instanceof Box) {
                        exit;
                    }',
                'assertions' => [
                    '$box===' => 'Box<covariant Node>',
                ],
            ],
            'iteratingAProjectedArgument' => [
                'code' => '<?php
                    class Node {}
                    final class LeafNode extends Node {}

                    /**
                     * @template T of Node
                     * @implements IteratorAggregate<int, T>
                     */
                    final class Nodes implements IteratorAggregate {
                        /** @var list<T> */
                        private $nodes = [];

                        public function getIterator(): ArrayIterator {
                            return new ArrayIterator($this->nodes);
                        }
                    }

                    /** @param iterable<int, Node> $nodes */
                    function takeIterable(iterable $nodes): void {}

                    /**
                     * @param Nodes<covariant Node> $nodes
                     * @param Nodes<contravariant LeafNode> $more_nodes
                     */
                    function f(Nodes $nodes, Nodes $more_nodes): void {
                        takeIterable($nodes);
                        takeIterable($more_nodes);

                        foreach ($nodes as $node) {
                            /** @psalm-check-type-exact $node = Node */
                        }

                        foreach ($more_nodes as $node) {
                            /** @psalm-check-type-exact $node = Node */
                        }
                    }',
            ],
            'contravariantArgumentOfAnUnboundedTemplateReadsMixed' => [
                'code' => '<?php
                    /** @template T */
                    final class Cell {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /** @return T */
                        public function get() {
                            return $this->value;
                        }
                    }

                    /** @return Cell<contravariant int> */
                    function cell(): Cell {
                        return new Cell(1);
                    }

                    $read = cell()->get();',
                'assertions' => [
                    '$read===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'contravariantArgumentTakesAClassStringOfTheTypeItHolds' => [
                'code' => '<?php
                    class Node {}
                    final class LeafNode extends Node {}

                    /** @template T of Node */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function register(string $class): void {}
                    }

                    /** @param Factory<contravariant LeafNode> $factory */
                    function f(Factory $factory): void {
                        $factory->register(LeafNode::class);
                    }',
            ],
            'covariantArgumentOfAWrappedTemplateKeepsItsVariance' => [
                'code' => self::BOX . '
                    /** @template-covariant T */
                    interface Reader {
                        /** @return T */
                        public function read();
                    }

                    /**
                     * @template T of Node
                     * @implements Reader<Box<T>>
                     */
                    final class BoxReader implements Reader {
                        /** @return Box<T> */
                        public function read(): Box {
                            throw new RuntimeException();
                        }
                    }

                    /** @param Reader<Box<covariant Node>> $reader */
                    function take(Reader $reader): void {}

                    /** @param BoxReader<covariant LeafNode> $reader */
                    function f(BoxReader $reader): void {
                        take($reader);
                    }',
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
            'covariantArgumentForAParameterOfAFunctionTemplateIsACoercionToTheBound' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /** @template T */
                    final class Coll {}

                    /**
                     * @template T
                     * @param Coll<T> $c
                     * @return T
                     */
                    function first(Coll $c) {
                        throw new Exception();
                    }

                    /** @param Coll<covariant Dog> $cov */
                    function test(Coll $cov): void {
                        first($cov);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:31 - Argument 1 of first expects Coll<Dog>, but parent type Coll<covariant Dog> provided',
            ],
            'projectedArgumentBoundsTheTemplateAnotherArgumentBindsFromBelow' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}
                    final class Cat extends Animal {}

                    /** @template T */
                    final class Coll {}

                    /**
                     * @template T
                     * @param Coll<T> $c
                     * @param T $v
                     */
                    function add(Coll $c, $v): void {}

                    /** @param Coll<covariant Dog> $cov */
                    function test(Coll $cov): void {
                        add($cov, new Cat());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:25 - Type Cat should be a subtype of Dog',
                'error_levels' => ['ArgumentTypeCoercion'],
            ],
            'boundTakingACallableOfAContravariantSiblingTakesNoWiderValue' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     */
                    final class Pair {
                        /** @param U $u */
                        public function __construct(private $u) {}

                        /** @return U */
                        public function handler(): callable {
                            return $this->u;
                        }
                    }

                    /** @param Pair<contravariant Dog, contravariant callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $h(new Animal());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:28',
            ],
            'boundTakingACallableOfAStarSiblingTakesNoValue' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<*, contravariant callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $h(new Dog());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:28',
            ],
            'boundTakingACallableOfACovariantSiblingTakesNoCallableOfAnotherType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}
                    class Cat extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(callable(T): void): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(callable(Dog): void): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $h(function (Cat $_c): void {});
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:28',
            ],
            'boundReturningACallableOfACovariantSiblingTakesNoValueOfItsHeldType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(): callable(T): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(): callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $f = $h();
                        $f(new Dog());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:20:28',
            ],
            'boundCallingACovariantSiblingTakesNoValueOfItsHeldType' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}

                    /**
                     * @template T of Animal
                     * @template U of callable(T): void
                     */
                    final class Pair {
                        /** @return U */
                        public function handler(): callable {
                            throw new Exception();
                        }
                    }

                    /** @param Pair<covariant Dog, contravariant callable(Animal): void> $p */
                    function a(Pair $p): void {
                        $h = $p->handler();
                        $h(new Dog());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:28',
            ],
            'projectedArgumentForAParameterOfAConcreteTypeArgumentIsInvalid' => [
                'code' => '<?php
                    class Animal {}
                    final class Dog extends Animal {}

                    /** @template T */
                    final class Coll {}

                    /** @param Coll<Animal> $c */
                    function plain(Coll $c): void {}

                    /** @param Coll<covariant Dog> $cov */
                    function test(Coll $cov): void {
                        plain($cov);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:31',
            ],
            'contravariantArgumentOfAWrappedUnboundedTemplateIsUnknown' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Reader {}

                    /**
                     * @template T
                     * @implements Reader<list<T>>
                     */
                    final class ListReader implements Reader {}

                    /** @param Reader<list<string>> $reader */
                    function takeStrings(Reader $reader): void {}

                    /** @param ListReader<contravariant int> $reader */
                    function f(ListReader $reader): void {
                        takeStrings($reader);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:37 - Argument 1 of takeStrings expects Reader<list<string>>, but parent type ListReader<contravariant int> provided',
            ],
            'covariantArgumentTakesNoClassString' => [
                'code' => '<?php
                    class Node {}
                    final class LeafNode extends Node {}

                    /** @template T of Node */
                    final class Factory {
                        /** @param class-string<T> $class */
                        public function register(string $class): void {}
                    }

                    /** @param Factory<covariant Node> $factory */
                    function f(Factory $factory): void {
                        $factory->register(LeafNode::class);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:44 - Argument 1 of Factory::register expects never, but LeafNode::class provided',
            ],
            'contravariantArgumentBoundsATemplateFromAboveAndRejectsAWiderValue' => [
                'code' => self::BOX . '
                    /**
                     * @template T of Node
                     * @param Box<contravariant T> $box
                     * @param T $value
                     */
                    function fill(Box $box, Node $value): void {
                        $box->set($value);
                    }

                    /** @param Box<LeafNode> $box */
                    function f(Box $box): void {
                        fill($box, new Node());
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:58:25 - Type Node should be a subtype of LeafNode',
            ],
            'namedClosureOfAVariadicLimitsTheTemplateOfTheReturnedObject' => [
                'code' => '<?php
                    class Animal {}
                    class Dog extends Animal {}
                    final class Puppy extends Dog {}

                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @param T $value */
                        public function set(mixed $value): void { $this->value = $value; }
                    }

                    /**
                     * @template T
                     * @param T $value
                     * @param Closure(T): void ...$listeners
                     * @return Box<T>
                     */
                    function box(mixed $value, Closure ...$listeners): Box {
                        foreach ($listeners as $listener) {
                            $listener($value);
                        }

                        return new Box($value);
                    }

                    $box = box(new Puppy, listener: function (Dog $_dog): void {});
                    $box->set(new Animal);',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:30:31 - Type Animal should be a subtype of Dog',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'covariantArgumentRejectsAnotherArgument' => [
                'code' => self::BOX . '
                    /** @param Box<covariant LeafNode> $box */
                    function take(Box $box): void {}

                    /** @param Box<OtherNode> $other */
                    function f(Box $other): void {
                        take($other);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:52:30 - Argument 1 of take expects Box<covariant LeafNode>, but Box<OtherNode> provided',
            ],
            'contravariantArgumentRejectsAnotherArgument' => [
                'code' => self::BOX . '
                    /** @param Box<contravariant LeafNode> $box */
                    function take(Box $box): void {}

                    /** @param Box<OtherNode> $other */
                    function f(Box $other): void {
                        take($other);
                    }',
                'error_message' => 'expects Box<contravariant LeafNode>, but Box<OtherNode> provided',
            ],
            'covariantArgumentTakesNoValue' => [
                'code' => self::BOX . '
                    /** @param Box<covariant Node> $box */
                    function f(Box $box): void {
                        $box->set(new Node());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:49:35 - Argument 1 of Box::set expects never, but Node provided',
            ],
            'covariantArgumentTakesNoAssignedValue' => [
                'code' => self::BOX . '
                    /** @param Box<covariant Node> $box */
                    function f(Box $box): void {
                        $box->value = new Node();
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue - src' . DIRECTORY_SEPARATOR . 'somefile.php:49:39 - $box->value with declared type \'never\' cannot be assigned type',
            ],
            'covariantArgumentOfAChildClassTakesNoValue' => [
                'code' => self::BOX . '
                    /** @param SubBox<covariant Node> $box */
                    function f(SubBox $box): void {
                        $box->set(new Node());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:49:35 - Argument 1 of SubBox::set expects never, but Node provided',
            ],
            'contravariantArgumentOfAParameterTakesNoNarrowerArgument' => [
                'code' => self::EVENT_SOURCE . '
                    /**
                     * @param EventSource<covariant OrderEvent> $orders
                     * @param Listener<OrderPlaced> $placed
                     */
                    function wire(EventSource $orders, Listener $placed): void {
                        $orders->subscribe($placed);
                    }',
                'error_message' => 'Argument 1 of EventSource::subscribe expects Listener<contravariant OrderEvent>, but parent type Listener<OrderPlaced> provided',
            ],
            'closureGivenACallableOfACovariantReceiverTakesNoInvariantArgumentOfTheReadType' => [
                'code' => self::EVENT_SOURCE . '
                    /** @param EventSource<covariant OrderEvent> $orders */
                    function wire(EventSource $orders): void {
                        $orders->onClose(
                            /** @param EventSource<OrderEvent> $source */
                            function (EventSource $source): void {},
                        );
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:46:29 - Argument 1 of EventSource::onClose expects callable[impure](EventSource<covariant OrderEvent>):void, but parent type Closure[pure](EventSource<OrderEvent>):void provided',
            ],
            'templateBoundedByAListTakesNoListOfTheReadType' => [
                'code' => self::EVENT_SOURCE . '
                    /** @param EventSource<covariant OrderEvent> $orders */
                    function wire(EventSource $orders): void {
                        $orders->dispatchAll([new OrderEvent()]);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:44:46 - Argument 1 of EventSource::dispatchAll expects array<never, never>, but list{OrderEvent} provided',
            ],
            'templateBoundedByACovariantArgumentTakesNoArgumentOfTheReadType' => [
                'code' => self::EVENT_SOURCE . '
                    /**
                     * @param EventSource<covariant OrderEvent> $orders
                     * @param ScheduledEvent<OrderEvent> $event
                     */
                    function wire(EventSource $orders, ScheduledEvent $event): void {
                        $orders->schedule($event);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:47:43 - Argument 1 of EventSource::schedule expects ScheduledEvent<never>, but ScheduledEvent<OrderEvent> provided',
            ],
            'contravariantArgumentTakesNoWiderValue' => [
                'code' => self::BOX . '
                    /** @param Box<contravariant LeafNode> $box */
                    function f(Box $box): void {
                        $box->set(new Node());
                    }',
                'error_message' => 'ArgumentTypeCoercion',
            ],
            'covariantArgumentIsNotTheInvariantOne' => [
                'code' => self::BOX . '
                    /** @param Box<Node> $box */
                    function take(Box $box): void {}

                    /** @param Box<covariant Node> $box */
                    function f(Box $box): void {
                        take($box);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:52:30 - Argument 1 of take expects Box<Node>, but parent type Box<covariant Node> provided',
            ],
            'contravariantArgumentIsNotTheInvariantOne' => [
                'code' => self::BOX . '
                    /** @param Box<LeafNode> $box */
                    function take(Box $box): void {}

                    /** @param Box<contravariant LeafNode> $box */
                    function f(Box $box): void {
                        take($box);
                    }',
                'error_message' => 'Argument 1 of take expects Box<LeafNode>, but parent type Box<contravariant LeafNode> provided',
            ],
            'covariantArgumentIsNotAContravariantOneOfAnotherType' => [
                'code' => '<?php
                    class Cat {}
                    class Dog {}

                    /** @template T */
                    final class Box {}

                    /** @param Box<contravariant Dog> $b */
                    function takesDog(Box $b): void {}

                    /** @param Box<covariant Cat> $cov */
                    function test(Box $cov): void {
                        takesDog($cov);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'covariantArgumentIsNotAContravariantOne' => [
                'code' => self::BOX . '
                    /** @param Box<contravariant Node> $box */
                    function take(Box $box): void {}

                    /** @param Box<covariant Node> $box */
                    function f(Box $box): void {
                        take($box);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:52:30 - Argument 1 of take expects Box<contravariant Node>, but Box<covariant Node> provided',
            ],
            'contravariantArgumentReadsTheBoundForACovariantOne' => [
                'code' => self::BOX . '
                    /** @param Box<covariant LeafNode> $box */
                    function take(Box $box): void {}

                    /** @param Box<contravariant LeafNode> $box */
                    function f(Box $box): void {
                        take($box);
                    }',
                'error_message' => 'Argument 1 of take expects Box<covariant LeafNode>, but parent type Box<contravariant LeafNode> provided',
            ],
            'starIsNotANarrowerCovariantArgument' => [
                'code' => self::BOX . '
                    /** @param Box<covariant LeafNode> $box */
                    function take(Box $box): void {}

                    /** @param Box<*> $box */
                    function f(Box $box): void {
                        take($box);
                    }',
                'error_message' => 'expects Box<covariant LeafNode>, but parent type Box<*> provided',
            ],
            'projectedArgumentBindsNoInvariantTemplate' => [
                'code' => self::BOX . '
                    /**
                     * @template T of Node
                     * @param Box<T> $box
                     * @return T
                     */
                    function unwrap(Box $box): Node {
                        return $box->get();
                    }

                    /** @param Box<covariant Node> $box */
                    function f(Box $box): void {
                        unwrap($box);
                    }',
                'error_message' => 'Argument 1 of unwrap expects Box<Node>, but parent type Box<covariant Node> provided',
            ],
            'covariantArgumentOfAContravariantTemplate' => [
                'code' => '<?php
                    /** @template-contravariant T */
                    interface Sink {
                        /** @param T $value */
                        public function put($value): void;
                    }

                    /** @param Sink<covariant stdClass> $sink */
                    function f(Sink $sink): void {}',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:32 - The covariant argument of Sink<covariant stdClass> conflicts with template param T of Sink, which is contravariant',
            ],
            'contravariantArgumentOfACovariantTemplate' => [
                'code' => '<?php
                    /** @template-covariant T */
                    interface Source {
                        /** @return T */
                        public function get();
                    }

                    /** @return Source<contravariant stdClass> */
                    function f(): Source {
                        throw new RuntimeException();
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:33 - The contravariant argument of Source<contravariant stdClass> conflicts with template param T of Source, which is covariant',
            ],
            'projectedArgumentInExtends' => [
                'code' => '<?php
                    /** @template T */
                    class Base {}

                    /** @extends Base<covariant stdClass> */
                    final class Child extends Base {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - The variance of a type argument of Base<covariant stdClass> is not allowed in @template-extends',
            ],
            'projectedArgumentInImplements' => [
                'code' => '<?php
                    /** @template T */
                    interface Box {}

                    /** @implements Box<contravariant stdClass> */
                    final class ContravariantBox implements Box {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:21 - The variance of a type argument of Box<contravariant stdClass> is not allowed in @template-implements',
            ],
            'projectedArgumentInUse' => [
                'code' => '<?php
                    /** @template T */
                    trait Box {}

                    final class CovariantBox {
                        /** @use Box<covariant stdClass> */
                        use Box;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25 - The variance of a type argument of Box<covariant stdClass> is not allowed in @template-use',
            ],
            'projectedArgumentOfAList' => [
                'code' => '<?php
                    final class Leaf {}

                    /** @param list<contravariant Leaf> $a */
                    function f(array $a): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:32 - The covariant and contravariant keywords are only for the type arguments of a class, not of list',
            ],
            'projectedMemberOfAUnionArgument' => [
                'code' => '<?php
                    final class Dog {}

                    /** @template T */
                    final class Box {}

                    /** @param Box<int|covariant Dog> $c */
                    function f(Box $c): void {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - Unexpected covariant: it only comes once, before a type argument',
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class ImmutableAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testThisStaysImmutableAfterTheBranchesOfAMethod(): void
    {
        // with a data flow graph, a write in a branch gives `$this` new parent nodes, so the branches are combined
        $this->project_analyzer->trackTaintedInputs();
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @psalm-immutable
                 */
                final class A {
                    public int $n = 0;

                    public function afterIf(bool $b): void {
                        if ($b) {
                            $this->n = 1;
                        }

                        $this->n = 2;
                    }

                    public function afterTry(): void {
                        try {
                            $this->n = 3;
                        } catch (Exception $e) {
                        }

                        $this->n = 4;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());

        $lines = array_map(
            static fn(IssueData $issue): int => $issue->line_from,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'InaccessibleProperty',
            )),
        );

        self::assertSame([10, 13, 18, 22], $lines);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'memoizedImmutableCallSurvivesTheConstructorInitializationPass' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        private ?DateTimeImmutable $date = null;

                        public function getDate(): ?DateTimeImmutable {
                            return $this->date;
                        }
                    }

                    final class Bar {
                        public ?string $tz;

                        public function __construct(Foo $foo) {
                            if ($foo->getDate()) {
                                $this->tz = $foo->getDate()->getTimezone()->getName();
                            } else {
                                $this->tz = null;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
            ],
            'memoizedImmutableCallInTernaryAssignedToAProperty' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Context {}

                    /** @psalm-immutable */
                    final class Container {
                        public function getContext(): ?Context {
                            throw new RuntimeException("no");
                        }
                    }

                    /** @psalm-pure */
                    function mapContext(Context $ctx): array {
                        return [$ctx];
                    }

                    /** @psalm-immutable */
                    final class Holder {
                        public null|array $ctx;

                        public function __construct(Container $container) {
                            $this->ctx = $container->getContext() ? mapContext($container->getContext()) : null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation', 'LessSpecificReturnType'],
                'php_version' => '8.0',
            ],
            'memoizedImmutableCallSurvivesAConstructorCalledMethod' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        private ?DateTimeImmutable $date = null;

                        public function getDate(): ?DateTimeImmutable {
                            return $this->date;
                        }
                    }

                    final class Bar {
                        public ?string $tz;

                        public function __construct(Foo $foo) {
                            $this->init($foo);
                        }

                        private function init(Foo $foo): void {
                            if ($foo->getDate()) {
                                $this->tz = $foo->getDate()->getTimezone()->getName();
                            } else {
                                $this->tz = null;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
            ],
            'memoizedImmutableCallSurvivesInAParentMethodOnlyAConstructorAnalysedSoFar' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class User {
                        public function __construct(private ?string $name) {}

                        public function getName(): ?string {
                            return $this->name;
                        }
                    }

                    final class Child extends Base {
                        public string $greeting;

                        public function __construct(User $user) {
                            $this->greet($user);
                            $this->greeting = "hi";
                        }
                    }

                    class Base {
                        public function greet(User $user): void {
                            if ($user->getName() !== null) {
                                echo strlen($user->getName());
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'memoizedImmutableCallSurvivesInATraitMethodOnlyAConstructorAnalysedSoFar' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class User {
                        public function __construct(private ?string $name) {}

                        public function getName(): ?string {
                            return $this->name;
                        }
                    }

                    final class Child extends Base {
                        public string $greeting;

                        public function __construct(User $user) {
                            $this->greet($user);
                            $this->greeting = "hi";
                        }
                    }

                    class Base {
                        use Greets;
                    }

                    trait Greets {
                        public function greet(User $user): void {
                            if ($user->getName() !== null) {
                                echo strlen($user->getName());
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'constructorForgetsAMemoizedCallAfterAWriteToItsReceiver' => [
                'code' => '<?php
                    final class User {
                        private ?string $name = null;

                        /** @psalm-mutation-free */
                        public function getName(): ?string {
                            return $this->name;
                        }

                        public function setName(string $name): void {
                            $this->name = $name;
                        }
                    }

                    final class Child extends Base {
                        public string $greeting;

                        public function __construct(User $user) {
                            $this->greet($user);
                            $this->greeting = "hi";
                        }
                    }

                    class Base {
                        public function greet(User $user): void {
                            if ($user->getName() === null) {
                                $user->setName("a");

                                if ($user->getName() !== null) {
                                    echo $user->getName();
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'constructorForgetsAMemoizedCallAfterAWriteToItsReceiverInAMethodAnalysedBefore' => [
                'code' => '<?php
                    final class User {
                        private ?string $name = null;

                        /** @psalm-mutation-free */
                        public function getName(): ?string {
                            return $this->name;
                        }

                        public function setName(string $name): void {
                            $this->name = $name;
                        }
                    }

                    class Base {
                        public function greet(User $user): void {
                            if ($user->getName() === null) {
                                $user->setName("a");

                                if ($user->getName() !== null) {
                                    echo $user->getName();
                                }
                            }
                        }
                    }

                    final class Child extends Base {
                        public string $greeting;

                        public function __construct(User $user) {
                            $this->greet($user);
                            $this->greeting = "hi";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'constructorForgetsAMemoizedCallAfterAnotherObjectWritesItsReceiver' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;

                        /** @psalm-mutation-free */
                        public function getName(): ?string {
                            return $this->name;
                        }
                    }

                    final class Namer {
                        public function name(User $user): void {
                            $user->name = "a";
                        }
                    }

                    final class Child extends Base {
                        public string $greeting;

                        public function __construct(User $user, Namer $namer) {
                            $this->greet($user, $namer);
                            $this->greeting = "hi";
                        }
                    }

                    class Base {
                        public function greet(User $user, Namer $namer): void {
                            if ($user->getName() === null) {
                                $namer->name($user);

                                if ($user->getName() !== null) {
                                    echo $user->getName();
                                }
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'constructorForgetsAMemoizedCallOnThisAfterAMethodItCallsWritesThis' => [
                'code' => '<?php
                    final class Greeter {
                        public string $greeting;
                        private ?string $name = null;

                        public function __construct() {
                            if ($this->getName() === null) {
                                $this->rename();

                                if ($this->getName() !== null) {
                                    echo $this->getName();
                                }
                            }

                            $this->greeting = "hi";
                        }

                        /** @psalm-mutation-free */
                        public function getName(): ?string {
                            return $this->name;
                        }

                        private function rename(): void {
                            $this->name = "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
                'php_version' => '8.1',
            ],
            'memoizedCallStaysNullableAfterAnAssigningCondition' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Im {
                        public function random(): ?string {
                            return null;
                        }

                        public function flag(): bool {
                            return true;
                        }
                    }

                    $o = new Im();
                    if ($p = $o->random()) {
                        echo $p;
                    }
                    $n = $o->random();',
                'assertions' => [
                    '$n===' => 'null|string',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'MissingPureAnnotation'],
            ],
            'memoizedCallIsFalsyInTheElseOfAnAssigningCondition' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Im {
                        public function random(): ?string {
                            return null;
                        }

                        public function flag(): bool {
                            return true;
                        }
                    }

                    $o = new Im();
                    if ($p = $o->random()) {
                        $m = "a";
                    } else {
                        $m = $o->random();
                    }',
                'assertions' => [
                    '$m===' => "''|'0'|'a'|null",
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'MissingPureAnnotation'],
            ],
            'memoizedCallsStayUnnarrowedInTheElseOfAnAssigningConjunction' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Im {
                        public function random(): ?string {
                            return null;
                        }

                        public function flag(): bool {
                            return true;
                        }
                    }

                    $o = new Im();
                    if ($p = $o->random() && $o->flag()) {
                        $m = "a";
                    } else {
                        $m = $o->random();
                    }',
                'assertions' => [
                    '$m===' => 'null|string',
                ],
                'ignored_issues' => ['RiskyTruthyFalsyComparison', 'MissingPureAnnotation'],
            ],
            'noMissing' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    abstract class test {
                        abstract public function somePure(int $a) : int;
                    }',
            ],
            'noMissingWithClassCapabilities' => [
                'code' => '<?php
                    /** @psalm-capabilities read-props|write-this-props */
                    abstract class test {
                        abstract public function some(int $a) : int;
                        abstract protected static function someStatic(int $a) : int;
                    }',
            ],
            'immutableClassGenerating' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var int */
                        private $a;

                        /** @var string */
                        public $b;

                        public function __construct(int $a, string $b) {
                            $this->a = $a;
                            $this->b = $b;
                        }

                        public function setA(int $a) : self {
                            return new self($a, $this->b);
                        }
                    }',
            ],
            'unprefixedImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @immutable
                     */
                    final class A {
                        public string $s = 'a';

                        public function get(): string {
                            return $this->s;
                        }
                    }

                    /** @psalm-pure */
                    function read(A $a): string {
                        return $a->get() . $a->s;
                    }
                    PHP,
            ],
            'phpstanImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @phpstan-immutable
                     */
                    final class A {
                        public string $s = 'a';

                        public function get(): string {
                            return $this->s;
                        }
                    }

                    /** @psalm-pure */
                    function read(A $a): string {
                        return $a->get() . $a->s;
                    }
                    PHP,
            ],
            'psalmMutableWinsOverUnprefixedImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @immutable
                     * @psalm-mutable
                     */
                    final class Counter {
                        public int $n = 0;
                    }

                    $counter = new Counter();
                    $counter->n = 5;
                    PHP,
            ],
            'psalmMutableWinsOverPhpstanImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @phpstan-immutable
                     * @psalm-mutable
                     */
                    final class Counter {
                        public int $n = 0;
                    }

                    $counter = new Counter();
                    $counter->n = 5;
                    PHP,
            ],
            'psalmCapabilitiesWinOverUnprefixedImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @immutable
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Counter {
                        private int $n = 0;

                        public function increment(): int {
                            return ++$this->n;
                        }
                    }
                    PHP,
            ],
            'callInternalClassMethod' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var string */
                        public $a;

                        public function __construct(string $a) {
                            $this->a = $a;
                        }

                        public function getA() : string {
                            return $this->a;
                        }

                        public function getHelloA() : string {
                            return "hello" . $this->getA();
                        }
                    }',
            ],
            'addToCart' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    class Cart {
                        /** @var CartItem[] */
                        public array $items;

                        /** @param CartItem[] $items */
                        public function __construct(array $items) {
                            $this->items = $items;
                        }

                        public function addItem(CartItem $item) : self {
                            $items = $this->items;
                            $items[] = $item;
                            return new Cart($items);
                        }
                    }

                    /** @psalm-immutable */
                    class CartItem {
                        public string $name;
                        public float $price;

                        public function __construct(string $name, float $price) {
                            $this->name = $name;
                            $this->price = $price;
                        }
                    }

                    /** @psalm-pure */
                    function addItemToCart(Cart $c, string $name, float $price) : Cart {
                        return $c->addItem(new CartItem($name, $price));
                    }',
            ],
            'allowStaticFactoryMethod' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    final class ClientId
                    {
                        public string $id;

                        private function __construct(string $id)
                        {
                            $this->id = $id;
                        }

                        public static function fromString(string $id): self
                        {
                            return new self($id);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingPureAnnotation'],
            ],
            'allowPropertySetOnNewInstance' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo {
                        protected string $bar;

                        public function __construct(string $bar) {
                            $this->bar = $bar;
                        }

                        /** @psalm-pure */
                        public function withBar(string $bar): self {
                            $new = new Foo("hello");
                            $new->bar = $bar;

                            return $new;
                        }
                    }',
            ],
            'allowPropertySetOnClonedInstance' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo {
                        protected string $bar;

                        public function __construct(string $bar) {
                            $this->bar = $bar;
                        }

                        /** @psalm-pure */
                        public function withBar(Foo $f, string $bar): self {
                            $new = clone $f;
                            $new->bar = $bar;

                            return $new;
                        }
                    }',
            ],
            'allowArrayMapCallable' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Address
                    {
                        private $line1;
                        private $line2;
                        private $city;

                        /** @psalm-mutation-free */
                        public function __construct(
                            string $line1,
                            ?string $line2,
                            string $city
                        ) {
                            $this->line1 = $line1;
                            $this->line2 = $line2;
                            $this->city = $city;
                        }

                        public function __toString()
                        {
                            $parts = [
                                $this->line1,
                                $this->line2 ?? "",
                                $this->city,
                            ];

                            // Remove empty parts
                            $parts = \array_map("trim", $parts);
                            $parts = \array_filter($parts, "strlen");
                            $parts = \array_map(function(string $s) { return $s;}, $parts);

                            return \implode(", ", $parts);
                        }
                    }',
            ],
            'allowPropertyAssignmentInUnserialize' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo implements \Serializable {
                        /** @var string */
                        private $data;

                        public function __construct() {
                            $this->data = "Foo";
                        }

                        public function serialize() {
                            return $this->data;
                        }

                        public function unserialize($data) {
                            $this->data = $data;
                        }

                        public function getData(): string {
                            return $this->data;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedInterface'],
            ],
            'allowPropertyAssignmentInMagicUnserialize' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo {
                        /** @var string */
                        private $data;

                        public function __construct() {
                            $this->data = "Foo";
                        }

                        public function __serialize(): array {
                            return ["data" => $this->data];
                        }

                        /** @param array{data: string} $data */
                        public function __unserialize(array $data): void {
                            $this->data = $data["data"];
                        }

                        public function getData(): string {
                            return $this->data;
                        }
                    }',
            ],
            'annotatedMethodsFillingANewObjectOfAnImmutableClass' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo implements Serializable {
                        private string $data;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __construct(string $data) {
                            $this->data = $data;
                        }

                        public function serialize(): string {
                            return $this->data;
                        }

                        /**
                         * @param string $data
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function unserialize($data): void {
                            $this->data = $data;
                        }

                        /** @return array{data: string} */
                        public function __serialize(): array {
                            return ["data" => $this->data];
                        }

                        /**
                         * @param array{data: string} $data
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function __unserialize(array $data): void {
                            $this->data = $data["data"];
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __WakeUp(): void {
                            $this->data = "woken up";
                        }

                        /** @psalm-capabilities read-props|write-this-props */
                        public function __clone(): void {
                            $this->data = "cloned";
                        }

                        public function getData(): string {
                            return $this->data;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedInterface', 'MissingPureAnnotation'],
                'php_version' => '8.0',
            ],
            'allowMethodOverriding' => [
                'code' => '<?php
                    class A {
                        private string $a;

                        /** @psalm-mutation-free */
                        public function __construct(string $a) {
                            $this->a = $a;
                        }

                        public function getA() : string {
                            return $this->a;
                        }
                    }

                    /** @method string getA() */
                    class B extends A {}',
            ],
            'immutableClassWithCloneAndPropertyChange' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo {
                        protected string $bar;

                        public function __construct(string $bar) {
                            $this->bar = $bar;
                        }

                        public function withBar(string $bar): self {
                            $new = clone $this;
                            $new->bar = $bar;
                            return $new;
                        }
                    }',
            ],
            'immutableClassWithCloneAndPropertyAppend' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Foo {
                        protected string $bar;

                        public function __construct(string $bar) {
                            $this->bar = $bar;
                        }

                        public function withBar(string $bar): self {
                            $new = clone $this;
                            $new->bar .= $bar;
                            return $new;
                        }
                    }',
            ],
            'memoizeImmutableCalls' => [
                'code' => '<?php
                    /** @psalm-mutation-free */
                    function takesString(string $s) : void {}

                    /**
                     * @psalm-immutable
                     */
                    class DTO {
                        /** @var string|null */
                        private $error;

                        public function __construct(?string $error) {
                            $this->error = $error;
                        }

                        public function getError(): ?string {
                            return $this->error;
                        }
                    }

                    $dto = new DTO("BOOM!");

                    if ($dto->getError() !== null) {
                        takesString($dto->getError());
                    }',
            ],
            'allowConstructorPrivateUnusedMethods' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class PaymentShared
                    {
                        /** @var int */
                        private $commission;

                        public function __construct()
                        {
                            $this->test();
                            $this->commission = 1;
                        }

                        private function test(): void {}
                    }',
            ],
            'canPassImmutableIntoImmutable' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Item {
                        private int $i;

                        /** @psalm-mutation-free */
                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        /** @psalm-mutation-free */
                        public function get(): int {
                            return $this->i;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    class Immutable {
                        private $item;

                        /** @psalm-mutation-free */
                        public function __construct(Item $item) {
                            $this->item = $item;
                        }

                        public function get(): int {
                            return $this->item->get();
                        }
                    }

                    $item = new Item(5);
                    new Immutable($item);',
            ],
            'preventNonImmutableTraitInImmutableClass' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    trait ImmutableTrait {
                        public int $i = 0;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    final class NotReallyImmutableClass {
                        use ImmutableTrait;
                    }',
            ],
            'preventImmutableClassInheritingMutableParent' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class ImmutableParent {
                        public int $i = 0;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    final class ImmutableClass extends ImmutableParent {}',
            ],
            'passDateTimeZone' => [
                'code' => '<?php
                    echo (new DateTimeImmutable("now", new DateTimeZone("UTC")))->format("Y-m-d");',
            ],
            'allowPassingCloneOfMutableIntoImmutable' => [
                'code' => '<?php
                    class Item {
                        private int $i = 0;

                        /** @psalm-external-mutation-free */
                        public function mutate(): void {
                            $this->i++;
                        }

                        /** @psalm-mutation-free */
                        public function get(): int {
                            return $this->i;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    class Immutable {
                        private Item $item;

                        public function __construct(Item $item) {
                            $this->item = clone $item;
                        }

                        public function get(): int {
                            return $this->item->get();
                        }
                    }

                    $item = new Item();
                    new Immutable($item);',
            ],
            'noCrashWhenCheckingValueTwice' => [
                'code' => '<?php
                    /**
                     * @psalm-template T
                     * @psalm-immutable
                     */
                    abstract class Enum {
                        /** @var T */
                        private $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }

                        /**
                         * @return mixed
                         * @psalm-return T
                         */
                        public function getValue() {
                            return $this->value;
                        }
                    }

                    /**
                     * @extends Enum<string>
                     * @psalm-immutable
                     */
                    class TestEnum extends Enum {
                        public const TEST = "test";
                    }

                    /** @psalm-mutation-free */
                    function foo(TestEnum $e): void {
                        if ($e->getValue() === TestEnum::TEST
                            && $e->getValue() === TestEnum::TEST
                        ) {}
                    }',
            ],
            'allowMutablePropertyFetch' => [
                'code' => '<?php
                    class B {
                        public int $j = 5;
                    }

                    /**
                     * @psalm-immutable
                     */
                    class A {
                        public int $i;

                        public function __construct(int $i) {
                            $this->i = $i;
                        }

                        public function getPlusOther(B $b) : int {
                            return $this->i + $b->j;
                        }
                    }',
            ],
            'allowPassingMutableIntoImmutable' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class Immutable {
                        private $item;

                        /** @psalm-mutation-free */
                        public function __construct(Item $item) {
                            $this->item = $item;
                        }

                        public function get(): int {
                            return $this->item->get();
                        }
                    }

                    class Item {
                        private int $i = 0;

                        /** @psalm-external-mutation-free */
                        public function mutate(): void {
                            $this->i++;
                        }

                        /** @psalm-mutation-free */
                        public function get(): int {
                            return $this->i;
                        }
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
            'mutatedCallResultIsNotKeptByTheConstructorInitializationPass' => [
                'code' => '<?php
                    final class Foo {
                        private ?DateTimeImmutable $date = null;

                        public function getDate(): ?DateTimeImmutable {
                            return $this->date;
                        }

                        public function setDate(?DateTimeImmutable $date): void {
                            $this->date = $date;
                        }
                    }

                    final class Bar {
                        public ?string $tz;

                        public function __construct(Foo $foo) {
                            if ($foo->getDate()) {
                                $foo->setDate(null);
                                if ($foo->getDate() === null) {
                                    return;
                                }
                                $this->tz = "x";
                            } else {
                                $this->tz = "y";
                            }
                        }
                    }',
                'error_message' => 'PropertyNotSetInConstructor',
            ],
            'impureGlobalImmutable' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /**
                         * @global string $bar
                         */
                        public function foo() : string {
                            global $bar;
                            return $bar;
                        }
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'allowMutationFreeCallInMutationFreeContext' => [
                'code' => '<?php

                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): array {
                        /** @var mixed $arr */
                        $arr = $GLOBALS["cachedData"] ?? [];

                        return is_array($arr) ? $arr : [];
                    }

                    /**
                     * @psalm-mutation-free
                     * @return mixed
                     */
                    function getDataItem(string $key) {
                        return getData()[$key] ?? null;
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowOnlyMutationFreeInPureContext' => [
                'code' => '<?php

                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): array {
                        /** @psalm-suppress ImpureGlobalVariable */
                        /** @var mixed $arr */
                        $arr = $GLOBALS["cachedData"] ?? [];

                        return is_array($arr) ? $arr : [];
                    }

                    /**
                     * @psalm-pure
                     * @return mixed
                     */
                    function getDataItem(string $key) {
                        return getData()[$key] ?? null;
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],

            'immutablePropertyAssignmentInternally' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var int */
                        private $a;

                        /** @var string */
                        public $b;

                        public function __construct(int $a, string $b) {
                            $this->a = $a;
                            $this->b = $b;
                        }

                        public function setA(int $a): void {
                            $this->a = $a;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'immutablePropertyAssignmentExternally' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var int */
                        private $a;

                        /** @var string */
                        public $b;

                        public function __construct(int $a, string $b) {
                            $this->a = $a;
                            $this->b = $b;
                        }
                    }

                    $a = new A(4, "hello");

                    $a->b = "goodbye";',
                'error_message' => 'InaccessibleProperty',
            ],
            'unprefixedImmutablePropertyAssignmentExternally' => [
                'code' => <<<'PHP'
                    <?php
                    /** @immutable */
                    final class A {
                        public function __construct(public int $n) {}
                    }

                    $a = new A(4);
                    $a->n = 5;
                    PHP,
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'phpstanImmutablePropertyAssignmentExternally' => [
                'code' => <<<'PHP'
                    <?php
                    /** @phpstan-immutable */
                    final class A {
                        public function __construct(public int $n) {}
                    }

                    $a = new A(4);
                    $a->n = 5;
                    PHP,
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:1',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unprefixedImmutableMethodWritingItsObject' => [
                'code' => <<<'PHP'
                    <?php
                    /** @immutable */
                    final class Counter {
                        public int $n = 0;

                        public function increment(): void {
                            $this->n = 1;
                        }
                    }
                    PHP,
                'error_message' => 'InaccessibleProperty',
            ],
            'mutableClassExtendingAnUnprefixedImmutableOne' => [
                'code' => <<<'PHP'
                    <?php
                    /** @immutable */
                    abstract class Shape {}

                    final class Square extends Shape {
                        public int $side = 1;
                    }
                    PHP,
                'error_message' => 'ImmutableDependency',
            ],
            'psalmPureWinsOverUnprefixedImmutable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @immutable
                     * @psalm-pure
                     */
                    final class A {
                        private string $s = 'a';

                        public function get(): string {
                            return $this->s;
                        }
                    }
                    PHP,
                'error_message' => 'Property A::$s is declared in a pure class',
            ],
            'immutablePropertyAssignmentAfterNarrowingThis' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        public int $n = 0;

                        public function set(): void {
                            if ($this instanceof B) {
                                $this->n = 4;
                            }

                            $this->n = 5;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    final class B extends A {}',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33',
            ],
            'callImpureFunction' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var int */
                        private $a;

                        /** @var string */
                        public $b;

                        public function __construct(int $a, string $b) {
                            $this->a = $a;
                            $this->b = $b;
                        }

                        public function bar() : void {
                            header("Location: https://vimeo.com");
                        }
                    }',
                'error_message' => 'ImpureFunctionCall',
            ],
            'callExternalClassMethod' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var string */
                        public $a;

                        public function __construct(string $a) {
                            $this->a = $a;
                        }

                        public function getA() : string {
                            return $this->a;
                        }

                        public function redirectToA() : void {
                            B::setRedirectHeader($this->getA());
                        }
                    }

                    class B {
                        public static function setRedirectHeader(string $s) : void {
                            header("Location: $s");
                        }
                    }',
                'error_message' => 'ImpureMethodCall',
            ],/*
            'mustBeImmutableInferred' => [
                'code' => '<?php
                    interface SomethingThatCouldBeImmutable {
                        /** @psalm-mutation-free * /
                        public function someInteger() : int;
                    }',
                'error_message' => 'MissingImmutableAnnotation',
            ],*/
            'mustBePure' => [
                'code' => '<?php
                    abstract class test {
                        abstract public function somePure(int $a) : int;
                    }',
                'error_message' => 'MissingAbstractPureAnnotation',
            ],
            'mustBePure2' => [
                'code' => '<?php
                    interface test {
                        public function somePure(int $a) : int;
                    }',
                'error_message' => 'MissingAbstractPureAnnotation',
            ],
            'mustBePureWhenOnlyTheImplementerIsAnnotated' => [
                'code' => '<?php
                    interface test {
                        public function somePure(int $a) : int;
                    }

                    /** @psalm-immutable */
                    abstract class impl implements test {}',
                'error_message' => 'MissingAbstractPureAnnotation',
            ],
            'mustBePureWhenOnlyTheTraitUserIsAnnotated' => [
                'code' => '<?php
                    /** @psalm-mutable */
                    trait T {
                        abstract public function ok(int $a) : int;
                    }

                    trait U {
                        abstract public function somePure(int $a) : int;
                    }

                    /** @psalm-mutable */
                    abstract class test {
                        use T;
                        use U;
                    }',
                'error_message' => 'MissingAbstractPureAnnotation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:50',
            ],
            'mustBeImmutableLikeInterfaces' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    interface SomethingImmutable {
                        public function someInteger() : int;
                    }

                    class MutableImplementation implements SomethingImmutable {
                        private int $counter = 0;
                        public function someInteger() : int {
                            return ++$this->counter;
                        }
                    }',
                'error_message' => 'ImmutableDependency',
            ],
            'couldBePure' => [
                'code' => '<?php
                    function couldBePure(int $a) : int {
                        return $a * 2;
                    }',
                'error_message' => 'MissingPureAnnotation',
            ],
            'preventNonImmutableTraitInImmutableClass' => [
                'code' => '<?php
                    trait MutableTrait {
                        public int $i = 0;

                        public function increment() : void {
                            $this->i++;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    final class NotReallyImmutableClass {
                        use MutableTrait;
                    }',
                'error_message' => 'MutableDependency',
            ],
            'preventImmutableClassInheritingMutableParent' => [
                'code' => '<?php
                    class MutableParent {
                        public int $i = 0;

                        /** @psalm-external-mutation-free */
                        public function increment() : void {
                            $this->i++;
                        }
                    }

                    /**
                     * @psalm-immutable
                     */
                    final class NotReallyImmutableClass extends MutableParent {}',
                'error_message' => 'MutableDependency',
            ],
            'annotatedMethodWritingItsObjectInAnImmutableClass' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function set(array $data): void {
                            $this->count = count($data);
                        }
                    }',
                'error_message' => 'set is marked @psalm-capabilities read-props|write-this-props but its containing class',
                'error_levels' => ['InaccessibleProperty'],
            ],
            'annotatedUnserializeOfAnImmutableClassThatIsNotSerializable' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        private int $count = 0;

                        /** @psalm-capabilities read-props|write-this-props */
                        public function unserialize(array $data): void {
                            $this->count = count($data);
                        }
                    }',
                'error_message' => 'unserialize is marked @psalm-capabilities read-props|write-this-props but its containing class',
                'error_levels' => ['InaccessibleProperty'],
            ],
            'annotatedUnserializeDoingIoInAnImmutableClass' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        /** @psalm-capabilities read-props|write-this-props|io */
                        public function __unserialize(array $data): void {
                            echo count($data);
                        }
                    }',
                'error_message' => '__unserialize is marked @psalm-capabilities read-props|write-this-props|io but its containing class',
            ],
            'mutationInPropertyAssignment' => [
                'code' => '<?php
                    class D {
                        private string $s;

                        /** @psalm-mutation-free */
                        public function __construct(string $s) {
                            $this->s = $s;
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function getShort() : string {
                            return substr($this->s, 0, 5);
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function getShortMutating() : string {
                            $this->s = "hello";
                            return substr($this->s, 0, 5);
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'mutationInPropertyConcat' => [
                'code' => '<?php
                    class D {
                        private string $s;

                        /** @psalm-mutation-free */
                        public function __construct(string $s) {
                            $this->s = $s;
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function getShort() : string {
                            return substr($this->s, 0, 5);
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function getShortMutating() : string {
                            $this->s .= "hello";
                            return substr($this->s, 0, 5);
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment',
            ],
            'readonlyByRefInClass' => [
                'code' => '<?php
                    namespace World;

                    final class Foo
                    {
                        /**
                         * @readonly
                         */
                        public array $values;

                        /** @psalm-mutation-free */
                        public function __construct(array $values)
                        {
                            $this->values = $values;
                        }

                        /**
                         * @return mixed
                         * @psalm-mutation-free
                         */
                        public function bar()
                        {
                            return reset($this->values);
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'readonlyByRef' => [
                'code' => '<?php
                    namespace World;

                    final class Foo
                    {
                        /**
                         * @readonly
                         */
                        public array $values;

                        public function __construct(array $values)
                        {
                            $this->values = $values;
                        }
                    }

                    $x = new Foo([]);
                    reset($x->values);',
                'error_message' => 'InaccessibleProperty',
            ],
            'readonlyByRefCustomFunction' => [
                'code' => '<?php
                    namespace World;

                    final class Foo
                    {
                        /**
                         * @readonly
                         */
                        public array $values;

                        public function __construct(array $values)
                        {
                            $this->values = $values;
                        }
                    }

                    /**
                     * @psalm-mutation-free
                     * 
                     * @param string $a
                     * @param array $b
                     * @return void
                     */
                    function bar($a, &$b) {}

                    $x = new Foo([]);
                    bar("hello", $x->values);',
                'error_message' => 'InaccessibleProperty',
            ],
            'preventUnset' => [
                'code' => '<?php
                    /**
                     * @psalm-immutable
                     */
                    class A {
                        /** @var string */
                        public $b;

                        public function __construct(string $b) {
                            $this->b = $b;
                        }
                    }

                    $a = new A("hello");
                    unset($a->b);',
                'error_message' => 'InaccessibleProperty',
            ],
            'disallowGlobalMutationInMutationFreeContext' => [
                'code' => '<?php

                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        $GLOBALS["cachedData"] = "asd";

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowGlobalMutationInMutationFreeContext2' => [
                'code' => '<?php

                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        if (isset($GLOBALS["cachedData"])) {
                            $GLOBALS["cachedData"] = "asd";
                        }

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowGlobalMutationUnsetInMutationFreeContext' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        unset($GLOBALS["cachedData"]);

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowGlobalMutationUnsetInMutationFreeContext2' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        global $asd;
                        unset($asd);

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowGlobalMutationInMutationFreeContext3' => [
                'code' => '<?php
                    /**
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        global $asd;

                        $asd = "asd";

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
            'disallowGlobalMutationInMutationFreeContext4' => [
                'code' => '<?php
                    /**
                     * @global string $asd
                     * @psalm-mutation-free
                     */
                    function getData(): string {
                        global $asd;

                        $asd = "asd";

                        return "asd";
                    }',
                'error_message' => 'ImpureGlobalVariable',
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class IfThisIsTest extends TestCase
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
            'worksAfterConvert' => [
                'code' => '<?php
                    interface I {
                        /**
                         * @return void
                         */
                        public function test();
                    }

                    class F implements I
                    {
                        /**
                         * @psalm-this-out I
                         * @return void
                         */
                        public function convert() {}

                        /**
                         * @psalm-if-this-is I
                         * @return void
                         */
                        public function test() {}
                    }

                    $f = new F();
                    $f->convert();
                    $f->test();
                ',
            ],
            'withTemplate' => [
                'code' => '<?php
                class Frozen {}
                class Unfrozen {}

                /**
                 * @template T of Frozen|Unfrozen
                 */
                class Foo
                {
                    /**
                     * @var T
                     */
                    private $state;

                    /**
                     * @param T $state
                     */
                    public function __construct($state)
                    {
                        $this->state = $state;
                    }

                    /**
                     * @param string $name
                     * @param mixed $val
                     * @psalm-if-this-is Foo<Unfrozen>
                     * @return void
                     */
                    public function set($name, $val)
                    {
                    }

                    /**
                     * @return Foo<Frozen>
                     */
                    public function freeze()
                    {
                        /** @var Foo<Frozen> */
                        $f = clone $this;
                        return $f;
                    }
                }

                $f = new Foo(new Unfrozen());
                $f->set("asd", 10);
                ',
            ],
            'subclass' => [
                'code' => '<?php
                class G
                {
                    /**
                     * @psalm-if-this-is G
                     * @return void
                     */
                    public function test() {}
                }

                class F extends G
                {
                }

                $f = new F();
                $f->test();
                ',
            ],
            'ifThisIsWithSelfAlias' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     */
                    final class App
                    {
                        /**
                         * @psalm-if-this-is self<"idle">
                         * @psalm-this-out self<"started">
                         */
                        public function start(): void
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /** @var App<"idle"> */
                    $app = new App();
                    $app->start();
                ',
            ],
            'ifThisIsSelfInATraitIsTheClassUsingIt' => [
                'code' => '<?php
                    /** @template T */
                    trait Startable {
                        /** @psalm-if-this-is self */
                        public function check(): void {}

                        /** @psalm-if-this-is self<int> */
                        public function start(): void {}
                    }

                    /** @template T */
                    class App {
                        /** @use Startable<T> */
                        use Startable;

                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /**
                     * @template T
                     * @extends App<T>
                     */
                    final class SubApp extends App {}

                    (new App("a"))->check();
                    (new App(1))->start();
                    (new SubApp(1))->start();
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ifThisIsStaticIsTheClassOfTheReceiver' => [
                'code' => '<?php
                    /** @template T */
                    class App {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}

                        /** @psalm-if-this-is static<int> */
                        public function start(): void {}

                        /** @psalm-if-this-is static */
                        public function check(): void {}
                    }

                    /**
                     * @template T
                     * @extends App<T>
                     */
                    class SubApp extends App {}

                    /**
                     * @param App<int> $app
                     * @param SubApp<int> $sub
                     */
                    function start(App $app, SubApp $sub): void {
                        $app->start();
                        $sub->start();
                        $app->check();
                        $sub->check();
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ifThisIsParent' => [
                'code' => '<?php
                    /** @template T */
                    class Base {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    trait Startable {
                        /** @psalm-if-this-is parent<int> */
                        public function startFromTrait(): void {}
                    }

                    /**
                     * @template T
                     * @extends Base<T>
                     */
                    final class App extends Base {
                        use Startable;

                        /** @psalm-if-this-is parent<int> */
                        public function start(): void {}
                    }

                    (new App(1))->start();
                    (new App(1))->startFromTrait();
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ifThisIsAndThisOutAtTheSameTime' => [
                'code' => '<?php
                    /**
                     * @template T of string
                     */
                    final class App
                    {
                        /**
                         * @psalm-if-this-is App<"idle">
                         * @psalm-this-out App<"started">
                         */
                        public function start(): void
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /** @var App<"idle"> */
                    $app = new App();
                    $app->start();
                ',
            ],
            'ifThisIsChangeThisTypeInsideMethod' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    final class Option
                    {
                        /**
                         * @return T|null
                         */
                        public function unwrap()
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /**
                     * @template T
                     */
                    final class ArrayList
                    {
                        /** @var list<T> */
                        private $items;

                        /**
                         * @param list<T> $items
                         */
                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        /**
                         * @psalm-if-this-is ArrayList<Option<int>>
                         * @return ArrayList<int>
                         */
                        public function compact(): ArrayList
                        {
                            $values = [];

                            foreach ($this->items as $item) {
                                $value = $item->unwrap();

                                if (null !== $value) {
                                    $values[] = $value;
                                }
                            }

                            return new self($values);
                        }
                    }

                    /** @var ArrayList<Option<int>> $list */
                    $list = new ArrayList([]);
                    $numbers = $list->compact();
                ',
                'assertions' => [
                    '$numbers' => 'ArrayList<int>',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
            ],
            'ifThisIsResolveTemplateParams' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     */
                    final class Option
                    {
                        /** @return T|null */
                        public function unwrap() { throw new RuntimeException("???"); }
                    }

                    /**
                     * @template-covariant L
                     * @template-covariant R
                     */
                    final class Either
                    {
                        /** @return R|null */
                        public function unwrap() { throw new RuntimeException("???"); }
                    }

                    /**
                     * @template T
                     */
                    final class ArrayList
                    {
                        /** @var list<T> */
                        private $items;

                        /**
                         * @param list<T> $items
                         */
                        public function __construct(array $items)
                        {
                            $this->items = $items;
                        }

                        /**
                         * @template A
                         * @template B
                         * @template TOption of Option<A>
                         * @template TEither of Either<mixed, B>
                         *
                         * @psalm-if-this-is ArrayList<TOption|TEither>
                         * @return ArrayList<A|B>
                         */
                        public function compact(): ArrayList
                        {
                            $values = [];

                            foreach ($this->items as $item) {
                                $value = $item->unwrap();

                                if (null !== $value) {
                                    $values[] = $value;
                                }
                            }

                            return new self($values);
                        }
                    }

                    /** @var ArrayList<Either<Exception, int>|Option<int>> $list */
                    $list = new ArrayList([]);
                    $numbers = $list->compact();
                ',
                'assertions' => [
                    '$numbers' => 'ArrayList<int>',
                ],
                'ignored_issues' => ['LessSpecificReturnType'],
            ],
            'ifThisIsTemplateNamedAsTheTemplateOfAnOverriddenMethod' => [
                'code' => '<?php
                    /** @template T */
                    interface Unwrap {
                        /** @return mixed */
                        public function unwrap();
                    }

                    /**
                     * @template U
                     * @implements Unwrap<string>
                     */
                    final class Box implements Unwrap {
                        /** @param U $value */
                        public function __construct(public mixed $value) {}

                        /**
                         * @template T
                         * @psalm-if-this-is Box<list<T>>
                         * @return T
                         */
                        public function unwrap() {
                            throw new Exception();
                        }
                    }

                    /** @param Box<list<int>> $box */
                    function test(Box $box): void {
                        $value = $box->unwrap();
                        /** @psalm-check-type-exact $value = int */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'ifThisIsTemplateNamedAsTheTemplateOfAnOverriddenMethodWithoutReturnType' => [
                'code' => '<?php
                    /** @template T */
                    interface Unwrap {
                        public function unwrap();
                    }

                    /**
                     * @template U
                     * @implements Unwrap<string>
                     */
                    final class Box implements Unwrap {
                        /** @param U $value */
                        public function __construct(public mixed $value) {}

                        /**
                         * @template T
                         * @psalm-if-this-is Box<list<T>>
                         * @return T
                         */
                        public function unwrap() {
                            throw new Exception();
                        }
                    }

                    /** @param Box<list<int>> $box */
                    function test(Box $box): void {
                        $value = $box->unwrap();
                        /** @psalm-check-type-exact $value = int */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'ifThisIsKeepsThisLateStatic' => [
                'code' => '<?php
                    /** @template T */
                    class Coll {
                        public function fluent(): static {
                            return $this;
                        }

                        /**
                         * @psalm-if-this-is Coll<int>
                         */
                        public function sumOnly(): static {
                            return $this->fluent();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    /**
     * @return array<string, array{code: string, error_message: string, error_levels?: list<string>, php_version?: string}>
     * @psalm-pure
     */
    #[Override]
    public static function providerInvalidCodeParse(): iterable
    {
        return [
            'parameterConditionalTypeIsReportedInsteadOfCrashing' => [
                'code' => '<?php
                    class A {
                        /** @psalm-if-this-is ($key is null ? int : string) */
                        public function s(?int $key): void {}
                    }

                    $a = new A();
                    $a->s(null);
                    ',
                'error_message' => 'InvalidDocblock',
            ],
            'ifThisIsWithEnumCaseTemplateArgument' => [
                'code' => '<?php
                    enum EnumA: string {
                        case FOO = "foo";
                        case BAR = "bar";
                    }

                    /**
                     * @template T of EnumA
                     */
                    final class C {
                        /** @var T */
                        public $data;

                        /** @param T $data */
                        public function __construct($data) {
                            $this->data = $data;
                        }

                        /**
                         * @psalm-if-this-is self<EnumA::FOO>
                         */
                        public function doSomething(): void {
                            /** @psalm-trace $data */
                            $data = $this->data;
                        }
                    }
                ',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:29 - $data: enum(EnumA::FOO',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'failsWithWrongTemplate1' => [
                'code' => '<?php

                /**
                 * @template T
                 */
                class a {
                    /**
                     * @var T
                     */
                    private $data;
                    /**
                     * @param T $data
                     */
                    public function __construct($data) {
                        $this->data = $data;
                    }
                    /**
                     * @psalm-if-this-is a<int>
                     */
                    public function test(): void {
                    }
                }

                $i = new a("test");
                $i->test();
                ',
                'error_message' => 'IfThisIsMismatch',
            ],
            'failsWithWrongTemplate2' => [
                'code' => '<?php
                class Frozen {}
                class Unfrozen {}

                /**
                 * @template T of Frozen|Unfrozen
                 */
                class Foo
                {
                    /**
                     * @var T
                     */
                    private $state;

                    /**
                     * @param T $state
                     */
                    public function __construct($state)
                    {
                        $this->state = $state;
                    }

                    /**
                     * @param string $name
                     * @param mixed $val
                     * @psalm-if-this-is Foo<Unfrozen>
                     * @return void
                     */
                    public function set($name, $val) {}

                    /**
                     * @return Foo<Frozen>
                     */
                    public function freeze()
                    {
                        /** @var Foo<Frozen> */
                        $f = clone $this;
                        return $f;
                    }
                }

                $f = new Foo(new Unfrozen());
                $f->set("asd", 10);
                $g = $f->freeze();
                $g->set("asd", 20);  // Fails
                ',
                'error_message' => 'IfThisIsMismatch',
            ],
            'failsWithWrongTemplateOfStatic' => [
                'code' => '<?php
                    /** @template T */
                    class App {
                        /** @psalm-if-this-is static<int> */
                        public function start(): void {}
                    }

                    /** @param App<string> $app */
                    function start(App $app): void {
                        $app->start();
                    }',
                'error_message' => 'Class type must be App<int> current type App<string',
            ],
            'failsWithWrongTemplateOfTheClassUsingATrait' => [
                'code' => '<?php
                    trait Startable {
                        /** @psalm-if-this-is self<int> */
                        public function start(): void {}
                    }

                    /** @template T */
                    final class App {
                        use Startable;

                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @var App<string> $app */
                    $app = new App("a");
                    $app->start();',
                'error_message' => 'Class type must be App<int> current type App<string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'failWithInvalidTemplateConstraint' => [
                'code' => '<?php
                    /** @template T */
                    final class Option { }

                    /**
                     * @template T
                     */
                    final class ArrayList
                    {
                        /**
                         * @template A
                         * @psalm-if-this-is ArrayList<Option<A>>
                         * @return ArrayList<A>
                         */
                        public function compact(): ArrayList
                        {
                            throw new RuntimeException("???");
                        }
                    }

                    /** @var ArrayList<int> $list */
                    $list = new ArrayList();
                    $numbers = $list->compact();',
                'error_message' => 'IfThisIsMismatch',
            ],
            'unparseableTypeIsReportedInsteadOfCrashing' => [
                'code' => '<?php
                    class A {
                        /** @psalm-if-this-is garbage<<< */
                        public function t(): void {}
                    }',
                'error_message' => 'InvalidDocblock',
            ],
        ];
    }
}

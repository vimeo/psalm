<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\RefactorException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestConfig;

use function str_contains;

final class ClassMoveTest extends DeferredAnalyzerTestCase
{
    protected ProjectAnalyzer $project_analyzer;

    /**
     * @param array<string, string> $migrations
     */
    #[DataProvider('providerValidCodeParse')]
    public function testValidCode(
        string $input,
        string $output,
        array $migrations,
    ): void {
        $test_name = $this->getTestName();
        if (str_contains($test_name, 'SKIPPED-')) {
            $this->markTestSkipped('Skipped due to a bug.');
        }

        $config = new TestConfig();

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $context = new Context();

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            $input,
        );

        $codebase = $this->project_analyzer->getCodebase();

        $this->project_analyzer->refactorCodeAfterCompletion($migrations);

        $this->analyzeFile($file_path, $context);

        $this->project_analyzer->prepareMigration();

        $codebase->analyzer->updateFile($file_path, false);

        $this->project_analyzer->migrateCode();

        $this->assertSame($output, $codebase->getFileContents($file_path));
    }

    /**
     * @return array<string, array{string, array<string, string>, string}>
     * @psalm-pure
     */
    public static function providerMovesThatTakeSomethingElseAlong(): array
    {
        return [
            'class' => ['namespace Ns; class Near {} class C {}', ['Ns\C' => 'Other\C'], 'Ns\Near'],
            'function' => ['namespace Ns; class C {} function near(): void {}', ['Ns\C' => 'Other\C'], 'Ns\near()'],
            'constant' => ['namespace Ns; const A = 1, NEAR = 2; class C {}', ['Ns\C' => 'Other\C'], 'Ns\A'],
            'constant with the name of the class' => [
                'namespace Ns; const C = 1; class C {}',
                ['Ns\C' => 'Other\C'],
                'Ns\C',
            ],
            'in an if' => [
                'namespace Ns; class C {} if (!\class_exists("Ns\Near")) { class Near {} }',
                ['Ns\C' => 'Other\C'],
                'Ns\Near',
            ],
            'out of the global namespace' => ['class Near {} class C {}', ['C' => 'Other\C'], 'Near'],
            'moved elsewhere' => [
                'namespace Ns; class Near {} class C {}',
                ['Ns\C' => 'Other\C', 'Ns\Near' => 'Third\Near'],
                'Ns\Near',
            ],
            'all classes of the namespace' => [
                'namespace Ns; class C {} class D {} function near(): void {}',
                ['Ns\*' => 'Other\*'],
                'Ns\near()',
            ],
        ];
    }

    /**
     * @param array<string, string> $migrations
     */
    #[DataProvider('providerMovesThatTakeSomethingElseAlong')]
    public function testAMoveThatTakesSomethingElseAlongIsRefused(
        string $code,
        array $migrations,
        string $also_moved,
    ): void {
        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $this->file_provider,
                new FakeParserCacheProvider(),
            ),
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, '<?php ' . $code);
        $this->project_analyzer->refactorCodeAfterCompletion($migrations);

        $this->expectException(RefactorException::class);
        $this->expectExceptionMessage(': ' . $also_moved . ' is declared next to it and would move too');

        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return array<string,array{input:string,output:string,migrations:array<string, string>}>
     * @psalm-pure
     */
    public static function providerValidCodeParse(): array
    {
        return [
            'renameClassWhoseConstantIsFetchedOnAnExpression' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 1;
                    }

                    class Repo {
                        public function get(): A {
                            return new A();
                        }
                    }

                    function f(Repo $r): int {
                        return $r->get()::C + (new A())::C;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        const C = 1;
                    }

                    class Repo {
                        public function get(): B {
                            return new B();
                        }
                    }

                    function f(Repo $r): int {
                        return $r->get()::C + (new B())::C;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInPhpStormMetadata' => [
                'input' => '<?php
                    namespace PHPSTORM_META;

                    use Ns\A;

                    override(\Ns\make(0), map(["a" => A::class, "b" => \Ns\A::class]));

                    namespace Ns;

                    class A {}',
                'output' => '<?php
                    namespace PHPSTORM_META;

                    use Ns\B;

                    override(\Ns\make(0), map(["a" => B::class, "b" => B::class]));

                    namespace Ns;

                    class B {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInDocblockOfTypedProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    class C {
                        /** @var list<A> */
                        public array $items = [];
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    class C {
                        /** @var list<B> */
                        public array $items = [];
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInDocblockOfPromotedProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class Old {}

                    final class A {
                        public function __construct(
                            /** @var list<Old> */
                            private array $list,
                            /** @var Old|null */
                            private $untyped,
                        ) {}
                    }',
                'output' => '<?php
                    namespace Ns;

                    class Fresh {}

                    final class A {
                        public function __construct(
                            /** @var list<Fresh> */
                            private array $list,
                            /** @var Fresh|null */
                            private $untyped,
                        ) {}
                    }',
                'migrations' => [
                    'Ns\Old' => 'Ns\Fresh',
                ],
            ],
            'renameClassOfAShapeConstantKeyNextToAClassStringKeyInDocblock' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public const ID = "id";
                    }

                    class User {}

                    /** @param array{User::class: int, A::ID: int} $row */
                    function read(array $row): void {
                        echo $row["id"];
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        public const ID = "id";
                    }

                    class User {}

                    /** @param array{\'Ns\\\\User\'::class: int, B::ID: int} $row */
                    function read(array $row): void {
                        echo $row["id"];
                    }',
                'migrations' => [
                    'Ns\\A' => 'Ns\\B',
                ],
            ],
            'renameClassInAParamTypeWithMoreThanThreeLiterals' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /** @param A|\'a\'|\'b\'|\'c\'|\'d\' $value */
                    function f($value): void {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /** @param \'a\'|\'b\'|\'c\'|\'d\'|B $value */
                    function f($value): void {}',
                'migrations' => [
                    'Ns\\A' => 'Ns\\B',
                ],
            ],
            'renameClassInTheConditionalReturnTypeOnAParameter' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @return ($flag is true ? A : string)
                     */
                    function foo(bool $flag) {
                        return $flag ? new A() : "a";
                    }

                    class C {
                        /**
                         * @param int|null $count
                         * @return ($count is null ? A : ($other is true ? list<A> : string))
                         */
                        public function bar(?int $count, bool $other) {
                            return $count === null ? new A() : ($other ? [new A()] : "a");
                        }
                    }

                    /**
                     * @template T of bool
                     * @param T $own
                     * @return (T is true ? A : string)
                     */
                    function baz(bool $own) {
                        return $own ? new A() : "a";
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @return ($flag is true ? B : string)
                     */
                    function foo(bool $flag) {
                        return $flag ? new B() : "a";
                    }

                    class C {
                        /**
                         * @param int|null $count
                         * @return ($count is null ? B : ($other is true ? list<B> : string))
                         */
                        public function bar(?int $count, bool $other) {
                            return $count === null ? new B() : ($other ? [new B()] : "a");
                        }
                    }

                    /**
                     * @template T of bool
                     * @param T $own
                     * @return (T is true ? B : string)
                     */
                    function baz(bool $own) {
                        return $own ? new B() : "a";
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInTheBoundOfATemplate' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @template T of A
                     * @template-covariant U as list<A>|null the type
                     */
                    interface I {}

                    /** @template T as A */
                    trait Tr {
                        /**
                         * @template W of A|null
                         * @param W $w
                         */
                        public function tr($w): void {}
                    }

                    /**
                     * @template T of A
                     * @psalm-template V of array{
                     *     a: A,
                     * }
                     * @template O of object
                     */
                    final class C {
                        use Tr;
                    }

                    /** @template T of A|null super A = A */
                    interface Bounded {}

                    /**
                     * @template T of A|null
                     *     super A
                     *     = A
                     */
                    interface BoundedOnSeveralLines {}

                    /** @template T of array{a:' . "\t" . 'A} super array{a: A} */
                    interface BoundedWithATab {}

                    /**
                     * @template T of A
                     * @template U of T
                     * @param T $t
                     * @param class-string<U> $u
                     * @return T
                     */
                    function f($t, string $u) {
                        return $t;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @template T of B
                     * @template-covariant U as list<B>|null the type
                     */
                    interface I {}

                    /** @template T as B */
                    trait Tr {
                        /**
                         * @template W of B|null
                         * @param W $w
                         */
                        public function tr($w): void {}
                    }

                    /**
                     * @template T of B
                     * @psalm-template V of array{a: B}
                     * @template O of object
                     */
                    final class C {
                        use Tr;
                    }

                    /** @template T of B|null super B = B */
                    interface Bounded {}

                    /**
                     * @template T of B|null
                     *     super B
                     *     = B
                     */
                    interface BoundedOnSeveralLines {}

                    /** @template T of array{a: B} super array{a: B} */
                    interface BoundedWithATab {}

                    /**
                     * @template T of B
                     * @template U of T
                     * @param T $t
                     * @param class-string<U> $u
                     * @return T
                     */
                    function f($t, string $u) {
                        return $t;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInEachTypeOfTheTemplatesAsWritten' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}
                    class D extends A {}

                    /** @template T of A*/
                    interface Glued {}

                    /**
                     * @template T of A=D
                     * @template U of A = A the type
                     * @template V = A
                     * @template W of array{"=": A} = array{"=": D}
                     */
                    interface Defaults {}

                    /**
                     * @template T of object
                     * @psalm-template T of A
                     */
                    interface TwoForms {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}
                    class D extends B {}

                    /** @template T of B*/
                    interface Glued {}

                    /**
                     * @template T of B=D
                     * @template U of B = B the type
                     * @template V = B
                     * @template W of array{\'=\': B} = array{"=": D}
                     */
                    interface Defaults {}

                    /**
                     * @template T of object
                     * @psalm-template T of B
                     */
                    interface TwoForms {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'moveClassKeepsTheTypeAliasesInTheBoundsOfItsTemplates' => [
                'input' => '<?php
                    namespace Ns {
                        class A {}

                        /** @psalm-type Imported = array{y: int} */
                        class Types {}
                    }

                    namespace Ns {
                        /**
                         * @psalm-type Al = array{x: int}
                         * @psalm-import-type Imported from Types
                         * @template T of Al
                         * @template U of Imported
                         * @template V of A
                         */
                        final class C {
                            /**
                             * @template O of Al
                             * @param O $o
                             */
                            public function f($o): void {}
                        }
                    }',
                'output' => '<?php
                    namespace Ns {
                        class A {}

                        /** @psalm-type Imported = array{y: int} */
                        class Types {}
                    }

                    namespace Other {
                        /**
                         * @psalm-type Al = array{x: int}
                         * @psalm-import-type Imported from \Ns\Types
                         * @template T of Al
                         * @template U of Imported
                         * @template V of \Ns\A
                         */
                        final class C {
                            /**
                             * @template O of Al
                             * @param O $o
                             */
                            public function f($o): void {}
                        }
                    }',
                'migrations' => [
                    'Ns\C' => 'Other\C',
                ],
            ],
            'renameClassInAssertionsAndOutTypes' => [
                'input' => '<?php
                    namespace Ns;

                    /** @template T */
                    class A {}

                    /** @psalm-assert !A $value */
                    function f(mixed $value): void {
                        if ($value instanceof A) {
                            throw new \Exception();
                        }
                    }

                    /**
                     * @psalm-assert-if-true =A<int> $value
                     * @phpstan-assert-if-false string $value
                     */
                    function g(mixed $value): bool {
                        return $value instanceof A;
                    }

                    /** @param-out A<int> $value */
                    function h(mixed &$value): void {
                        /** @var A<int> */
                        $value = new A();
                        /** @psalm-check-type $value = A<int> */
                    }

                    /** @template T */
                    class Box {
                        /**
                         * @psalm-self-out self<A<int>>
                         * @psalm-if-this-is self<A<string>>
                         */
                        public function set(): void {}
                    }',
                'output' => '<?php
                    namespace Ns;

                    /** @template T */
                    class B {}

                    /** @psalm-assert !B $value */
                    function f(mixed $value): void {
                        if ($value instanceof B) {
                            throw new \Exception();
                        }
                    }

                    /**
                     * @psalm-assert-if-true =B<int> $value
                     * @phpstan-assert-if-false string $value
                     */
                    function g(mixed $value): bool {
                        return $value instanceof B;
                    }

                    /** @param-out B<int> $value */
                    function h(mixed &$value): void {
                        /** @var B<int> */
                        $value = new B();
                        /** @psalm-check-type $value = B<int> */
                    }

                    /** @template T */
                    class Box {
                        /**
                         * @psalm-self-out self<B<int>>
                         * @psalm-if-this-is self<B<string>>
                         */
                        public function set(): void {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInTheReferencesOfADocblock' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        const C = 1;
                        public int $p = 1;
                        public function m(): void {}
                    }

                    /**
                     * See {@see A} and {@link \Ns\A::m() the method}.
                     *
                     * @see A
                     * @see A::m()
                     * @see A::$p the property
                     * @link A the class
                     * @uses \Ns\A::C
                     */
                    function f(): void {
                        /** @see A */
                        echo 1;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        const C = 1;
                        public int $p = 1;
                        public function m(): void {}
                    }

                    /**
                     * See {@see B} and {@link \Ns\B::m() the method}.
                     *
                     * @see B
                     * @see B::m()
                     * @see B::$p the property
                     * @link B the class
                     * @uses \Ns\B::C
                     */
                    function f(): void {
                        /** @see B */
                        echo 1;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInTheTagsOfClassLikes' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /** @template T */
                    interface I {}

                    /** @template T */
                    trait Tr {}

                    /**
                     * @template T
                     * @mixin T
                     */
                    class P {}

                    /**
                     * The docblock *  keeps   its spacing
                     *
                     * @mixin A
                     * @property A $one
                     * @property-read ?A $two the two
                     * @psalm-property-write list<A> $three
                     * @method A foo(A $a, callable(A): A $b = null)
                     * @method static bar(): A|int
                     * @extends P<A>
                     * @implements I<\Ns\A>
                     * @psalm-type Foo = array{
                     *     A: A, // the key A
                     *     \'A\': \'A\',
                     *     b?: list<A>,
                     * }
                     */
                    class C extends P implements I {
                        /** @use Tr<A> */
                        use Tr;
                    }

                    /** @psalm-import-type Foo from C */
                    class D {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /** @template T */
                    interface I {}

                    /** @template T */
                    trait Tr {}

                    /**
                     * @template T
                     * @mixin T
                     */
                    class P {}

                    /**
                     * The docblock *  keeps   its spacing
                     *
                     * @mixin B
                     * @property B $one
                     * @property-read ?B $two the two
                     * @psalm-property-write list<B> $three
                     * @method B foo(B $a, callable(B): B $b = null)
                     * @method static bar(): B|int
                     * @extends P<B>
                     * @implements I<\Ns\B>
                     * @psalm-type Foo = array{
                     *     A: B, // the key A
                     *     \'A\': \'A\',
                     *     b?: list<B>,
                     * }
                     */
                    class C extends P implements I {
                        /** @use Tr<B> */
                        use Tr;
                    }

                    /** @psalm-import-type Foo from C */
                    class D {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsTheSameWordInDocblocks' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * A class with A in its description, @mixin A
                     *
                     * @template A2
                     * @property int $A the A
                     * @method int A(string $A = \'A\') an A
                     * @see https://example.com/A
                     * @see A/readme.md
                     * @see a thing
                     * @see Other\A
                     * @author A
                     */
                    class C {
                        /**
                         * @template A
                         * @param A $value
                         * @psalm-assert !A $other
                         * @return A
                         */
                        public function m($value, mixed $other) { return $value; }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * A class with A in its description, @mixin A
                     *
                     * @template A2
                     * @property int $A the A
                     * @method int A(string $A = \'A\') an A
                     * @see https://example.com/A
                     * @see A/readme.md
                     * @see a thing
                     * @see Other\A
                     * @author A
                     */
                    class C {
                        /**
                         * @template A
                         * @param A $value
                         * @psalm-assert !A $other
                         * @return A
                         */
                        public function m($value, mixed $other) { return $value; }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameEnum' => [
                'input' => '<?php
                    namespace Ns;

                    enum Suit: string {
                        case Hearts = \'h\';
                        case Spades = \'s\';
                        const Wild = self::Spades;

                        public static function first(): self {
                            return Suit::Hearts;
                        }

                        public function label(): string {
                            return match ($this) {
                                self::Hearts => \'Suit\',
                                Suit::Spades => $this->value,
                            };
                        }
                    }

                    class Card {
                        /** @var list<Suit> */
                        private array $all = [Suit::Hearts];

                        public function __construct(private Suit $suit = Suit::Wild) {}

                        /** @param Suit::Hearts $suit */
                        public function is(Suit $suit): bool {
                            return $this->suit === $suit && Suit::from(\'h\') instanceof Suit;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    enum Color: string {
                        case Hearts = \'h\';
                        case Spades = \'s\';
                        const Wild = self::Spades;

                        public static function first(): self {
                            return Color::Hearts;
                        }

                        public function label(): string {
                            return match ($this) {
                                self::Hearts => \'Suit\',
                                Color::Spades => $this->value,
                            };
                        }
                    }

                    class Card {
                        /** @var list<Color> */
                        private array $all = [Color::Hearts];

                        public function __construct(private Color $suit = Color::Wild) {}

                        /** @param Color::Hearts $suit */
                        public function is(Color $suit): bool {
                            return $this->suit === $suit && Color::from(\'h\') instanceof Color;
                        }
                    }',
                'migrations' => [
                    'Ns\Suit' => 'Ns\Color',
                ],
            ],
            'renameInterfaceAndMoveIt' => [
                'input' => '<?php
                    namespace Ns {
                        interface A {
                            const C = 1;
                            public static function make(): static;
                            public function same(self $a, A $b): self;
                        }
                    }

                    namespace Other {
                        use Ns\A;

                        interface Child extends A, \Countable {}

                        abstract class Foo implements A {
                            public A $a;

                            public function get(?A $a): A|int {
                                return $a instanceof A ? $a : A::C;
                            }
                        }

                        function f(\Ns\A $a): string {
                            return A::class;
                        }
                    }',
                'output' => '<?php
                    namespace Lib\Deep {
                        interface B {
                            const C = 1;
                            public static function make(): static;
                            public function same(self $a, self $b): self;
                        }
                    }

                    namespace Other {
                        use Lib\Deep\B;

                        interface Child extends B, \Countable {}

                        abstract class Foo implements B {
                            public B $a;

                            public function get(?B $a): B|int {
                                return $a instanceof B ? $a : B::C;
                            }
                        }

                        function f(B $a): string {
                            return B::class;
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Lib\Deep\B',
                ],
            ],
            'moveEnumWithTheConstantsAndTheTraitsItUses' => [
                'input' => '<?php
                    namespace Ns {
                        enum Suit: int {
                            use Tr;
                            use Tr2, \Ns\Tr3 {
                                Tr2::foo insteadof Tr3;
                                Tr3::foo as bar;
                            }

                            const Z = D::Q;
                            case A = D::Q;
                            case B = self::Z + 1;
                            case C = \Ns\D::Q + 2;
                        }
                    }

                    namespace Ns {
                        class D { const Q = 1; }
                        trait Tr {}
                        trait Tr2 { public function foo(): void {} }
                        trait Tr3 { public function foo(): void {} }
                    }',
                'output' => '<?php
                    namespace Other {
                        enum Color: int {
                            use \Ns\Tr;
                            use \Ns\Tr2, \Ns\Tr3 {
                                \Ns\Tr2::foo insteadof \Ns\Tr3;
                                \Ns\Tr3::foo as bar;
                            }

                            const Z = \Ns\D::Q;
                            case A = \Ns\D::Q;
                            case B = self::Z + 1;
                            case C = \Ns\D::Q + 2;
                        }
                    }

                    namespace Ns {
                        class D { const Q = 1; }
                        trait Tr {}
                        trait Tr2 { public function foo(): void {} }
                        trait Tr3 { public function foo(): void {} }
                    }',
                'migrations' => [
                    'Ns\Suit' => 'Other\Color',
                ],
            ],
            'renameClassInThePropertiesAndTheConstantsOfATrait' => [
                'input' => '<?php
                    namespace Ns;

                    class Suit { const A = 1; }

                    trait Tr {
                        /** @var Suit|null */
                        public $t = null;
                        public int $u = Suit::A;
                        public ?Suit $v = null;
                        /** @var list<Suit::*> */
                        const X = [Suit::A, self::Y];
                        const Y = 1;
                    }

                    final class User { use Tr; }',
                'output' => '<?php
                    namespace Ns;

                    class Color { const A = 1; }

                    trait Tr {
                        /** @var Color|null */
                        public $t = null;
                        public int $u = Color::A;
                        public ?Color $v = null;
                        /** @var list<Color::*> */
                        const X = [Color::A, self::Y];
                        const Y = 1;
                    }

                    final class User { use Tr; }',
                'migrations' => [
                    'Ns\Suit' => 'Ns\Color',
                ],
            ],
            'renameClassInTheTagsThatAnotherOneHides' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    class C {
                        /**
                         * @var A[]
                         * @psalm-var list<A>
                         */
                        public $all = [];

                        /**
                         * @param A[] $a the A
                         * @param A $b
                         * @param A[] $c
                         * @phpstan-param list<A> $c
                         * @psalm-param list<A> $a
                         * @return A[]
                         * @psalm-return list<A>
                         */
                        public function foo($a, $b, $c) { return $a; }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    class C {
                        /**
                         * @var B[]
                         * @psalm-var list<B>
                         */
                        public $all = [];

                        /**
                         * @param B[] $a the A
                         * @param B $b
                         * @param B[] $c
                         * @phpstan-param list<B> $c
                         * @psalm-param list<B> $a
                         * @return B[]
                         * @psalm-return list<B>
                         */
                        public function foo($a, $b, $c) { return $a; }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassIntoTheNameOfATemplate' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @template B
                     * @mixin A
                     */
                    class C {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @template B
                     * @mixin \Ns\B
                     */
                    class C {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsTheShapeKeyAfterAComment' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @psalm-type Foo = array{
                     *     a: A, // first, it\'s an A
                     *     A: int, // key after a comment
                     *     A?: A,
                     * }
                     */
                    class C {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @psalm-type Foo = array{
                     *     a: B, // first, it\'s an A
                     *     A: int, // key after a comment
                     *     A?: B,
                     * }
                     */
                    class C {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsTheTextAfterAMethodTag' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @method A foo
                     * @author A Person
                     * @property int $z A number, not a class
                     *
                     * A paragraph starting with A
                     *
                     * @extends a class
                     * @method static A gen<T>(T $x, A $y) a gen(A)
                     * @method int bar() a bar (A)
                     * @method baz(A $a): A a baz(A)
                     * @sealed
                     *
                     * A last paragraph
                     */
                    class C {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @method B foo
                     * @author A Person
                     * @property int $z A number, not a class
                     *
                     * A paragraph starting with A
                     *
                     * @extends a class
                     * @method static B gen<T>(T $x, B $y) a gen(A)
                     * @method int bar() a bar (A)
                     * @method baz(B $a): B a baz(A)
                     * @sealed
                     *
                     * A last paragraph
                     */
                    class C {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'moveClassWithTheOneNextToIt' => [
                'input' => '<?php
                    namespace Ns {
                        class Near {}

                        /** @mixin Near */
                        class C {
                            use Far;

                            public function near(): object {
                                return new class {};
                            }
                        }
                    }

                    namespace Ns {
                        trait Far {}
                        function far(Near $_): C { return new C(); }
                    }',
                'output' => '<?php
                    namespace Other {
                        class Near {}

                        /** @mixin Near */
                        class D {
                            use \Ns\Far;

                            public function near(): object {
                                return new class {};
                            }
                        }
                    }

                    namespace Ns {
                        trait Far {}
                        function far(\Other\Near $_): \Other\D { return new \Other\D(); }
                    }',
                'migrations' => [
                    'Ns\C' => 'Other\D',
                    'Ns\Near' => 'Other\Near',
                ],
            ],
            'moveClassWithTheNamesInItsAnonymousClass' => [
                'input' => '<?php
                    namespace Ns {
                        class A {
                            public function make(D $d): object {
                                $bound = (function (): D {
                                    return new D();
                                })->call(new class {});

                                return new class ($d) extends D implements I {
                                    use T;

                                    public ?D $p = null;

                                    /** @param D $x */
                                    public function same(D $d, $x): D {
                                        echo D::class;
                                        $e = new class extends D {};
                                        return new D();
                                    }
                                };
                            }
                        }
                    }

                    namespace Ns {
                        interface I {}
                        trait T {}
                        class D {}
                    }',
                'output' => '<?php
                    namespace Other {
                        class A {
                            public function make(\Ns\D $d): object {
                                $bound = (function (): \Ns\D {
                                    return new \Ns\D();
                                })->call(new class {});

                                return new class ($d) extends \Ns\D implements \Ns\I {
                                    use \Ns\T;

                                    public ?\Ns\D $p = null;

                                    /** @param \Ns\D $x */
                                    public function same(\Ns\D $d, $x): \Ns\D {
                                        echo \Ns\D::class;
                                        $e = new class extends \Ns\D {};
                                        return new \Ns\D();
                                    }
                                };
                            }
                        }
                    }

                    namespace Ns {
                        interface I {}
                        trait T {}
                        class D {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Other\A',
                ],
            ],
            'moveClassKeepsSelfInItsAnonymousClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public function make(): object {
                            return new class {
                                const C = 1;

                                /**
                                 * @param A $a
                                 * @return self
                                 */
                                public function same(A $a): self {
                                    echo self::C . static::class . A::class;
                                    return new self();
                                }
                            };
                        }
                    }',
                'output' => '<?php
                    namespace Other;

                    class B {
                        public function make(): object {
                            return new class {
                                const C = 1;

                                /**
                                 * @param B $a
                                 * @return self
                                 */
                                public function same(B $a): self {
                                    echo self::C . static::class . B::class;
                                    return new self();
                                }
                            };
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Other\B',
                ],
            ],
            'renameClassNextToAFileClosureBoundToAnAnonymousObject' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}
                    class D {}

                    $o = new class {};
                    (function (): D {
                        return new D();
                    })->call($o);',
                'output' => '<?php
                    namespace Ns;

                    class B {}
                    class D {}

                    $o = new class {};
                    (function (): D {
                        return new D();
                    })->call($o);',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsTheWordsWrittenLikeAnImport' => [
                'input' => '<?php
                    namespace Ns {
                        class A {}
                    }

                    namespace App {
                        use Ns\A;
                        use Ns as Lib;

                        /**
                         * @see a thing
                         * @extends a parent
                         * @property A $a
                         * @property Lib\A $b
                         * @property \Ns\A $c
                         * @use lib\a thing
                         */
                        class C {}
                    }

                    namespace ns {
                        /** @mixin A */
                        class D {}
                    }',
                'output' => '<?php
                    namespace Ns {
                        class B {}
                    }

                    namespace App {
                        use Ns\B;
                        use Ns as Lib;

                        /**
                         * @see a thing
                         * @extends a parent
                         * @property B $a
                         * @property B $b
                         * @property \Ns\B $c
                         * @use lib\a thing
                         */
                        class C {}
                    }

                    namespace ns {
                        /** @mixin B */
                        class D {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInTheParamTypeOfAParameterOfAConditionalReturnType' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @param A|null $a
                     * @return ($a is null ? string : A)
                     */
                    function f($a) {
                        return $a === null ? "" : $a;
                    }

                    class C {
                        /**
                         * @param list<A> $list
                         * @param A|null $a
                         * @return ($a is null ? string : list<A>)
                         */
                        public function g(array $list, $a) {
                            return $a === null ? "" : $list;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @param B|null $a
                     * @return ($a is null ? string : B)
                     */
                    function f($a) {
                        return $a === null ? "" : $a;
                    }

                    class C {
                        /**
                         * @param list<B> $list
                         * @param B|null $a
                         * @return ($a is null ? string : list<B>)
                         */
                        public function g(array $list, $a) {
                            return $a === null ? "" : $list;
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInTheTypeOfAParameterWithTheUnderscorePurity' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @param \Closure[_](A): int $f
                     * @param iterable[_]<array-key, A> $list
                     */
                    function f(\Closure $f, iterable $list): void {
                        foreach ($list as $a) {
                            $f($a);
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @param \Closure[_](B):int $f
                     * @param iterable[_]<array-key, B> $list
                     */
                    function f(\Closure $f, iterable $list): void {
                        foreach ($list as $a) {
                            $f($a);
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameEmptyClass' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    class C extends A {
                        /**
                         * @var A
                         */
                        public $one;
                    }

                    /**
                     * @param A $a
                     * @param A::class|C::class $b
                     * @return A
                     */
                    function foo(A $a, string $b) : A {
                        return $a;
                    }

                    /** @var A */
                    $i = new A();

                    if ($i instanceof A) {}',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    class C extends B {
                        /**
                         * @var B
                         */
                        public $one;
                    }

                    /**
                     * @param B $a
                     * @param B::class|C::class $b
                     * @return B
                     */
                    function foo(B $a, string $b) : B {
                        return $a;
                    }

                    /** @var B */
                    $i = new B();

                    if ($i instanceof B) {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameEmptyClassWithSpacesInDocblock' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @param ?A $a
                     * @param string | null $b
                     * @param callable(): A $c
                     * @return A | null
                     */
                    function foo(?A $a, $b, $c) : ?A {
                        return $a;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @param B|null $a
                     * @param string | null $b
                     * @param callable[impure]():B $c
                     * @return B|null
                     */
                    function foo(?B $a, $b, $c) : ?B {
                        return $a;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInNativeUnionAndIntersectionTypes' => [
                'input' => '<?php
                    namespace Ns;

                    interface I {}

                    class A {}

                    function foo(A|int $a, I&A $b, null|(A&I) $c) : A|null {
                        return $a instanceof A ? $a : ($c ?? $b);
                    }',
                'output' => '<?php
                    namespace Ns;

                    interface I {}

                    class B {}

                    function foo(B|int $a, I&B $b, null|(B&I) $c) : B|null {
                        return $a instanceof B ? $a : ($c ?? $b);
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsStaticInNativeTypes' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        public function a(): static|null { return null; }
                        public function b(): ?static { return null; }
                        public function c(): static { return $this; }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        public function a(): static|null { return null; }
                        public function b(): ?static { return null; }
                        public function c(): static { return $this; }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassUsesTheAliasInAClosure' => [
                'input' => '<?php
                    namespace Foo {
                        class A {}
                    }

                    namespace Bar {
                        use Foo\A;

                        $f = function (): A {
                            return new A();
                        };
                    }',
                'output' => '<?php
                    namespace Foo {
                        class B {}
                    }

                    namespace Bar {
                        use Foo\B;

                        $f = function (): B {
                            return new B();
                        };
                    }',
                'migrations' => [
                    'Foo\A' => 'Foo\B',
                ],
            ],
            'renameClassInThrowsOfANamespaceNamedLikeAKeyword' => [
                'input' => '<?php
                    namespace App\Static;

                    class A extends \Exception {}

                    /** @throws \App\Static\A */
                    function foo(): void {
                        throw new A();
                    }',
                'output' => '<?php
                    namespace App\Static;

                    class B extends \Exception {}

                    /** @throws B */
                    function foo(): void {
                        throw new B();
                    }',
                'migrations' => [
                    'App\Static\A' => 'App\Static\B',
                ],
            ],
            'renameClassKeepsSelfStaticAndParentInThrows' => [
                'input' => '<?php
                    namespace Ns;

                    class A extends \Exception {
                        /** @throws self */
                        public function a(): void {
                            throw $this;
                        }

                        /** @throws static */
                        public function b(): void {
                            throw $this;
                        }
                    }

                    class C extends A {
                        /** @throws parent */
                        public function c(): void {
                            throw $this;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B extends \Exception {
                        /** @throws self */
                        public function a(): void {
                            throw $this;
                        }

                        /** @throws static */
                        public function b(): void {
                            throw $this;
                        }
                    }

                    class C extends B {
                        /** @throws parent */
                        public function c(): void {
                            throw $this;
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassKeepsTheTypeAliasInThrows' => [
                'input' => '<?php
                    namespace Ns;

                    class A extends \Exception {}

                    /** @psalm-type Failure = \LogicException|A */
                    class C {
                        /** @throws Failure */
                        public function a(): void {}

                        /** @throws A */
                        public function b(): void {}
                    }

                    class D extends \Exception {
                        /** @throws self|A */
                        public function c(): void {}
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B extends \Exception {}

                    /** @psalm-type Failure = \LogicException|B */
                    class C {
                        /** @throws Failure */
                        public function a(): void {}

                        /** @throws B */
                        public function b(): void {}
                    }

                    class D extends \Exception {
                        /** @throws self|A */
                        public function c(): void {}
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassInDocblockUnionsWithSpacesAroundPipe' => [
                'input' => '<?php
                    namespace Ns;

                    class A {}

                    /**
                     * @param A |null $a the a
                     * @param A  |  null $b
                     * @return A
                     *     |null
                     */
                    function foo($a, $b) {
                        return $a ?? $b;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {}

                    /**
                     * @param B|null $a the a
                     * @param B|null $b
                     * @return B|null
                     */
                    function foo($a, $b) {
                        return $a ?? $b;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassWithInstanceMethod' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /**
                         * @param self $one
                         * @param A $two
                         */
                        public function foo(self $one, A $two) : void {}
                    }

                    function foo(A $a) : A {
                        return $a->foo($a, $a);
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        /**
                         * @param self $one
                         * @param self $two
                         */
                        public function foo(self $one, self $two) : void {}
                    }

                    function foo(B $a) : B {
                        return $a->foo($a, $a);
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassWithStaticMethod' => [
                'input' => '<?php
                    namespace Ns;

                    class AParent {
                        public static function foo(A $one, A $two) {

                        }
                    }

                    class A extends AParent {
                        /**
                         * @param self $one
                         * @param A $two
                         * @return static
                         */
                        public static function foo(self $one, A $two) : void {
                            A::foo($one, $two);
                            self::foo($one, $two);
                            parent::foo($one, $two);
                            static::foo($one, $two);
                            return new static();
                        }
                    }

                    $a = A::class;

                    $a::foo(new A(), new A());

                    function foo() {
                        A::foo(new A(), A::foo());
                    }',
                'output' => '<?php
                    namespace Ns;

                    class AParent {
                        public static function foo(B $one, B $two) {

                        }
                    }

                    class B extends AParent {
                        /**
                         * @param self $one
                         * @param self $two
                         * @return static
                         */
                        public static function foo(self $one, self $two) : void {
                            B::foo($one, $two);
                            self::foo($one, $two);
                            parent::foo($one, $two);
                            static::foo($one, $two);
                            return new static();
                        }
                    }

                    $a = B::class;

                    $a::foo(new B(), new B());

                    function foo() {
                        B::foo(new B(), B::foo());
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassWithUndeclaredStaticMethods' => [
                'input' => '<?php
                    namespace Ns;

                    /** @psalm-no-seal-methods */
                    class A {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }

                        public static function foo(A $a): void {
                            A::bar();
                            self::bar();
                            static::bar();
                            $a::bar();
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    /** @psalm-no-seal-methods */
                    class B {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }

                        public static function foo(self $a): void {
                            B::bar();
                            self::bar();
                            static::bar();
                            $a::bar();
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassWithInstanceProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /**
                         * @var A
                         */
                        public $one;

                        /**
                         * @var self
                         */
                        public $two;
                    }',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        /**
                         * @var self
                         */
                        public $one;

                        /**
                         * @var self
                         */
                        public $two;
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'renameClassWithStaticProperty' => [
                'input' => '<?php
                    namespace Ns;

                    class A {
                        /**
                         * @var string
                         */
                        public static $one = "one";

                        /**
                         * @var array
                         */
                        public static $vars = ["one"];
                    }

                    echo A::$one;
                    A::$one = "two";

                    foreach (A::$vars as $var) {}',
                'output' => '<?php
                    namespace Ns;

                    class B {
                        /**
                         * @var string
                         */
                        public static $one = "one";

                        /**
                         * @var array
                         */
                        public static $vars = ["one"];
                    }

                    echo B::$one;
                    B::$one = "two";

                    foreach (B::$vars as $var) {}',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'moveClassIntoNamespace' => [
                'input' => '<?php
                    use Exception;

                    class A {
                        /** @var ?Exception */
                        public $x;

                        /**
                         * @param ArrayObject<int, A> $a
                         * @throws RunTimeException
                         */
                        public function foo(ArrayObject $a) : Exception {
                            foreach ($a as $b) {
                                $b->bar();
                            }

                            try {
                                // something
                            } catch (InvalidArgumentException $e) {

                            }

                            echo \A::class;
                            echo __CLASS__;
                            echo self::class;

                            ArrayObject::foo();

                            return new Exception("bad");
                        }

                        public function bar() : void {}
                    }',
                'output' => '<?php
                    namespace Foo\Bar\Baz;

                    use Exception;

                    class B {
                        /** @var Exception|null */
                        public $x;

                        /**
                         * @param \ArrayObject<int, self> $a
                         * @throws \RunTimeException
                         */
                        public function foo(\ArrayObject $a) : Exception {
                            foreach ($a as $b) {
                                $b->bar();
                            }

                            try {
                                // something
                            } catch (\InvalidArgumentException $e) {

                            }

                            echo B::class;
                            echo B::class;
                            echo self::class;

                            \ArrayObject::foo();

                            return new Exception("bad");
                        }

                        public function bar() : void {}
                    }',
                'migrations' => [
                    'A' => 'Foo\Bar\Baz\B',
                ],
            ],
            'moveClassDeeperIntoNamespaceAdjustUseWithoutAlias' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        echo Bat::FOO;
                        echo Bat::FAR;

                        /**
                         * @param  Bat $b
                         * @param  Bat::FOO|Bat::FAR $c
                         */
                        function doSomething(Bat $b, int $c) : void {}

                        class A {
                            /** @var ?Bat */
                            public $x = null;
                        }
                    }
                    namespace Bar {
                        class Bat {
                            const FOO = 5;
                            const FAR = 7;
                        }
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh;

                        echo Bahh::FOO;
                        echo Bahh::FAR;

                        /**
                         * @param  Bahh $b
                         * @param  Bahh::FAR|Bahh::FOO $c
                         */
                        function doSomething(Bahh $b, int $c) : void {}

                        class A {
                            /** @var Bahh|null */
                            public $x = null;
                        }
                    }
                    namespace Bar\Baz {
                        class Bahh {
                            const FOO = 5;
                            const FAR = 7;
                        }
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'moveClassesIntoNamespace' => [
                'input' => '<?php
                    namespace Foo {
                        class A {
                            /** @var ?B */
                            public $x = null;
                            /** @var ?A */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;
                        }
                    }

                    namespace Foo {
                        class B {
                            /** @var ?A */
                            public $x = null;
                            /** @var ?B */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;
                        }
                    }

                    namespace Bar {
                        use Foo\A;
                        use Foo\B;

                        class C {
                            /** @var ?A */
                            public $x = null;
                            /** @var ?B */
                            public $y = null;
                            /** @var A|B|null */
                            public $z = null;
                        }
                    }',
                'output' => '<?php
                    namespace Bar\Baz {
                        class A {
                            /** @var B|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var B|\Foo\C|null|self */
                            public $z = null;
                        }
                    }

                    namespace Bar\Baz {
                        class B {
                            /** @var A|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var A|\Foo\C|null|self */
                            public $z = null;
                        }
                    }

                    namespace Bar {
                        use Bar\Baz\A;
                        use Bar\Baz\B;

                        class C {
                            /** @var A|null */
                            public $x = null;
                            /** @var B|null */
                            public $y = null;
                            /** @var A|B|null */
                            public $z = null;
                        }
                    }',
                'migrations' => [
                    'Foo\A' => 'Bar\Baz\A',
                    'Foo\B' => 'Bar\Baz\B',
                ],
            ],
            'moveClassesIntoNamespaceWithoutAlias' => [
                'input' => '<?php
                    namespace Foo {
                        class A {
                            /** @var ?B */
                            public $x = null;
                            /** @var ?A */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;

                            public static $vars = [1, 2, 3];
                        }
                    }

                    namespace Foo {
                        class B {
                            /** @var ?A */
                            public $x = null;
                            /** @var ?B */
                            public $y = null;
                            /** @var A|B|C|null */
                            public $z = null;
                        }

                        foreach (A::$vars[$foo] as $var) {}
                    }

                    namespace Bar {
                        class C {
                            /** @var ?\Foo\A */
                            public $x = null;
                            /** @var ?\Foo\B */
                            public $y = null;
                            /** @var \Foo\A|\Foo\B|null */
                            public $z = null;
                        }

                        foreach (\Foo\A::$vars as $var) {}
                    }',
                'output' => '<?php
                    namespace Bar\Baz {
                        class A {
                            /** @var B|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var B|\Foo\C|null|self */
                            public $z = null;

                            public static $vars = [1, 2, 3];
                        }
                    }

                    namespace Bar\Baz {
                        class B {
                            /** @var A|null */
                            public $x = null;
                            /** @var null|self */
                            public $y = null;
                            /** @var A|\Foo\C|null|self */
                            public $z = null;
                        }

                        foreach (\Bar\Baz\A::$vars[$foo] as $var) {}
                    }

                    namespace Bar {
                        class C {
                            /** @var Baz\A|null */
                            public $x = null;
                            /** @var Baz\B|null */
                            public $y = null;
                            /** @var Baz\A|Baz\B|null */
                            public $z = null;
                        }

                        foreach (Baz\A::$vars as $var) {}
                    }',
                'migrations' => [
                    'Foo\A' => 'Bar\Baz\A',
                    'Foo\B' => 'Bar\Baz\B',
                ],
            ],
            'moveClassDeeperIntoNamespaceAdjustUseWithAlias' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat as Kappa;

                        echo Kappa::FOO;
                        echo Kappa::FAR;

                        /**
                         * @param  Kappa $b
                         * @param  Kappa::FOO|Kappa::FAR $c
                         */
                        function doSomething(Kappa $b, int $c) : void {}

                        class A {
                            /** @var ?Kappa */
                            public $x = null;
                        }
                    }
                    namespace Bar {
                        class Bat {
                            const FOO = 5;
                            const FAR = 7;
                        }
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Kappa;

                        echo Kappa::FOO;
                        echo Kappa::FAR;

                        /**
                         * @param  Kappa $b
                         * @param  Kappa::FAR|Kappa::FOO $c
                         */
                        function doSomething(Kappa $b, int $c) : void {}

                        class A {
                            /** @var Kappa|null */
                            public $x = null;
                        }
                    }
                    namespace Bar\Baz {
                        class Bahh {
                            const FOO = 5;
                            const FAR = 7;
                        }
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameClassImportedWithItsOwnNameAsAlias' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat as Bat;
                        use Bar\Cat as CAT;

                        /** @param list<Bat|CAT> $all */
                        function doSomething(Bat $b, CAT $c, array $all) : void {}
                    }
                    namespace Bar {
                        class Bat {}
                        class Cat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;
                        use Bar\Baz\Cahh as CAT;

                        /** @param list<Bat|CAT> $all */
                        function doSomething(Bat $b, CAT $c, array $all) : void {}
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                        class Cahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                    'Bar\Cat' => 'Bar\Baz\Cahh',
                ],
            ],
            'renameImportedClassWhoseNewNameIsImported' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;
                        use Other\Bahh;

                        /** @param Bat $c */
                        function doSomething(Bat $b, $c, Bahh $d): void {}

                        new Bat();
                        new Bahh();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;
                        use Other\Bahh;

                        /** @param Bat $c */
                        function doSomething(Bat $b, $c, Bahh $d): void {}

                        new Bat();
                        new Bahh();
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseNewNameIsAClassOfTheNamespace' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        class BAHH {}

                        new Bat();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;

                        class BAHH {}

                        new Bat();
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseNewNameIsANamespace' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new Bat();
                        new Bahh\Thing();
                    }
                    namespace Foo\Bahh {
                        class Thing {}
                    }
                    namespace Bar {
                        class Bat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;

                        new Bat();
                        new Bahh\Thing();
                    }
                    namespace Foo\Bahh {
                        class Thing {}
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseNewNameIsInADocblock' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        /** @param Bahh $c */
                        function doSomething(Bat $b, $c): void {}
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;

                        /** @param Bahh $c */
                        function doSomething(Bat $b, $c): void {}
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseNewNameIsOnlyAFunctionOrAWordOfADocblock' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        /** Makes a bahh, see Bat::Bahh */
                        function bahh(Bat $b): void {}

                        bahh(new Bat());
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh;

                        /** Makes a bahh, see Bat::Bahh */
                        function bahh(Bahh $b): void {}

                        bahh(new Bahh());
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseNameIsAPrefix' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new Bat();
                        new Bat\Sub();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new \Bar\Baz\Bahh();
                        new Bat\Sub();
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameImportedClassWhoseAliasIsAPrefixOfAConstant' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat as Kappa;

                        new Kappa();
                        echo Kappa\SIZE;
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Bat as Kappa;

                        new \Bar\Baz\Bahh();
                        echo Kappa\SIZE;
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                        const SIZE = 1;
                    }
                    namespace Other {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'renameTwoImportedClassesToTheSameShortName' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;
                        use Bar\Cat;

                        new Bat();
                        new Cat();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar {
                        class Cat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use One\Bahh;
                        use Two\Bahh as Cat;

                        new Bahh();
                        new Cat();
                    }
                    namespace One {
                        class Bahh {}
                    }
                    namespace Two {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'One\Bahh',
                    'Bar\Cat' => 'Two\Bahh',
                ],
            ],
            'renameImportedClassAndAClassOfTheNamespaceToTheSameShortName' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new Bat();
                        new Dog();
                    }
                    namespace Foo {
                        class Dog {}
                    }
                    namespace Bar {
                        class Bat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh;

                        new Bahh();
                        new \Foo\Bahh();
                    }
                    namespace Foo {
                        class Bahh {}
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                    'Foo\Dog' => 'Foo\Bahh',
                ],
            ],
            'renameImportedClassAndTheClassDeclaredNextToItToTheSameShortName' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        class Cat {}

                        new Bat();
                    }
                    namespace Bar {
                        class Bat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bahh as Bat;

                        class Bahh {}

                        new Bat();
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                    'Foo\Cat' => 'Foo\Bahh',
                ],
            ],
            'moveImportedClassAndRenameAClassUnderIt' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new Bat();
                        new Bat\Sub();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use New\Bat;

                        new Bat();
                        new \Bar\Bat\Other();
                    }
                    namespace New {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Other {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'New\Bat',
                    'Bar\Bat\Sub' => 'Bar\Bat\Other',
                ],
            ],
            'renameImportedClassWhoseNewNameInADocblockIsNotAscii' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        /** @param Bähh $c */
                        function doSomething(Bat $b, $c): void {}
                    }
                    namespace Bar {
                        class Bat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Baz\Bähh as Bat;

                        /** @param Bähh $c */
                        function doSomething(Bat $b, $c): void {}
                    }
                    namespace Bar\Baz {
                        class Bähh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bähh',
                ],
            ],
            'moveImportedClassWhoseAliasIsAPrefixAndTheTypeOfAProperty' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        class A {
                            public Bat $a;
                            public ?Bat $b = null;
                            /** @var Bat|null */
                            public ?Bat $c = null;

                            public function __construct(public Bat|int $d) {
                                new Bat\Sub();
                            }
                        }
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        class A {
                            public \Target\Bat $a;
                            public ?\Target\Bat $b = null;
                            /** @var \Target\Bat|null */
                            public ?\Target\Bat $c = null;

                            public function __construct(public \Target\Bat|int $d) {
                                new Bat\Sub();
                            }
                        }
                    }
                    namespace Target {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Target\Bat',
                ],
            ],
            'moveImportedClassWhoseAliasIsAPrefixAndTheTypeOfAConstantOrOfAPropertyOfATrait' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        interface I {
                            const Bat|null C = null;
                            public Bat $i { get; }
                        }
                        trait T {
                            const ?Bat D = null;
                            public Bat $t;
                        }
                        class A {
                            use T;
                            const ?Bat E = null;
                        }
                        new Bat\Sub();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        interface I {
                            const \Target\Bat|null C = null;
                            public \Target\Bat $i { get; }
                        }
                        trait T {
                            const ?\Target\Bat D = null;
                            public \Target\Bat $t;
                        }
                        class A {
                            use T;
                            const ?\Target\Bat E = null;
                        }
                        new Bat\Sub();
                    }
                    namespace Target {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Target\Bat',
                ],
            ],
            'renameTheClassesUsingATraitAndTheirParentsAndTheTypeOfItsProperty' => [
                'input' => '<?php
                    namespace Foo {
                        trait T {
                            public ?self $a = null;
                            public ?parent $b = null;
                            public ?Near $c = null;

                            public function doSomething(?self $a, ?parent $b, ?Near $c): void {}
                        }
                        class Near {}
                        class P {}
                        class A extends P {
                            use T;
                        }
                        class B extends Near {
                            use T;
                        }
                    }',
                'output' => '<?php
                    namespace Foo {
                        trait T {
                            public ?self $a = null;
                            public ?parent $b = null;
                            public ?Far $c = null;

                            public function doSomething(?self $a, ?parent $b, ?Far $c): void {}
                        }
                        class Far {}
                        class Q {}
                        class C extends Q {
                            use T;
                        }
                        class B extends Far {
                            use T;
                        }
                    }',
                'migrations' => [
                    'Foo\Near' => 'Foo\Far',
                    'Foo\P' => 'Foo\Q',
                    'Foo\A' => 'Foo\C',
                ],
            ],
            'renameTheClassInAnUnanalysedTraitMethod' => [
                'input' => '<?php
                    namespace Ns {
                        class A {
                            public const C = 1;
                            public static function make(): A { return new A(); }
                        }
                        trait Used {
                            public function g(?A $a): A { return $a ?? new A(); }
                        }
                        class Consumer {
                            use Used;
                            public function g(?A $a): A { return $a ?? new A(); }
                        }
                        trait Unused {
                            public ?A $x = null;

                            /**
                             * @template T of A
                             * @template U as A = A
                             * @param T $a
                             * @return T
                             */
                            public function f(A $a): A {
                                function helper(A $a): A { return $a; }
                                if ($a instanceof A) {
                                    $b = new A();
                                }
                                $c = A::make();
                                $d = A::C;
                                return $a;
                            }
                        }
                    }',
                'output' => '<?php
                    namespace Ns {
                        class B {
                            public const C = 1;
                            public static function make(): self { return new B(); }
                        }
                        trait Used {
                            public function g(?B $a): B { return $a ?? new B(); }
                        }
                        class Consumer {
                            use Used;
                            public function g(?B $a): B { return $a ?? new B(); }
                        }
                        trait Unused {
                            public ?B $x = null;

                            /**
                             * @template T of B
                             * @template U as B = B
                             * @param T $a
                             * @return T
                             */
                            public function f(B $a): B {
                                function helper(B $a): B { return $a; }
                                if ($a instanceof B) {
                                    $b = new B();
                                }
                                $c = B::make();
                                $d = B::C;
                                return $a;
                            }
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                ],
            ],
            'moveImportedClassWithTheClassesUnderIt' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\Bat;

                        new Bat();
                        new Bat\Sub();
                    }
                    namespace Bar {
                        class Bat {}
                    }
                    namespace Bar\Bat {
                        class Sub {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use New\Bat;

                        new Bat();
                        new Bat\Sub();
                    }
                    namespace New {
                        class Bat {}
                    }
                    namespace New\Bat {
                        class Sub {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'New\Bat',
                    'Bar\Bat\Sub' => 'New\Bat\Sub',
                ],
            ],
            'moveClassDeeperIntoNamespaceDontAdjustGroupUse' => [
                'input' => '<?php
                    namespace Foo {
                        use Bar\{Bat};

                        /**
                         * @param  Bat $b
                         */
                        function doSomething(Bat $b) : void {}
                    }
                    namespace Bar {
                        class Bat {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        use Bar\{Bat};

                        /**
                         * @param  \Bar\Baz\Bahh $b
                         */
                        function doSomething(\Bar\Baz\Bahh $b) : void {}
                    }
                    namespace Bar\Baz {
                        class Bahh {}
                    }',
                'migrations' => [
                    'Bar\Bat' => 'Bar\Baz\Bahh',
                ],
            ],
            'moveClassBewareOfPropertyNotSetInConstructorCheck' => [
                'input' => '<?php
                    namespace Foo {
                        class Base
                        {
                            protected $property1;

                            public function __construct()
                            {
                                $this->property1 = "";
                            }
                        }
                    }
                    namespace Foo {
                        class Hello extends Base {}
                    }',
                'output' => '<?php
                    namespace Foo {
                        class Base
                        {
                            protected $property1;

                            public function __construct()
                            {
                                $this->property1 = "";
                            }
                        }
                    }
                    namespace Foo\Bar {
                        class Hello extends \Foo\Base {}
                    }',
                'migrations' => [
                    'Foo\Hello' => 'Foo\Bar\Hello',
                ],
            ],
            'renamesAllStaticPropReferences' => [
                'input' => '<?php
                    namespace Foo;

                    class Bar {
                        public static $props = [1, 2, 3];
                    }
                    echo Bar::$props[1];
                    echo Bar::$props[2];
                ',
                'output' => '<?php
                    namespace Zoo;

                    class Baz {
                        public static $props = [1, 2, 3];
                    }
                    echo \Zoo\Baz::$props[1];
                    echo \Zoo\Baz::$props[2];
                ',
                'migrations' => [
                    'Foo\Bar' => 'Zoo\Baz',
                ],
            ],
            'renameClassKeepsSelfStaticAndParentPropertyFetches' => [
                'input' => '<?php
                    namespace Ns;

                    class P {
                        /** @var ?int */
                        public static $bar;
                    }

                    class A extends P {
                        /** @var ?int */
                        public static $foo;

                        public static function baz(): void {
                            self::$foo = 1;
                            static::$foo = 2;
                            parent::$bar = 3;
                            echo self::$foo;
                            echo static::$foo;
                            echo parent::$bar;
                        }
                    }',
                'output' => '<?php
                    namespace Ns;

                    class Q {
                        /** @var int|null */
                        public static $bar;
                    }

                    class B extends Q {
                        /** @var int|null */
                        public static $foo;

                        public static function baz(): void {
                            self::$foo = 1;
                            static::$foo = 2;
                            parent::$bar = 3;
                            echo self::$foo;
                            echo static::$foo;
                            echo parent::$bar;
                        }
                    }',
                'migrations' => [
                    'Ns\A' => 'Ns\B',
                    'Ns\P' => 'Ns\Q',
                ],
            ],
        ];
    }
}

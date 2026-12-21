<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_map;
use function getcwd;

use const DIRECTORY_SEPARATOR;

final class TypeAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testTypeAliasOfAParentConstructorAnalysedForAChildInAnotherFile(): void
    {
        $this->expectNotToPerformAssertions();

        $parent_path = self::$src_dir_path . 'Shape.php';
        $child_path = self::$src_dir_path . 'Square.php';

        $this->addFile(
            $parent_path,
            '<?php
                namespace Geometry;

                /**
                 * @psalm-type Size = array{width: int, height: int}
                 */
                class Shape {
                    protected int $sides;

                    public function __construct() {
                        $this->sides = 4;

                        /** @var Size $size */
                        $size = array_replace(["width" => 1], ["height" => 1]);
                        $this->draw($size);

                        /** @var list<Size> $sizes */
                        $sizes = [array_replace(["width" => 1], ["height" => 1])];

                        /** @var Size $s */
                        foreach ($sizes as $s) {
                            $this->draw($s);
                        }
                    }

                    /** @param Size $size */
                    public function draw(array $size): void {
                        echo $size["width"];
                    }
                }',
        );

        $this->addFile(
            $child_path,
            '<?php
                namespace Geometry;

                final class Square extends Shape {}',
        );

        $this->project_analyzer->getCodebase()->addFilesToAnalyze([$parent_path => $parent_path]);

        $this->analyzeFile($child_path, new Context());
    }

    public function testNullableReturnOfATypeAliasOfAClassScannedLaterContainsNull(): void
    {
        // files are scanned in the order of their paths
        $stage_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'Stage.php';
        $builder_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . 'ZBuilder.php';

        $this->addFile(
            $stage_path,
            '<?php
                namespace Lib;

                /** @psalm-import-type StageExpression from Builder */
                abstract class Stage
                {
                    /** @return StageExpression */
                    abstract public function getExpression(): ?array;
                }

                /** @var Stage $stage */
                $x = $stage->getExpression();',
        );

        $this->addFile(
            $builder_path,
            '<?php
                namespace Lib;

                /** @psalm-type StageExpression = array<string, mixed> */
                final class Builder {}',
        );

        // known to exist, as through an autoloader, but scanned after the class that imports the alias
        $this->project_analyzer->getCodebase()->classlikes->addFullyQualifiedClassName('Lib\Builder', $builder_path);

        $context = new Context();

        $this->analyzeFile($stage_path, $context);

        $this->assertSame('array<string, mixed>|null', $context->vars_in_scope['$x']->getId());
    }

    public function testTypeAliasImportedFromReservedNamesIsReported(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;

        $path = self::$src_dir_path . 'Product.php';

        $this->addFile(
            $path,
            '<?php
                namespace Shop;

                /** @psalm-import-type Price from string */
                final class Product {}

                /** @psalm-import-type Quantity from \int */
                final class Order {}',
        );

        $this->analyzeFile($path, new Context());

        $this->assertSame(
            ['ReservedWord: string is a reserved word', 'ReservedWord: int is a reserved word'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($path),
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
            'typeImportInADocblockSeparateFromTheClassDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */
                    final class Other {}

                    /**
                     * @psalm-import-type X from Other
                     * @psalm-type Y = array{key: X}
                     */

                    /**
                     * Class doc
                     */
                    final class A {
                        /** @return Y */
                        public function y(): array {
                            return ["key" => ["a" => 1]];
                        }

                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    $y = (new A())->y();
                    $x = (new A())->x();',
                'assertions' => [
                    '$y===' => 'array{key: array{a: int}}',
                    '$x===' => 'array{a: int}',
                ],
            ],
            'phpstanTypeImportInADocblockSeparateFromTheClassDocblock' => [
                'code' => '<?php
                    /**
                     * @psalm-type Original = array{a: int}
                     */
                    final class Other {}

                    /**
                     * @phpstan-import-type Original from Other as X
                     */

                    /**
                     * Class doc
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    $x = (new A())->x();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                ],
            ],
            'importedTypeAliasIntersectedWithStaticIsNotStaticElsewhere' => [
                'code' => '<?php
                    class Foo {}

                    /** @psalm-type Alias = Foo */
                    class Types {}

                    /** @psalm-import-type Alias from Types */
                    class Bar extends Foo {
                        /**
                         * @param Alias&static $static
                         * @param Alias $foo
                         */
                        public function f($static, $foo): void {
                            /** @psalm-check-type-exact $static = Bar&static */;
                            /** @psalm-check-type-exact $foo = Foo */;
                        }
                    }',
            ],
            'typeImportOfAnAliasDeclaredInADocblockBeforeAnotherOne' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */

                    /**
                     * @psalm-type Y = array{b: string}
                     */
                    final class Other {}

                    /**
                     * @psalm-import-type X from Other
                     * @psalm-import-type Y from Other
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }

                        /** @return Y */
                        public function y(): array {
                            return ["b" => "1"];
                        }
                    }

                    $x = (new A())->x();
                    $y = (new A())->y();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                    '$y===' => 'array{b: string}',
                ],
            ],
            'importOfAnAliasDeclaredTwiceIsTheOneTheClassUses' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{a: int}
                     */

                    /**
                     * @psalm-type X = array{b: string}
                     */
                    final class Other {
                        /** @return X */
                        public function x(): array {
                            return ["a" => 1];
                        }
                    }

                    /**
                     * @psalm-import-type X from Other
                     */
                    final class A {
                        /** @return X */
                        public function x(): array {
                            return (new Other())->x();
                        }
                    }

                    $x = (new A())->x();',
                'assertions' => [
                    '$x===' => 'array{a: int}',
                ],
            ],
            'importedTypeAliasInAnIntersectionOfAnotherAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{x: int}
                     */
                    class A {}

                    /**
                     * @psalm-import-type X from A
                     * @psalm-type Y = array{y: int}
                     * @psalm-type Q = X&Y
                     */
                    class B {
                        /** @return Q */
                        public function get(): array {
                            return ["x" => 1, "y" => 2];
                        }
                    }

                    $q = (new B())->get();',
                'assertions' => [
                    '$q===' => 'array{x: int, y: int}',
                ],
            ],
            'typeImportRenamedWithAs' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-type Phone = array{phone: string}
                         */
                        final class Phone {}
                    }

                    namespace B {
                        use A\Phone;

                        /**
                         * @psalm-import-type Phone from Phone as PhoneType
                         */
                        final class User {
                            /** @param PhoneType $arg */
                            public function foo(array $arg): string {
                                return $arg["phone"];
                            }
                        }
                    }',
            ],
            'typeAliasOfAClassWithATemplateNamedLikeAShapeKey' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{T: int, U?: string}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape = ["T" => 1];
                    }',
            ],
            'typeAliasOfAClassWithATemplateThatDoesNotUseIt' => [
                'code' => '<?php
                    namespace Some\\Ns;

                    /**
                     * @template T of object
                     * @psalm-type Items=list<int>
                     */
                    final class Box {
                        /**
                         * @var Items
                         */
                        public array $items = [];

                        /**
                         * @return T|null
                         */
                        public function first(): ?object {
                            return null;
                        }
                    }',
            ],
            'typeAliasOfAClassWithATemplateNamedLikeTheOneOfAClassStringMap' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Maps = list<class-string-map<T as Exception, T>>
                     */
                    final class Registry {
                        /**
                         * @var Maps
                         */
                        public array $maps = [];
                    }

                    $maps = (new Registry())->maps;',
                'assertions' => [
                    '$maps===' => 'list<class-string-map<T as Exception, T:class-string-map as Exception>>',
                ],
            ],
            'atInArrayKey' => [
                'code' => '<?php

                /**
                 * @param list<array{"@a": "test"}> $v
                 */
                function a(array $v): void {}',
            ],
            'typeAliasBeforeClass' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type CoolType = A|B|null
                     */

                    class A {}
                    class B {}

                    /** @return CoolType */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasBeforeFunction' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type A_OR_B = A|B
                     * @psalm-type CoolType = A_OR_B|null
                     * @return CoolType
                     */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    class A {}
                    class B {}

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasInSeparateBlockBeforeFunction' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type CoolType = A|B|null
                     */
                    /**
                     * @return CoolType
                     */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    class A {}
                    class B {}

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'almostFreeStandingTypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type CoolType = A|B|null
                     */

                    // this breaks up the line

                    class A {}
                    class B {}

                    /** @return CoolType */
                    function foo() {
                        if (rand(0, 1)) {
                            return new A();
                        }

                        if (rand(0, 1)) {
                            return new B();
                        }

                        return null;
                    }

                    /** @param CoolType $a **/
                    function bar ($a) : void { }

                    bar(foo());',
            ],
            'typeAliasInTheTypeArgumentsOfAPurity' => [
                'code' => '<?php
                    /** @psalm-type KeyAndValue = int */
                    final class AliasOwner {
                        /** @return iterable[impure]<KeyAndValue, KeyAndValue> */
                        public static function items(): iterable {
                            return [];
                        }
                    }

                    $items = AliasOwner::items();',
                'assertions' => [
                    '$items===' => 'iterable<int, int>',
                ],
            ],
            'typeAliasUsedTwice' => [
                'code' => '<?php
                    namespace Baz;

                    /** @psalm-type TA = array<int, string> */

                    class Bar {
                        public function foo() : void {
                            $bar =
                                /** @return TA */
                                function() {
                                    return ["hello"];
                            };

                            /** @var array<int, TA> */
                            $bat = [$bar(), $bar()];

                            foreach ($bat as $b) {
                                echo $b[0];
                            }
                        }
                    }

                    /**
                      * @psalm-type _A=array{elt:int}
                      * @param _A $p
                      * @return _A
                      */
                    function f($p) {
                        /** @var _A */
                        $r = $p;
                        return $r;
                    }',
            ],
            'classTypeAliasSimple' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /** @psalm-type NameType = array{name: string} */
                    class Name {
                        /** @psalm-return NameType */
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as PhoneType2
                     * @psalm-import-type NameType from Name as NameType2
                     *
                     * @psalm-type UserType = PhoneType2&NameType2
                     */
                    class User {
                        /** @psalm-return UserType */
                        function toArray(): array {
                            return array_merge(
                                (new Name)->toArray(),
                                (new Phone)->toArray()
                            );
                        }
                    }',
            ],
            'classTypeAliasImportWithAlias' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as TPhone
                     */
                    class User {
                        /** @psalm-return TPhone */
                        function toArray(): array {
                            return array_merge([], (new Phone)->toArray());
                        }
                    }',
            ],
            'classTypeAliasDirectUsage' => [
                'code' => '<?php
                    namespace Bar;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {
                        /** @psalm-return PhoneType */
                        function toArray(): array {
                            return array_merge([], (new Phone)->toArray());
                        }
                    }',
            ],
            'classTypeAliasFromExternalNamespace' => [
                'code' => '<?php
                namespace Foo {
                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }
                }

                namespace Bar {
                    /**
                     * @psalm-import-type PhoneType from \Foo\Phone
                     */
                    class User {
                        /** @psalm-return PhoneType */
                        function toArray(): array {
                            return (new \Foo\Phone)->toArray();
                        }
                    }
                }',
            ],
            'importTypeForParam' => [
                'code' => '<?php
                    namespace Bar;

                    /**
                     * @psalm-type Type = self::NULL|self::BOOL|self::INT|self::STRING
                     */
                    interface I
                    {
                        public const NULL = 0;
                        public const BOOL = 1;
                        public const INT = 2;
                        public const STRING = 3;

                        /**
                         * @psalm-param Type $type
                         */
                        public function a(int $type): void;
                    }

                    /**
                     * @psalm-import-type Type from I as Type2
                     */
                    abstract class C implements I
                    {
                        public function a(int $type): void
                        {
                            $this->b($type);
                        }

                        /**
                         * @psalm-param Type2 $type
                         */
                        private function b(int $type): void
                        {
                        }
                    }',
            ],
            'usedInVarForForeach' => [
                'code' => '<?php
                /** @psalm-type _B=array{p1:string} */
                function e(array $a): void
                {
                    /** @var _B $elt */
                    foreach ($a as $elt) {
                        echo $elt["p1"];
                    }
                }',
            ],
            'objectWithPropertiesAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type FooStruct=string
                     */
                    class A {}

                    /**
                     * @psalm-import-type FooStruct from A as F2
                     */
                    class B {
                        /**
                         * @param object{foo: F2} $a
                         * @return object{foo: string}
                         */
                        public function bar($a) {
                            return $a;
                        }
                    }',
            ],
            'sameDocBlockTypeAliasAsTypeParameterForInterface' => [
                'code' => '<?php
                    /** @template T */
                    interface A {
                        /** @return T */
                        public function output();
                    }

                    /**
                     * @psalm-type Foo=string
                     * @implements A<Foo>
                     */
                    class C implements A {
                        public function output() {
                            return "hello";
                        }
                    }

                    $instance = new C();
                    $output = $instance->output();',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'sameDocBlockTypeAliasAsTypeParameterForExtendedRegularClass' => [
                'code' => '<?php
                    /** @template T */
                    class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     * @extends A<Foo>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'sameDocBlockTypeAliasAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     * @extends A<Foo>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeAliasAsTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    interface A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @implements A<Foo>
                     */
                    class C implements A {}',
            ],
            'importedTypeAliasAsConstrainedTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T of string */
                    interface A {}

                    /**
                     * @psalm-type Foo = "foo"
                     */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @implements A<Foo>
                     */
                    class C implements A {}
                ',
            ],
            'classesImportingTypeAliasesFromEachOtherWithoutACycle' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Leaf from B
                     * @psalm-type Root = array{first: Leaf, second: Leaf}
                     */
                    final class A {}

                    /**
                     * @psalm-import-type Root from A
                     * @psalm-type Leaf = array{id: int}
                     * @psalm-type Tree = array{root: Root, leaf: Leaf}
                     */
                    final class B {
                        /** @param Tree $tree */
                        public function getId(array $tree): int {
                            return $tree["root"]["first"]["id"] + $tree["root"]["second"]["id"];
                        }
                    }',
            ],
            'importedTypeAliasAsDefaultOfATemplateOfTheClassItNames' => [
                'code' => '<?php
                    /** @psalm-type IntNode = Node<int> */
                    final class Types {}

                    /**
                     * @psalm-import-type IntNode from Types
                     * @template T
                     * @template TNext of Node = IntNode
                     */
                    final class Node {
                        /** @var TNext|null */
                        public ?Node $next = null;

                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }

                    /** @psalm-import-type IntNode from Types */
                    final class Reader {
                        /** @return IntNode */
                        public function read(): Node {
                            return new Node(1);
                        }
                    }

                    $node = (new Reader())->read();',
                'assertions' => [
                    '$node===' => 'Node<int, Node<int>>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'importedTypeAliasAsBoundOfAUsedOrExtendedTemplate' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Conf from Mapper
                     * @template T of Conf
                     */
                    trait ConfTrait {
                        /** @param T $conf */
                        public function setConfig(array $conf): void {}
                    }

                    /**
                     * @psalm-type Conf = array<string, array{a: int, b: string}>
                     */
                    final class Mapper {
                        /** @use ConfTrait<Conf> */
                        use ConfTrait;
                    }

                    /**
                     * @psalm-import-type Conf from Mapper
                     * @template T of Conf
                     */
                    abstract class ConfHolder {}

                    /** @extends ConfHolder<array<string, array{a: int, b: string}>> */
                    final class MapperConfHolder extends ConfHolder {}',
            ],
            'importedTypeAliasAsTypeParameterForExtendedClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @extends A<Foo>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    abstract class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @extends A<Foo>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForImplementation' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    interface A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @implements A<NewName>
                     */
                    class C implements A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForExtendedClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @extends A<NewName>
                     */
                    class C extends A {}',
            ],
            'importedTypeAliasRenamedAsTypeParameterForExtendedAbstractClass' => [
                'code' => '<?php
                    namespace Bar;

                    /** @template T */
                    abstract class A {}

                    /** @psalm-type Foo=string */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B as NewName
                     * @extends A<NewName>
                     */
                    class C extends A {}',
            ],
            'importedTypeInsideLocalTypeAliasUsedAsTypeParameter' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @psalm-type Foo=string
                     */
                    class B {}

                    /**
                     * @psalm-import-type Foo from B
                     * @psalm-type Baz=Foo
                     *
                     * @extends A<Baz>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeWithPhpstanAnnotation' => [
                'code' => '<?php
                    /** @template T */
                    abstract class A {
                        /** @var T */
                        public $value;

                        /** @param T $value */
                        public function __construct($value) {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @phpstan-type Foo=string
                     */
                    class B {}

                    /**
                     * @phpstan-import-type Foo from B
                     * @phpstan-type Baz=Foo
                     *
                     * @extends A<Baz>
                     */
                    class C extends A {}

                    $instance = new C("hello");
                    $output = $instance->value;',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeUsedInAssertion' => [
                'code' => '<?php
                    /** @psalm-type Foo = string */
                    class A {}

                    /**
                     * @psalm-immutable
                     * @psalm-import-type Foo from A as FooAlias
                     */
                    class B {
                        /**
                         * @param mixed $input
                         * @psalm-return FooAlias
                         */
                        public function convertToFoo($input) {
                            $this->assertFoo($input);
                            return $input;
                        }

                        /**
                         * @param mixed $value
                         * @psalm-assert FooAlias $value
                         */
                        private function assertFoo($value): void {
                            if(!is_string($value)) {
                                throw new \InvalidArgumentException();
                            }
                        }
                    }

                    $instance = new B();
                    $output = $instance->convertToFoo("hallo");
                ',
                'assertions' => [
                    '$output' => 'string',
                ],
            ],
            'importedTypeUsedInOtherType' => [
                'code' => '<?php
                    /** @psalm-type OpeningTypes=self::TYPE_A|self::TYPE_B */
                    class Foo {
                        public const TYPE_A = 1;
                        public const TYPE_B = 2;
                    }

                    /**
                     * @psalm-import-type OpeningTypes from Foo
                     * @psalm-type OpeningTypeAssignment=list<OpeningTypes>
                     */
                    class Main {
                        /** @return OpeningTypeAssignment */
                        public function doStuff(): array {
                            return [];
                        }
                    }

                    $instance = new Main();
                    $output = $instance->doStuff();
                ',
                'assertions' => [
                    '$output===' => 'list<1|2>',
                ],
            ],
            'offsetAccessOfATypeAlias' => [
                'code' => '<?php
                    /**
                     * @psalm-type Shape = array{a: string}
                     * @psalm-type ConstantArray = array{a: int, b: string}
                     */
                    final class Constants {
                        public const A = "a";
                        public const B = "b";

                        /**
                         * @param Shape["a"] $x
                         * @return Shape["a"]
                         */
                        public static function shape($x) {
                            return $x;
                        }

                        /**
                         * @template T of self::*
                         * @param T $name
                         * @return ConstantArray[T]
                         */
                        public static function get(string $name) {
                            return $name === "a" ? 1 : $name;
                        }
                    }

                    /** @psalm-import-type ConstantArray from Constants */
                    final class Importer {
                        /**
                         * @template T of Constants::*
                         * @param T $name
                         * @return ConstantArray[T]
                         */
                        public function get(string $name) {
                            return Constants::get($name);
                        }

                        /** @return ConstantArray["b"] */
                        public function b() {
                            return "b";
                        }
                    }

                    $s = Constants::shape("x");
                    $a = Constants::get(Constants::A);
                    $b = (new Importer())->get("b");
                    $c = (new Importer())->b();',
                'assertions' => [
                    '$s===' => 'string',
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'string',
                ],
            ],
            'offsetAccessOfATypeAliasInAPseudoMethod' => [
                'code' => '<?php
                    namespace App;

                    /** @psalm-type Index = 0 */
                    final class Schema {}

                    /**
                     * @template T
                     * @psalm-type Row = array{id: int, name: string}
                     * @psalm-import-type Index from Schema
                     * @method void set(Row["id"] $v)
                     * @method Row["name"] get()
                     * @method void put(Row $r)
                     * @method list<string>[Index] first()
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }

                        /**
                         * @psalm-overload (Row["id"] $v): Row["name"]
                         * @psalm-overload (string $v): int
                         */
                        public function pick(int|string $v): int|string {
                            return is_int($v) ? "n" : 1;
                        }
                    }

                    $m = new Magic();
                    $m->set(1);
                    $m->put(["id" => 1, "name" => "n"]);
                    $g = $m->get();
                    $f = $m->first();
                    $p = $m->pick(1);',
                'assertions' => [
                    '$g===' => 'string',
                    '$f===' => 'string',
                    '$p===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetAccessOfAnImportedTypeAliasAsTheSubjectOfAConditional' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int, name: string} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /**
                         * @template K of "id"|"name"
                         * @param K $k
                         * @return (Row[K] is int ? "i" : "s")
                         */
                        public function kind(string $k): string {
                            return $k === "id" ? "i" : "s";
                        }
                    }

                    $i = (new Repo())->kind("id");',
                'assertions' => [
                    '$i===' => "'i'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callableWithReturnTypeTypeAliasWithinBrackets' => [
                'code' => '<?php
                    /** @psalm-type TCallback (callable():int) */
                    class Foo {
                        /** @psalm-var TCallback */
                        public static callable $callback;
                    }
                    $output = Foo::$callback;
                ',
                'assertions' => [
                    '$output===' => 'callable[impure]():int',
                ],
            ],
            'callableWithReturnTypeTypeAlias' => [
                'code' => '<?php
                    /** @psalm-type TCallback callable():int */
                    class Foo {
                        /** @psalm-var TCallback */
                        public static callable $callback;
                    }
                    $output = Foo::$callback;
                ',
                'assertions' => [
                    '$output===' => 'callable[impure]():int',
                ],
            ],
            'callableFormats' => [
                'code' => '<?php
                    /**
                     * @psalm-type A callable(int, int): string
                     * @psalm-type B callable(int, int=): string
                     * @psalm-type C callable(int $a, string $b): void
                     * @psalm-type D callable(string $c): mixed
                     * @psalm-type E callable(string $c): mixed
                     * @psalm-type F callable(float...): (int|null)
                     * @psalm-type G callable(float ...$d): (int|null)
                     * @psalm-type H callable(array<int>): array<string>
                     * @psalm-type I callable(array<string, int> $e): array<int, string>
                     * @psalm-type J callable(array<int> ...): string
                     * @psalm-type K callable(array<int> ...$e): string
                     * @psalm-type L \Closure(int, int): string
                     *
                     * @method ma(): A
                     * @method mb(): B
                     * @method mc(): C
                     * @method md(): D
                     * @method me(): E
                     * @method mf(): F
                     * @method mg(): G
                     * @method mh(): H
                     * @method mi(): I
                     * @method mj(): J
                     * @method mk(): K
                     * @method ml(): L
                     */
                    class Foo {
                        public function __call(string $method, array $params) { return 1; }
                    }

                    $foo = new \Foo();
                    $output_ma = $foo->ma();
                    $output_mb = $foo->mb();
                    $output_mc = $foo->mc();
                    $output_md = $foo->md();
                    $output_me = $foo->me();
                    $output_mf = $foo->mf();
                    $output_mg = $foo->mg();
                    $output_mh = $foo->mh();
                    $output_mi = $foo->mi();
                    $output_mj = $foo->mj();
                    $output_mk = $foo->mk();
                    $output_ml = $foo->ml();
                ',
                'assertions' => [
                    '$output_ma===' => 'callable[impure](int, int):string',
                    '$output_mb===' => 'callable[impure](int, int=):string',
                    '$output_mc===' => 'callable[impure](int, string):void',
                    '$output_md===' => 'callable[impure](string):mixed',
                    '$output_me===' => 'callable[impure](string):mixed',
                    '$output_mf===' => 'callable[impure](float...):(int|null)',
                    '$output_mg===' => 'callable[impure](float...):(int|null)',
                    '$output_mh===' => 'callable[impure](array<array-key, int>):array<array-key, string>',
                    '$output_mi===' => 'callable[impure](array<string, int>):array<int, string>',
                    '$output_mj===' => 'callable[impure](array<array-key, int>...):string',
                    '$output_mk===' => 'callable[impure](array<array-key, int>...):string',
                    '$output_ml===' => 'Closure[impure](int, int):string',
                ],
            ],
            'unionOfStringsContainingBraceChar' => [
                'code' => '<?php
                    /** @psalm-type T \'{\'|\'}\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'{\'|\'}\'',
                ],
            ],
            'unionOfStringsContainingGTChar' => [
                'code' => '<?php
                    /** @psalm-type T \'<\'|\'>\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'<\'|\'>\'',
                ],
            ],
            'unionOfStringsContainingBracketChar' => [
                'code' => '<?php
                    /** @psalm-type T \'(\'|\')\' */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => '\'(\'|\')\'',
                ],
            ],
            'bareWordsCommentAfterType' => [
                'code' => '<?php
                    /**
                     * @psalm-type T string
                     *
                     * Lorem ipsum
                     */
                    class Foo {
                        /** @psalm-var T */
                        public static string $t;
                    }
                    $t = Foo::$t;
                ',
                'assertions' => [
                    '$t===' => 'string',
                ],
            ],
            'handlesTypeWhichEndsWithRoundBracket' => [
                'code' => '<?php
                    /**
                     * @psalm-type Foo=(iterable<mixed>)
                     */
                    class A {}
                    ',
            ],
            'commentAfterType' => [
                'code' => '<?php
                    /**
                     * @psalm-type TTest string
                     *
                     * This is a test class.
                     */
                    class Test {}',
            ],
            'multilineTypeWithComment' => [
                'code' => '<?php
                    /**
                     * @psalm-type PhoneType = array{
                     *    phone: string
                     * }
                     *
                     * Bar
                     */
                    class Foo {
                        /** @var PhoneType */
                        public static $phone;
                    }
                    $output = Foo::$phone;
                    ',
                'assertions' => [
                    '$output===' => 'array{phone: string}',
                ],
            ],
            'multilineTypeWithExtraSpace' => [
                'code' => '<?php
                    /**
                     * @psalm-type PhoneType = array{
                     *    phone: string, ' . '
                     * }
                     */
                    class Foo {
                        /** @var PhoneType */
                        public static $phone;
                    }
                    $output = Foo::$phone;
                    ',
            ],
            'combineAliasOfArrayAndArrayCorrectly' => [
                'code' => '<?php

                    /**
                     * @psalm-type C = array{c: string}
                     */
                    class A {}

                    /**
                     * @template F
                     */
                    class D {
                        /**
                         * @param F $data
                         */
                        public function __construct(public $data) {}
                    }


                    /**
                     * @psalm-import-type C from A
                     */
                    class G {

                        /**
                         * @param D<array{b: bool}>|D<C> $_doesNotWork
                         */
                        public function doesNotWork($_doesNotWork): void {
                            /** @psalm-check-type-exact $_doesNotWork = D<array{b: bool}|array{c: string}> */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'forwardReferencedTypeAliasInSameDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Src;
                    /**
                     * @phpstan-type ParentType = array{child: ChildType}
                     * @phpstan-type ChildType = array{foo: string}
                     */
                    class Types {}
                    /** @phpstan-import-type ParentType from Types */
                    class Bar {
                        public function __construct(
                            /** @var ParentType */
                            public array $foo = ['child' => ['foo' => 'bla']],
                        ) {}
                    }
                    $_z = (new Bar)->foo;
                    PHP,
                'assertions' => [
                    '$_z===' => 'array{child: array{foo: string}}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'typeAliasResolvesForwardReferenceWithinSameDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Barrr;

                    /**
                     * @psalm-type _C=array{c:_CC}
                     * @psalm-type _CC=float
                     */
                    class A {
                        /**
                         * @param _C $arr
                         */
                        public function foo(array $arr) : void {
                            /** @psalm-check-type-exact $arr = array{c: float} */;
                        }
                    }
                    PHP,
            ],
            'importShadowingNotTreatedAsLocalDependency' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe;
                    /** @psalm-type T = int */
                    class Source {}
                    /**
                     * @psalm-import-type T from Source
                     * @psalm-type Wrap = array{v:T}
                     * @psalm-type T = string
                     */
                    class Types {
                        /** @return T */
                        public function direct(int $x) {
                            return $x;
                        }
                        /** @return Wrap */
                        public function wrapped(int $x): array {
                            return ['v' => $x];
                        }
                    }
                    $_direct = (new Types)->direct(1);
                    $_wrapped = (new Types)->wrapped(1);
                    PHP,
                'assertions' => [
                    '$_direct===' => 'int',
                    '$_wrapped===' => 'array{v: int}',
                ],
            ],
            'callableParamDollarSuffixStrippedForDependencyDetection' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe2;
                    /**
                     * @psalm-type A = callable(B$x):void
                     * @psalm-type B = int
                     */
                    class C {
                        /** @param A $a */
                        public function foo($a): void {}
                    }
                    PHP,
            ],
            'closureCallableSyntaxNotTreatedAsAliasReference' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Probe3;
                    /**
                     * @psalm-type Closure = Handler
                     * @psalm-type Handler = Closure():void
                     */
                    class C {
                        /** @param Closure $c */
                        public function foo($c): void {}
                    }
                    PHP,
            ],
            'duplicateTypeAliasKeepsLastDeclarationAfterReordering' => [
                'code' => <<<'PHP'
                    <?php
                    namespace DupOrder;
                    /**
                     * @phpstan-type A = B
                     * @psalm-type A = int
                     * @psalm-type B = string
                     */
                    class C {
                        /**
                         * @param A $a
                         */
                        public function foo($a): void {
                            /** @psalm-check-type-exact $a = int */;
                        }
                    }
                    PHP,
            ],
            'typeAliasKeyNameNotTreatedAsDependency' => [
                'code' => <<<'PHP'
                    <?php
                    namespace KeyDep;
                    /**
                     * @psalm-type A = array{b: B}
                     * @psalm-type B = array{A?: string}
                     */
                    class C {
                        /**
                         * @param A $a
                         */
                        public function foo(array $a): void {
                            /** @psalm-check-type-exact $a = array{b: array{A?: string}} */;
                        }
                    }
                    PHP,
            ],
            'importFromEnum' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-type _Foo = array{foo: string} */
                enum E {}
                /**
                 * @psalm-import-type _Foo from E
                 */
                class C {
                    /** @param _Foo $foo */
                    public function f(array $foo): void {
                        echo $foo['foo'];
                    }
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'importFromAnUndefinedClassWithTheIssueSuppressed' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-import-type Price from Prices */
                final class Product {
                    /** @param Price $price */
                    public function setPrice($price): void {}
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'importFromAReservedNameWithTheIssueSuppressed' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-import-type Price from string */
                final class Product {
                    /** @param Price $price */
                    public function setPrice($price): void {}
                }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['ReservedWord'],
            ],
            'importFromTrait' => [
                'code' => <<<'PHP'
                <?php
                /** @psalm-type _Foo = array{foo: string} */
                trait T {}

                /** @psalm-import-type _Foo from T */
                class C {
                    /** @param _Foo $foo */
                    public function f(array $foo): void {
                        echo $foo['foo'];
                    }
                }
                PHP,
            ],
            'inlineComments' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Foo=array{
                     *   a: string, // comment
                     *   b: string, // comment
                     * }
                     */
                    class A {
                        /**
                         * @psalm-param Foo $foo
                         */
                        public function bar(array $foo): void {}
                    }
                PHP,
            ],
            'typeWithMultipleSpaces' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @psalm-type Foo      =     string
                     * @psalm-type Bar           int
                     */
                    class A {
                        /**
                         * @psalm-param Foo $foo
                         * @psalm-param Bar $bar
                         */
                        public function bar(string $foo, int $bar): void {}
                    }
                PHP,
            ],
            'checkTypeOverSeveralDocblockLines' => [
                'code' => '<?php
                    function f(): void {
                        $response = ["status" => 0, "message" => "success"];

                        /**
                         * @psalm-check-type $response = array{
                         *   status: int,
                         *   message: string
                         * }
                         */
                        echo json_encode($response);
                    }',
            ],
            'checkTypeExactOverSeveralDocblockLines' => [
                'code' => '<?php
                    function f(): void {
                        $response = ["status" => 0, "message" => "success"];

                        /**
                         * @psalm-check-type-exact $response = array{
                         *   message: "success",
                         *   status: 0
                         * }
                         */
                        echo json_encode($response);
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
            'importedTypeAliasOfAnArrayMixedWithAnObjectInAnIntersection' => [
                'code' => '<?php
                    /**
                     * @psalm-type X = array{x: int}
                     */
                    class A {}

                    /**
                     * @psalm-import-type X from A
                     * @psalm-type Q = X&Countable
                     */
                    class B {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:21 - Intersection types must be all objects or all keyed array',
            ],
            'typeImportNamedLikeAnExistingClass' => [
                'code' => '<?php
                    namespace A {
                        /**
                         * @psalm-type Phone = array{phone: string}
                         */
                        final class Phone {}
                    }

                    namespace B {
                        use A\Phone;

                        /**
                         * @psalm-import-type Phone from Phone
                         */
                        final class User {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:47 - Type alias Phone imported from A\Phone is named like the class A\Phone',
            ],
            'typeAliasUsingTheTemplateOfItsClassInANamespace' => [
                'code' => '<?php
                    namespace Some\\Ns;

                    interface DataInner {}

                    /**
                     * @template T of object
                     *
                     * @psalm-type DataType=array<class-string<T>, DataInner>
                     */
                    final class Data {
                        /**
                         * @var DataType
                         */
                        private array $inner = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:11:21 - Type alias DataType cannot use the template T of its class',
            ],
            'typeAliasUsingTheTemplateOfItsClassAsTheValueOfAShapeKeyOfTheSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{T: T}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Type alias Shape cannot use the template T of its class',
            ],
            'typeAliasUsingTheTemplateOfItsClassAfterAClassStringMapBindingTheSameName' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-type Shape = array{map: class-string-map<T as Exception, T>, other: T}
                     */
                    final class Box {
                        /**
                         * @var Shape
                         */
                        public array $shape;
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:21 - Type alias Shape cannot use the template T of its class',
            ],
            'typeAliasUsingTheTemplateOfItsClassWithoutANamespace' => [
                'code' => '<?php
                    interface DataInner {}

                    /**
                     * @template T of object
                     *
                     * @psalm-type DataType=array<class-string<T>, DataInner>
                     */
                    final class Data {
                        /**
                         * @var DataType
                         */
                        private array $inner = [];
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:21 - Type alias DataType cannot use the template T of its class',
            ],
            'invalidTypeAlias' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type CoolType = A|B>
                     */

                    class A {}',
                'error_message' => 'InvalidDocblock',
            ],
            'typeAliasInTKeyedArray' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-type aType null|"a"|"b"|"c"|"d"
                     */

                    /** @psalm-return array{0:bool,1:aType} */
                    function f(): array {
                        return [(bool)rand(0,1), rand(0,1) ? "z" : null];
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'classTypeAliasInvalidReturn' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-type PhoneType = array{phone: string} */
                    class Phone {
                        /** @psalm-return PhoneType */
                        public function toArray(): array {
                            return ["phone" => "Nokia"];
                        }
                    }

                    /** @psalm-type NameType = array{name: string} */
                    class Name {
                        /** @psalm-return NameType */
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone as PhoneType2
                     * @psalm-import-type NameType from Name as NameType2
                     *
                     * @psalm-type UserType = PhoneType2&NameType2
                     */
                    class User {
                        /** @psalm-return UserType */
                        function toArray(): array {
                            return array_merge(
                                (new Name)->toArray(),
                                ["foo" => "bar"]
                            );
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
            ],
            'offsetAccessOfATypeAliasInAPseudoMethodParamIsChecked' => [
                'code' => '<?php
                    /**
                     * @psalm-type Row = array{id: int, name: string}
                     * @method void set(Row["id"] $v)
                     */
                    final class Magic {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    (new Magic())->set("x");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:40 - Argument 1 of set expects int, but \'x\' provided',
            ],
            'offsetAccessOfAnImportedTypeAliasWithoutTheOffset' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /** @return Row["name"] */
                        public function name() {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:37 - array{id: int} has no offset \'name',
            ],
            'offsetAccessOfATypeAliasTakesOneOffset' => [
                'code' => '<?php
                    /** @psalm-type Row = array{id: int} */
                    final class Schema {}

                    /** @psalm-import-type Row from Schema */
                    final class Repo {
                        /** @return Row["id", "name"] */
                        public function name() {
                            return 1;
                        }
                    }',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - A type alias takes one offset in brackets, as Row[K] in docblock for Repo::name',
            ],
            'classTypeInvalidAliasImport' => [
                'code' => '<?php
                    namespace Barrr;

                    class Phone {
                        function toArray(): array {
                            return ["name" => "Matt"];
                        }
                    }

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {}',
                'error_message' => 'InvalidTypeImport',
            ],
            'typeAliasesImportedInACycle' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Tree = array{child: Child}|null
                     */
                    final class Root {}

                    /**
                     * @psalm-import-type Tree from Root
                     * @psalm-type Child = array{tree: Tree}|null
                     */
                    final class Node {
                        /** @param Child $child */
                        public function show(?array $child): void {
                            echo $child === null ? "a" : "b";
                        }
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias Child imported from Node is circular',
            ],
            'typeAliasesThatAreEachOther' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type TB from B
                     * @psalm-type TA = TB
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TA from A
                     * @psalm-type TB = TA
                     */
                    final class B {
                        /** @param TB $b */
                        public function show($b): void {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias TB imported from B is circular',
            ],
            'typeAliasesImportedInACycleOfThreeClasses' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type TB from B
                     * @psalm-type TA = list<TB>
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TC from C
                     * @psalm-type TB = array<string, TC>
                     */
                    final class B {}

                    /**
                     * @psalm-import-type TA from A as Other
                     * @psalm-type TC = array{a?: Other}
                     */
                    final class C {
                        /**
                         * @param TC $c
                         * @return TC
                         */
                        public function get(array $c): array {
                            return $c;
                        }
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias TB imported from B is circular',
            ],
            'typeAliasLeadingToACycleItIsNotPartOf' => [
                'code' => '<?php
                    /** @psalm-import-type Pair from Pairs */
                    final class User {
                        /** @param Pair $pair */
                        public function show(array $pair): void {}
                    }

                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Pair = array{first: Child, second: Child}
                     */
                    final class Pairs {}

                    /**
                     * @psalm-import-type Child from Node
                     * @psalm-type Tree = array{child: Child}|null
                     */
                    final class Root {}

                    /**
                     * @psalm-import-type Tree from Root
                     * @psalm-type Child = array{tree: Tree}|null
                     */
                    final class Node {}',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:43 - Type alias Child imported from Node is circular',
            ],
            'typeAliasesImportedInACycleThroughAClassAlias' => [
                'code' => '<?php
                    class_alias(B::class, "AliasOfB");

                    /**
                     * @psalm-import-type TB from AliasOfB
                     * @psalm-type TA = array{b?: TB}
                     */
                    final class A {}

                    /**
                     * @psalm-import-type TA from A
                     * @psalm-type TB = array{a?: TA}
                     */
                    final class B {
                        /** @param TB $b */
                        public function show(array $b): void {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:43 - Type alias TB imported from AliasOfB is circular',
            ],
            'typeAliasImportedFromItsOwnClass' => [
                'code' => '<?php
                    /**
                     * @psalm-import-type T from A as Same
                     * @psalm-type T = array{a?: Same}
                     */
                    final class A {
                        /** @param T $t */
                        public function show(array $t): void {}
                    }',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:43 - Type alias T imported from A is circular',
            ],
            'classTypeAliasFromInvalidClass' => [
                'code' => '<?php
                    namespace Barrr;

                    /**
                     * @psalm-import-type PhoneType from Phone
                     */
                    class User {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'typeAliasImportedFromSelfWithoutNamespace' => [
                'code' => '<?php
                    /** @psalm-import-type Price from self */
                    final class Product {
                        /** @param Price $price */
                        public function setPrice($price): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'typeAliasImportedFromCallableWithoutNamespace' => [
                'code' => '<?php
                    /** @psalm-import-type Price from callable */
                    final class Product {
                        /** @param Price $price */
                        public function setPrice($price): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:2:44',
            ],
            'malformedImportMissingFrom' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportMissingSourceClass' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportSourceClassIsALoneBackslash' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from \ */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:44 - Invalid import in docblock for Barrr\C, expecting "<TypeName> from <ClassName>", got "Thing from \" instead',
            ],
            'malformedImportSourceClassIsTwoBackslashes' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from \\\\ */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:44 - Invalid import in docblock for Barrr\C, expecting "<TypeName> from <ClassName>", got "Thing from \\\\" instead',
            ],
            'malformedImportMisspelledFrom' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing morf */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'malformedImportMissingAlias' => [
                'code' => '<?php
                    namespace Barrr;

                    /** @psalm-import-type Thing from Somewhere as */
                    class C {}
                ',
                'error_message' => 'InvalidTypeImport',
            ],
            'mergeImportedTypes' => [
                'code' => '<?php
                    namespace A\B;

                    /**
                     * @psalm-type _A=array{
                     *      id:int
                     * }
                     *
                     * @psalm-type _B=array{
                     *      id:int,
                     *      something:int
                     * }
                     */
                    class Types
                    {
                    }

                    namespace A;

                    /**
                     * @psalm-import-type _A from \A\B\Types as _AA
                     * @psalm-import-type _B from \A\B\Types as _BB
                     */
                    class Id
                    {
                        /**
                         * @psalm-param _AA|_BB $_item
                         */
                        public function ff(array $_item): int
                        {
                            return $_item["something"];
                        }
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
            ],
            'noCrashWithSelfReferencingType' => [
                'code' => '<?php
                    /**
                     * @psalm-type SomeType = array{
                     *     parent?: SomeType,
                     *     foo?: int,
                     * }
                     * @psalm-param SomeType $input
                     */
                    function test(array $input):void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'noCrashWithATypeAliasReadingAnOffsetOfItself' => [
                'code' => '<?php
                    /** @psalm-type A = array{x: int, y: A["x"]} */
                    final class SelfReference {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:21 - Invalid type alias A provided',
            ],
            'noCrashWithMutuallyReferencingTypes' => [
                'code' => '<?php
                    /**
                     * @psalm-type A = array{b?: B}
                     * @psalm-type B = array{a?: A}
                     * @psalm-param A $input
                     */
                    function test(array $input):void {}',
                'error_message' => 'InvalidDocblock',
            ],
            'invalidTypeAliasReportsOriginalParseError' => [
                'code' => '<?php
                    /**
                     * @psalm-type Bad = int.
                     */
                    class A {}',
                'error_message' => 'int. is not a valid type: Unexpected token',
            ],
            'invalidTypeWhenNotImported' => [
                'code' => '<?php

                    /** @psalm-type Foo = string */
                    class A {}

                    /** @template T */
                    interface B {}

                    /** @implements B<Foo> */
                    class C implements B {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'invalidTypeWhenNotImportedInsideAnotherTypeAlias' => [
                'code' => '<?php

                    /** @psalm-type Foo = string */
                    class A {}

                    /** @template T */
                    interface B {}

                    /**
                     * @psalm-type Baz=Foo
                     * @implements B<Baz>
                     */
                    class C implements B {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'importOfAClassThatDoesNotExistIsReportedWhenAnotherClassImportsTheSameAlias' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Shop;

                    /** @psalm-import-type Price from Prices */
                    final class Product {}

                    /** @psalm-type Price = int */
                    final class Amounts {}

                    /** @psalm-import-type Price from Amounts */
                    final class Order {}
                    PHP,
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:24 - Docblock-defined class, interface or enum named Shop\Prices does not exist',
            ],
            'importOfAnAliasTheSourceDoesNotDefineIsReportedWhenAnotherClassImportsTheSameAlias' => [
                'code' => <<<'PHP'
                    <?php
                    namespace Shop;

                    final class Prices {}

                    /** @psalm-import-type Price from Prices */
                    final class Product {}

                    /** @psalm-type Price = int */
                    final class Amounts {}

                    /** @psalm-import-type Price from Amounts */
                    final class Order {}
                    PHP,
                'error_message' => 'InvalidTypeImport - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:6:24 - Type alias Price imported from Shop\Prices is not defined on the source class',
            ],
            'duplicateKeyInArrayShapeOnInterfaceIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    interface A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array;
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnAClassIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    class A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array {
                            return [];
                        }
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnATraitIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    trait A {
                        /**
                         * @return Attributes
                         */
                        public function getAttributes(): array {
                            return [];
                        }
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
            ],
            'duplicateKeyInArrayShapeOnAnEnumIsReported' => [
                'code' => <<<'PHP'
                    <?php

                    /**
                     * @psalm-type Attributes = array{
                     *   name: string,
                     *   email: string,
                     *   email: string,
                     * }
                     */
                    enum A {
                        case FOO;
                    }
                    PHP,
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'typeAliasImportedFromAnExistingClassWithoutTheAliasDoesNotCrash' => [
                'code' => '<?php
                    /** @psalm-import-type StageExpression from \\Directory */
                    abstract class Stage
                    {
                        /** @return StageExpression */
                        abstract public function getExpression(): ?array;
                    }',
                'error_message' => 'MismatchingDocblockReturnType',
            ],
        ];
    }
}

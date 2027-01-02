<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\Event\MethodParamsProviderEvent;
use Psalm\Plugin\EventHandler\Event\MethodReturnTypeProviderEvent;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;
use Psalm\Type\Union;

use const DIRECTORY_SEPARATOR;

final class MixinAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'propertiesTheCallOfTheClassWritesForAMethodOfItsMixinKeepTheTemplateParamsOfTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Builder {
                        /** @var T|null */
                        public mixed $b = null;

                        public function read(): int {
                            $this->b = null;
                            return 0;
                        }
                    }

                    /** @method int pseudo() */
                    final class PseudoBuilder {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return 0;
                        }
                    }

                    /**
                     * @template X
                     * @mixin Builder<string>
                     * @mixin PseudoBuilder
                     */
                    final class Host {
                        /** @var X|null */
                        public mixed $value = null;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            $this->value = null;
                            return 0;
                        }
                    }

                    /** @var Host<int> $host */
                    $host = new Host();
                    $host->read();
                    $after_method = $host->value;
                    $host->pseudo();
                    $after_pseudo_method = $host->value;',
                'assertions' => [
                    '$after_method===' => 'int|null',
                    '$after_pseudo_method===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesTheInheritedCallOfTheClassWritesForAMethodOfItsMixinKeepTheTemplateParamsOfTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Builder {
                        /** @return T|null */
                        public function read(): mixed {
                            return null;
                        }
                    }

                    /**
                     * @template X
                     * @mixin Builder<array{x: X}>
                     */
                    abstract class Base {
                        /** @var X|null */
                        public mixed $value = null;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            $this->value = null;
                            return 0;
                        }
                    }

                    /**
                     * @template Y
                     * @extends Base<list<Y>>
                     */
                    final class Host extends Base {}

                    /** @var Host<int> $host */
                    $host = new Host();
                    $read = $host->read();
                    $value = $host->value;',
                'assertions' => [
                    '$read===' => 'array{x: list<int>}|null',
                    '$value===' => 'list<int>|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodAnotherIntersectionMemberDeclaresWinsOverAMixinMethodInEitherOrder' => [
                'code' => '<?php
                    /** @method string read() */
                    class Mixin {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @mixin Mixin
                     */
                    interface Host {}

                    interface Real {
                        public function read(): int;
                    }

                    /** @param Real&Host<string> $x */
                    function realFirst($x): int {
                        return $x->read();
                    }

                    /** @param Host<string>&Real $x */
                    function hostFirst($x): int {
                        return $x->read();
                    }

                    /** @var Real&Host<string> $a */
                    $a = null;
                    $r = $a->read();

                    /** @var Host<string>&Real $b */
                    $b = null;
                    $h = $b->read();',
                'assertions' => [
                    '$r===' => 'int',
                    '$h===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodAnotherIntersectionMemberDeclaresWinsOverARealMethodOfAMixin' => [
                'code' => '<?php
                    class Mixin {
                        public function read(): string {
                            return "";
                        }
                    }

                    /** @mixin Mixin */
                    interface Host {}

                    interface Real {
                        public function read(): int;
                    }

                    /** @var Real&Host $a */
                    $a = null;
                    $r = $a->read();

                    /** @var Host&Real $b */
                    $b = null;
                    $h = $b->read();',
                'assertions' => [
                    '$r===' => 'int',
                    '$h===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodAnotherIntersectionMemberDeclaresWinsOverAMixinMethodOfATemplate' => [
                'code' => '<?php
                    final class Target {
                        public function run(): string {
                            return "";
                        }
                    }

                    interface HasRun {
                        public function run(): int;
                    }

                    /** @mixin Target */
                    class A {
                        public function __call(string $name, array $arguments): mixed {
                            return [$name, $arguments];
                        }
                    }

                    /** @mixin Target */
                    class B {
                        public function __call(string $name, array $arguments): mixed {
                            return [$name, $arguments];
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param HasRun&T $x
                     */
                    function ofAUnion(object $x): int {
                        return $x->run();
                    }

                    /**
                     * @template T of A
                     * @template U of T
                     * @param HasRun&U $x
                     */
                    function ofATemplate(object $x): int {
                        return $x->run();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinMethodOfAnIntersectionMemberIsUsedWhenNoOtherMemberDeclaresTheMethod' => [
                'code' => '<?php
                    /** @method string read() */
                    class Mixin {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return "";
                        }
                    }

                    /** @mixin Mixin */
                    interface Host {}

                    interface Other {
                        public function write(): void;
                    }

                    /** @var Other&Host $a */
                    $a = null;
                    $r = $a->read();

                    /** @var Host&Other $b */
                    $b = null;
                    $h = $b->read();',
                'assertions' => [
                    '$r===' => 'string',
                    '$h===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesAMethodOfTheMixinOfAnInterfaceWritesAreForgotten' => [
                'code' => '<?php
                    /** @template T of int|string */
                    final class Bag {
                        /** @var T|null */
                        public mixed $value = null;

                        public function reset(): int {
                            $this->value = null;
                            return 0;
                        }
                    }

                    /**
                     * @template T of int|string
                     * @method int typed()
                     * @method untyped()
                     */
                    final class MagicBag {
                        /** @var T|null */
                        public mixed $value = null;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            $this->value = null;
                            return 0;
                        }
                    }

                    /** @mixin Bag<string> */
                    interface Host {
                        public int $value { get; }
                    }

                    /** @mixin MagicBag<string> */
                    interface MagicHost {
                        public int $value { get; }
                    }

                    function hasSeven(Host $host): bool {
                        $host->reset();
                        return $host->value === 7;
                    }

                    function afterMethod(Host $host): int {
                        $host->reset();
                        return $host->value;
                    }

                    function afterTypedPseudoMethod(MagicHost $host): int {
                        $host->typed();
                        return $host->value;
                    }

                    function afterUntypedPseudoMethod(MagicHost $host): int {
                        $host->untyped();
                        return $host->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyAMethodOfTheMixinOfOneOfSeveralReceiverTypesWritesIsForgotten' => [
                'code' => '<?php
                    interface Template {}

                    final class A implements Template {}

                    final class B implements Template {}

                    final class Control {
                        public Template $template;

                        public function __construct() {
                            $this->template = new A();
                        }

                        public function flash(): void {
                            $this->template = new B();
                        }
                    }

                    /** @method void flash() */
                    final class MagicControl {
                        public Template $template;

                        public function __construct() {
                            $this->template = new A();
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): void {
                            $this->template = new B();
                        }
                    }

                    /** @mixin Control */
                    interface Host {}

                    /** @mixin MagicControl */
                    interface MagicHost {}

                    final class Page {
                        public A $template;

                        public function __construct() {
                            $this->template = new A();
                        }

                        public function flash(): void {
                            $this->template = new A();
                        }
                    }

                    /** @param Page|Host $c */
                    function afterMethod(object $c): void {
                        if (!$c->template instanceof A) {
                            return;
                        }

                        $c->flash();

                        if ($c->template instanceof B) {
                            echo "b";
                        }
                    }

                    /** @param Host|Page $c */
                    function afterMethodOfHostFirst(object $c): void {
                        if (!$c->template instanceof A) {
                            return;
                        }

                        $c->flash();

                        if ($c->template instanceof B) {
                            echo "b";
                        }
                    }

                    /** @param Page|MagicHost $c */
                    function afterPseudoMethod(object $c): void {
                        if (!$c->template instanceof A) {
                            return;
                        }

                        $c->flash();

                        if ($c->template instanceof B) {
                            echo "b";
                        }
                    }

                    /** @param MagicHost|Page $c */
                    function afterPseudoMethodOfHostFirst(object $c): void {
                        if (!$c->template instanceof A) {
                            return;
                        }

                        $c->flash();

                        if ($c->template instanceof B) {
                            echo "b";
                        }
                    }',
            ],
            'staticCallOnAUnionOfClassStringsHasTheTypesOfEachMixin' => [
                'code' => '<?php
                    final class IntMixin {
                        public function read(): int {
                            return 1;
                        }
                    }

                    final class StringMixin {
                        public function read(): string {
                            return "a";
                        }
                    }

                    /** @mixin IntMixin */
                    final class A {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new IntMixin())->read();
                        }
                    }

                    /** @mixin StringMixin */
                    final class B {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new StringMixin())->read();
                        }
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function read(string $class): int|string {
                        return $class::read();
                    }

                    $r = read(A::class);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inaccessiblePropertyOfAClassWithGetterIsReadFromItsMixin' => [
                'code' => '<?php
                    /** @mixin Extras */
                    final class Host {
                        private int $secret = 1;
                        protected int $hidden = 2;

                        public function __get(string $name): mixed {
                            return null;
                        }

                        public function inside(): int {
                            return $this->secret + $this->hidden;
                        }
                    }

                    final class Extras {
                        public int $secret = 3;
                        public int $hidden = 4;
                    }

                    $host = new Host();
                    $secret = $host->secret;
                    $hidden = $host->hidden;',
                'assertions' => [
                    '$secret===' => 'int',
                    '$hidden===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'propertyThatCannotBeReadOnTheMixinIsReadThroughTheGetter' => [
                'code' => '<?php
                    class Builder {
                        protected string $from = "";
                        private string $limit = "";
                        public static string $count = "";

                        public static function read(Car $car): int {
                            return $car->limit;
                        }
                    }

                    /**
                     * @mixin Builder
                     * @psalm-no-seal-properties
                     */
                    final class Car {
                        public function __get(string $name): int {
                            return strlen($name);
                        }
                    }

                    $car = new Car();
                    $from = $car->from;
                    $from_again = $car->from;
                    $limit = $car->limit;
                    $count = $car->count;',
                'assertions' => [
                    '$from===' => 'int',
                    '$from_again===' => 'int',
                    '$limit===' => 'int',
                    '$count===' => 'int',
                ],
            ],
            'propertyThatCannotBeReadOnAMixinIsReadFromTheNextOne' => [
                'code' => '<?php
                    class Builder {
                        protected string $from = "";
                    }

                    class Data {
                        public int $from = 0;
                    }

                    /**
                     * @mixin Builder
                     * @mixin Data
                     */
                    final class First {
                        public function __get(string $name): mixed {
                            return strlen($name);
                        }
                    }

                    /**
                     * @mixin Data
                     * @mixin Builder
                     */
                    final class Last {
                        public function __get(string $name): mixed {
                            return strlen($name);
                        }
                    }

                    $first = (new First())->from;
                    $last = (new Last())->from;',
                'assertions' => [
                    '$first===' => 'int',
                    '$last===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'writeOnlyPropertyOfTheMixinIsReadThroughTheGetter' => [
                'code' => '<?php
                    class Builder {
                        public string $from { set { echo $value; } }
                    }

                    /**
                     * @mixin Builder
                     * @psalm-no-seal-properties
                     */
                    final class Car {
                        public function __get(string $name): int {
                            return strlen($name);
                        }
                    }

                    $from = (new Car())->from;',
                'assertions' => [
                    '$from===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyTheMixinDocumentsIsReadWhateverHidesIt' => [
                'code' => '<?php
                    /** @property int $from */
                    class Builder {
                        protected string $from = "";
                    }

                    /** @mixin Builder */
                    final class Car {
                        public function __get(string $name): mixed {
                            return strlen($name);
                        }
                    }

                    $car = new Car();
                    $from = $car->from;',
                'assertions' => [
                    '$from===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownMixinExtendsInheritedMixins' => [
                'code' => '<?php
                    final class QueryBuilder
                    {
                        public function where(string $column): self
                        {
                            return $this;
                        }
                    }

                    /** @mixin QueryBuilder */
                    abstract class Record
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Helper
                    {
                        public function marker(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Helper */
                    final class AnnotatedRecord extends Record {}

                    $record = new AnnotatedRecord();
                    $a = $record->where("id");
                    $b = $record->marker();
                    $c = AnnotatedRecord::where("id");',
                'assertions' => [
                    '$a===' => 'QueryBuilder',
                    '$b===' => 'int',
                    '$c===' => 'QueryBuilder',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nearestOfInheritedMixinsWins' => [
                'code' => '<?php
                    final class GrandparentMixin
                    {
                        public function a(): int { return 1; }
                        public function b(): int { return 1; }
                        public function c(): int { return 1; }
                    }

                    final class ParentMixin
                    {
                        public function b(): string { return ""; }
                        public function c(): string { return ""; }
                    }

                    final class ChildMixin
                    {
                        public function c(): bool { return true; }
                    }

                    /** @mixin GrandparentMixin */
                    abstract class GrandparentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost extends GrandparentHost {}

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost {}

                    $host = new ChildHost();
                    $a = $host->a();
                    $b = $host->b();
                    $c = $host->c();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                    '$c===' => 'bool',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedGenericMixinBindsTheTemplatesOfItsDeclaringClass' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    final class Helper
                    {
                        public function marker(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin Box<T>
                     */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @extends Base<string>
                     * @mixin Helper
                     */
                    final class Child extends Base {}

                    $a = (new Child())->get();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedStaticMixinBindsTheChildThatMixesInItsParent' => [
                'code' => '<?php
                    /** @template TModel of Model */
                    final class Builder
                    {
                        /** @return TModel */
                        public function first(): Model
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Model */
                    final class Post extends Model {}

                    $a = (new Post())->first();
                    $b = Post::first();',
                'assertions' => [
                    '$a===' => 'Post',
                    '$b===' => 'Post',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownGenericMixinNextToInheritedTemplatedMixin' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template U
                     * @extends Proxy<stdClass>
                     * @mixin Box<U>
                     */
                    final class Child extends Proxy {}

                    /** @param Child<int> $child */
                    function get(Child $child): int
                    {
                        return $child->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownMixinPseudoMethodWinsOverInheritedOne' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class ParentMixin
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @method string foo() */
                    final class ChildMixin
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost {}

                    $a = (new ChildHost())->foo();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownMixinPseudoMethodOfAnInterfaceWinsOverTheMethodOfTheInheritedMixin' => [
                'code' => '<?php
                    final class ParentMixin
                    {
                        public function run(string $script): void {}
                    }

                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    final class ChildMixin implements Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost
                    {
                        public function runItself(): int
                        {
                            return $this->run(1, 2);
                        }
                    }

                    $a = (new ChildHost())->run(1, 2);',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ownMixinPseudoMethodOfAParentInterfaceWinsOverTheMethodOfTheInheritedMixin' => [
                'code' => '<?php
                    final class ParentMixin
                    {
                        public function run(string $script): void {}
                    }

                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    interface FastRunner extends Runner {}

                    abstract class AbstractChildMixin implements FastRunner {}

                    final class ChildMixin extends AbstractChildMixin
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class NestedMixin {}

                    /** @mixin ParentMixin */
                    abstract class ParentHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin NestedMixin */
                    final class ChildHost extends ParentHost {}

                    $a = (new ChildHost())->run(1, 2);',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interfacePseudoMethodOfAMixinUnreachableWithoutMagicCallDoesNotHideALaterMixin' => [
                'code' => '<?php
                    final class ParentMixin
                    {
                        public function run(string $script): string
                        {
                            return $script;
                        }
                    }

                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    final class ChildMixin implements Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ParentMixin */
                    abstract class ParentHost {}

                    /** @mixin ChildMixin */
                    final class ChildHost extends ParentHost {}

                    $a = (new ChildHost())->run("script");',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstDeclaredMixinWinsForAProperty' => [
                'code' => '<?php
                    final class First
                    {
                        public int $value = 1;
                    }

                    final class Second
                    {
                        public string $value = "";
                    }

                    /**
                     * @mixin First
                     * @mixin Second
                     */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->value;',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMembersOfTheClassWinOverItsMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public string $value = "";

                        public function foo(): string
                        {
                            return "";
                        }

                        public static function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @method int foo()
                     * @method static int bar()
                     * @property int $value
                     * @mixin Delegate
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = Host::bar();
                    $c = (new Host())->value;',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfTheOwnMixinWinsOverTheParentMixin' => [
                'code' => '<?php
                    final class Deep
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    final class ParentMixin
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Deep */
                    final class ChildMixin {}

                    /** @mixin ParentMixin */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin ChildMixin */
                    final class Child extends Base {}

                    $a = (new Child())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfATraitIsInheritedBeforeTheParentMixin' => [
                'code' => '<?php
                    final class TraitMixin
                    {
                        public function foo(): int
                        {
                            return 1;
                        }

                        public static function bar(): int
                        {
                            return 1;
                        }
                    }

                    final class ParentMixin
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin TraitMixin */
                    trait ForwardsCalls {}

                    /** @mixin ParentMixin */
                    abstract class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Child extends Base
                    {
                        use ForwardsCalls;
                    }

                    $a = (new Child())->foo();
                    $b = Child::bar();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classReachedThroughTwoMixinsIsLookedUpAtItsFirstPlace' => [
                'code' => '<?php
                    final class Shared
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    final class Other
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Shared */
                    final class Left {}

                    /**
                     * @mixin Other
                     * @mixin Shared
                     */
                    final class Right {}

                    /**
                     * @mixin Left
                     * @mixin Right
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAGenericMixinIsBound' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Box
                    {
                        /** @var TValue */
                        public mixed $value;

                        /** @param TValue $value */
                        public function __construct(mixed $value)
                        {
                            $this->value = $value;
                        }
                    }

                    /**
                     * @template T
                     * @mixin Box<T>
                     */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Host<int> $host */
                    function value(Host $host): int
                    {
                        return $host->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinOfAGenericMixinIsFollowed' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Inner
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T
                     * @mixin Inner<T>
                     */
                    final class Collection
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Collection<string> */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->get();',
                'assertions' => [
                    '$a===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericClassReachedThroughFailedMixinIsLookedUpWithOtherTemplateArguments' => [
                'code' => '<?php
                    final class EmptyReader {}

                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-covariant V of object
                     * @mixin V
                     */
                    final class Box {}

                    /**
                     * @template-covariant U of object
                     * @mixin Box<U>
                     */
                    class Wrapper {}

                    /** @extends Wrapper<EmptyReader> */
                    final class A extends Wrapper {}

                    /** @extends Wrapper<EmptyReader> */
                    final class B extends Wrapper {}

                    /**
                     * @template T of Wrapper<EmptyReader>
                     * @mixin T
                     * @mixin Wrapper<Reader>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host> $host_class */
                    $host_class = Host::class;
                    $a = $host_class::read();

                    /** @var class-string<Host<A>> $subclass_class */
                    $subclass_class = Host::class;
                    $b = $subclass_class::read();

                    /** @var class-string<Host<A|B>> $union_class */
                    $union_class = Host::class;
                    $c = $union_class::read();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericClassWithNamedGenericMixinIsLookedUpWithOtherTemplateArguments' => [
                'code' => '<?php
                    final class EmptyReader {}

                    final class Reader
                    {
                        public int $value = 1;

                        public function read(): int
                        {
                            return $this->value;
                        }
                    }

                    /**
                     * @template-covariant V of object
                     * @mixin V
                     */
                    final class Box {}

                    /**
                     * @template-covariant U of object
                     * @mixin Box<U>
                     */
                    class Wrapper {}

                    /** @extends Wrapper<EmptyReader> */
                    final class EmptyChild extends Wrapper {}

                    /** @extends Wrapper<Reader> */
                    final class ReaderChild extends Wrapper {}

                    /**
                     * @template T of Wrapper<EmptyReader>
                     * @mixin T
                     * @mixin Wrapper<Reader>
                     */
                    final class DirectHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @mixin EmptyChild
                     * @mixin ReaderChild
                     */
                    final class ChildHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @extends Wrapper<EmptyReader>
                     * @mixin Wrapper<Reader>
                     */
                    final class ExtendingHost extends Wrapper
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var DirectHost<Wrapper<EmptyReader>> $direct */
                    $direct = new DirectHost();
                    $direct_method = $direct->read();
                    $direct_prop = $direct->value;
                    $child_method = (new ChildHost())->read();
                    $extending_method = (new ExtendingHost())->read();',
                'assertions' => [
                    '$direct_method===' => 'int',
                    '$direct_prop===' => 'int',
                    '$child_method===' => 'int',
                    '$extending_method===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericAncestorWithSameTemplateArgumentsIsSkipped' => [
                'code' => '<?php
                    /** @template T */
                    class Ancestor
                    {
                        /** @return T */
                        protected function read(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    final class Delegate
                    {
                        public function read(): string
                        {
                            return "ok";
                        }
                    }

                    /**
                     * @extends Ancestor<int>
                     * @mixin Ancestor<int>
                     * @mixin Delegate
                     */
                    final class Child extends Ancestor
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $result = (new Child())->read();',
                'assertions' => [
                    '$result===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedTemplatedMixinOfANonGenericChild' => [
                'code' => '<?php
                    final class Implementation
                    {
                        public function go(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @extends Proxy<Implementation> */
                    final class ImplementationProxy extends Proxy {}

                    $a = (new ImplementationProxy())->go();
                    $b = ImplementationProxy::go();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfAGenericMixinIsTheGenericReceiver' => [
                'code' => '<?php
                    /** @template TValue */
                    final class Holder
                    {
                        /** @return TValue */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template T
                     * @mixin Holder<static>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var Host<string> $host */
                    $host = new Host();
                    $a = $host->get();',
                'assertions' => [
                    '$a===' => 'Host<string>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticParamOfAClosureGivenToAMixinMethodIsTheMixin' => [
                'code' => '<?php
                    class Builder {
                        /** @param Closure(static): mixed $callback */
                        public function where(Closure $callback): void {}

                        public function limit(int $limit): void {}
                    }

                    /** @mixin Builder */
                    class Relation {
                        /** @return mixed */
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }

                    /** @mixin Builder */
                    class Scope {}

                    class User {
                        public function run(Relation $relation, Scope $scope): void {
                            $relation->where(function ($query): void {
                                /** @psalm-check-type-exact $query = Builder&static */;
                                $query->limit(1);
                            });
                            $scope->where(function ($query): void {
                                /** @psalm-check-type-exact $query = Builder&static */;
                                $query->limit(1);
                            });
                        }
                    }',
            ],
            'mixinOfASubclassOfTheParentKeepsStaticTheClass' => [
                'code' => '<?php
                    /** @template TModel */
                    final class Builder
                    {
                        /** @return TModel */
                        public function first(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    class Eloquent extends Model {}

                    /** @mixin Eloquent */
                    final class User extends Model {}

                    $a = (new User())->first();',
                'assertions' => [
                    '$a===' => 'User',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfAnInterfaceWinsOverTheMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @method int foo() */
                    interface HasFoo {}

                    /** @mixin Delegate */
                    final class Host implements HasFoo
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstMixinWinsForPseudoAndRealMethods' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class A
                    {
                        public function bar(): int
                        {
                            return 1;
                        }
                    }

                    /** @method string foo() */
                    final class B
                    {
                        public function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin A
                     * @mixin B
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $foo = (new Host())->foo();
                    $bar = (new Host())->bar();',
                'assertions' => [
                    '$foo===' => 'int',
                    '$bar===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAMixinWithStaticIsBoundToTheClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository
                    {
                        /** @var T|null */
                        public mixed $current = null;
                    }

                    /** @mixin Repository<static> */
                    final class Host
                    {
                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->current;',
                'assertions' => [
                    '$a===' => 'Host|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoPropertyOfAMixinOfAnInterface' => [
                'code' => '<?php
                    final class Bar
                    {
                        public function x(): int
                        {
                            return 1;
                        }
                    }

                    /** @property Bar $not */
                    final class Foo
                    {
                        public function __get(string $name): mixed
                        {
                            return new Bar();
                        }
                    }

                    /** @mixin Foo */
                    interface HasNot {}

                    function not(HasNot $object): Bar
                    {
                        return $object->not;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'classTemplateOfAPseudoMethodOfAGenericMixin' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    final class Box
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Box<int> */
                    final class Holder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Holder())->get();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableOfAPseudoMethodOfATemplatedMixin' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method T get()
                     */
                    final class Box
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template TMixin of object
                     * @mixin TMixin
                     */
                    final class Proxy
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Proxy<Box<int>> $proxy */
                    function read(Proxy $proxy): int
                    {
                        $get = $proxy->get(...);

                        return $get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInterfacePseudoMethodOfAMixin' => [
                'code' => '<?php
                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    final class Mixin implements Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    function read(Host $host): int
                    {
                        $run = $host->run(...);

                        return $run(1, 2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'intersectionPropertyNextToAMixinWithoutIt' => [
                'code' => '<?php
                    final class EmptyTarget {}

                    /** @mixin EmptyTarget */
                    trait ForwardsCalls {}

                    class Host
                    {
                        use ForwardsCalls;
                    }

                    class HasValue
                    {
                        public int $value = 1;
                    }

                    /** @param Host&HasValue $host */
                    function read(Host $host): int
                    {
                        return $host->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPseudoMethodOfAnInterfaceWinsOverTheMixins' => [
                'code' => '<?php
                    final class Delegate
                    {
                        public static function foo(): string
                        {
                            return "";
                        }
                    }

                    /** @method static int foo() */
                    interface HasFoo {}

                    /** @mixin Delegate */
                    final class Host implements HasFoo
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = Host::foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfAMixinWithoutReturnTypeGoesThroughTheCallOfTheClass' => [
                'code' => '<?php
                    /** @method foo() */
                    final class Delegate
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Delegate */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughANonGenericMixinReturnsTheMixin' => [
                'code' => '<?php
                    class PendingRequest
                    {
                        public function withHeaders(): static
                        {
                            return $this;
                        }
                    }

                    /** @mixin PendingRequest */
                    final class Http
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    // guards that the call goes to the mixin
                    $a = Http::withHeaders();',
                'assertions' => [
                    '$a===' => 'PendingRequest',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughMixinKeepsAssertionsAndByRefWrites' => [
                'code' => '<?php
                    final class Asserter
                    {
                        /** @psalm-assert string $value */
                        public function assertString(mixed $value, int $index): void
                        {
                        }

                        /** @param-out int $out */
                        public function fill(mixed &$out): void
                        {
                            $out = 1;
                        }

                        /** @param-out null $out */
                        public function clear(mixed &$out): void { $out = null; }
                    }

                    /** @mixin Asserter */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    function getValue(): int|string
                    {
                        return 1;
                    }

                    $i = 0;
                    $a = getValue();
                    Host::assertString($a, $i++);
                    $y = "a";
                    Host::fill($y);
                    $z = "a";
                    Host::clear($z);',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => 'string',
                    '$y===' => 'int',
                    '$z===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughGenericMixinKeepsAssertionsAndByRefWrites' => [
                'code' => '<?php
                    /** @template T */
                    final class Asserter
                    {
                        /** @psalm-assert string $value */
                        public function assertString(mixed $value, int $index): void
                        {
                        }

                        /** @param-out int $out */
                        public function fill(mixed &$out): void
                        {
                            $out = 1;
                        }
                    }

                    /** @mixin Asserter<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Post extends Model {}

                    function getValue(): int|string
                    {
                        return 1;
                    }

                    $i = 0;
                    $a = getValue();
                    Post::assertString($a, $i++);
                    $y = "a";
                    Post::fill($y);',
                'assertions' => [
                    '$i===' => '1',
                    '$a===' => 'string',
                    '$y===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMixinAssertionIsLimitedToItsUnionTarget' => [
                'code' => '<?php
                    final class Asserter
                    {
                        /** @psalm-assert string $value */
                        public function check(mixed $value): void {}
                    }

                    /** @mixin Asserter */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Checker
                    {
                        public function check(mixed $value): void {}
                    }

                    /** @mixin Checker */
                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @return class-string<HostA>|class-string<HostB> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    $class = getHost();
                    $value = rand(0, 1) ? 1 : "a";
                    $class::check($value);',
                'assertions' => ['$value===' => "'a'|1"],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMixinAssertionIsLimitedToItsUnionTargetInConstructor' => [
                'code' => '<?php
                    final class Asserter
                    {
                        /** @psalm-assert string $value */
                        public function check(mixed $value): void {}
                    }

                    /** @mixin Asserter */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class Checker
                    {
                        public function check(mixed $value): void {}
                    }

                    /** @mixin Checker */
                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @return class-string<HostA>|class-string<HostB> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    final class Sub
                    {
                        public int $prop;

                        public function __construct()
                        {
                            $class = getHost();
                            $value = rand(0, 1) ? 1 : "a";
                            $class::check($value);
                            /** @psalm-check-type-exact $value = \'a\'|1 */
                            $this->prop = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'neverStaticMixinLeavesReturningUnionTargetReachable' => [
                'code' => '<?php
                    final class Stopper
                    {
                        public function run(): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class HostB
                    {
                        public static function run(): void {}
                    }

                    /** @return class-string<HostA>|class-string<HostB> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    $class = getHost();
                    $class::run();
                    $after = 1;',
                'assertions' => ['$after===' => '1'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'neverStaticMixinLeavesMagicCallUnionTargetReachable' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }

                    final class Stopper
                    {
                        public function run(mixed $x = null): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @return class-string<HostA>|class-string<HostB> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    $class = getHost();
                    $class::run();
                    $after = 1;',
                'assertions' => ['$after===' => '1'],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverStaticMixinLeavesMagicCallUnionTargetFirstReachable' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }

                    final class Stopper
                    {
                        public function run(mixed $x = null): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @return class-string<HostB>|class-string<HostA> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    $class = getHost();
                    $class::run();
                    $after = 1;',
                'assertions' => ['$after===' => '1'],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverStaticMixinLeavesPseudoMethodUnionTargetReachable' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }

                    final class Stopper
                    {
                        public function run(mixed $x = null): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @method static void run() */
                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @return class-string<HostA>|class-string<HostB> */
                    function getHost(): string
                    {
                        return rand(0, 1) ? HostA::class : HostB::class;
                    }

                    $class = getHost();
                    $class::run();
                    $after = 1;',
                'assertions' => ['$after===' => '1'],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverArgumentExitsWithNeverStaticMixinAndMagicCallTarget' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }

                    final class Stopper
                    {
                        public function run(mixed $x = null): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @param class-string<HostA>|class-string<HostB> $class */
                    function f(string $class): void {
                        $class::run(stop());
                        nonexistent_function();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverArgumentExitsWithMagicCallAndNeverStaticMixinTarget' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }

                    final class Stopper
                    {
                        public function run(mixed $x = null): never
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Stopper */
                    final class HostA
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    final class HostB
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @param class-string<HostB>|class-string<HostA> $class */
                    function f(string $class): void {
                        $class::run(stop());
                        nonexistent_function();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverArgumentExitsWithMissingUnionTarget' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }
                    final class A { public static function run(mixed $x): void {} }
                    final class C {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }
                    /** @param class-string<A>|class-string<C> $class */
                    function f(string $class): int {
                        $class::run(stop());
                        nonexistent_function();
                        return 3;
                    }',
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'neverArgumentExitsWithoutTheMethod' => [
                'code' => '<?php
                    function stop(): never { throw new RuntimeException(); }
                    final class C {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }
                    /** @method static void run(mixed $x) */
                    final class P {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }
                    function f(): int {
                        C::run(stop());
                        nonexistent_function();
                        return 3;
                    }
                    function g(): int {
                        P::run(stop());
                        nonexistent_function();
                        return 3;
                    }',
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'staticCallThroughAMixinIsTheInstanceCall' => [
                'code' => '<?php
                    /** @template TModel of Model */
                    final class Builder
                    {
                        /** @return TModel|null */
                        public function first(): ?Model
                        {
                            return null;
                        }
                    }

                    /** @mixin Builder<static> */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    class Customer extends Model {}

                    // guards that the static call is typed as the instance call; the leaked `&static` is the same as
                    // on master
                    $a = Customer::first();
                    $b = (new Customer())->first();',
                'assertions' => [
                    '$a===' => 'Customer&static|null',
                    '$b===' => 'Customer&static|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nearestMixinWinsForAStaticMethodOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public static function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near
                    {
                        public static function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = Host::foo();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'staticMethodOnlyOfTheDeeperOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public static function deepOnly(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near {}

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = Host::deepOnly();',
                'assertions' => [
                    '$a' => 'int',
                ],
            ],
            'nearestMixinWinsForAMethodOfNestedMixins' => [
                'code' => '<?php
                    final class Deep
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Deep
                     */
                    final class Near
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Near
                     */
                    final class Host {}

                    $a = (new Host())->foo();',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'staticMethodsOfSeveralMixins' => [
                'code' => '<?php
                    interface Mixin
                    {
                        public static function mix(): string;
                    }

                    interface OtherMixin
                    {
                        public static function otherMix(): int;
                    }

                    /**
                     * @mixin Mixin
                     * @mixin OtherMixin
                     */
                    class Bar {}

                    $a = Bar::mix();
                    $b = Bar::otherMix();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'mixinMethodChargesWhatCallDoes' => [
                'code' => '<?php
                    final class Connection {
                        public function send(string $data): int {
                            echo $data;
                            return 1;
                        }
                    }

                    /** @mixin Connection */
                    final class Wrapper {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
            ],
            'validSimpleAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                        public static function __callStatic(string $name, array $args) {}
                    }

                    class Provider {
                        public function getString() : string {
                            return "hello";
                        }

                        public function setInteger(int $i) : void {}

                        public static function getInt() : int {
                            return 5;
                        }
                    }

                    /** @mixin Provider */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getString();
                    $b = $child::getInt();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'anotherSimpleExample' => [
                'code' => '<?php
                    /**
                     * @mixin B
                     */
                    class A {
                        /** @var B */
                        private $b;

                        public function __construct() {
                            $this->b = new B();
                        }

                        public function c(string $s) : void {}

                        /**
                         * @param array<mixed> $arguments
                         * @return mixed
                         */
                        public function __call(string $method, array $arguments)
                        {
                            return $this->b->$method(...$arguments);
                        }
                    }

                    class B {
                        public function b(): void {
                            echo "b";
                        }

                        public function c(int $s) : void {}
                    }

                    $a = new A();
                    $a->b();',
            ],
            'allowConstructor' => [
                'code' => '<?php
                    abstract class AParent {
                        protected int $i;

                        public function __construct() {
                            $this->i = 1;
                        }
                    }

                    class M {
                        public function __construct() {}
                    }

                    /**
                     * @mixin M
                     */
                    class A extends AParent {}',
            ],
            'implicitMixin' => [
                'code' => '<?php
                    function foo(string $dir) : void {
                        $iterator = new \RecursiveIteratorIterator(
                            new \RecursiveDirectoryIterator($dir)
                        );

                        while ($iterator->valid()) {
                            if (!$iterator->isDot() && $iterator->isLink()) {}

                            $iterator->next();
                        }
                    }',
            ],
            'wrapCustomIterator' => [
                'code' => '<?php
                    /**
                     * @implements Iterator<1, 2>
                     */
                    class Subject implements Iterator {
                        /**
                         * the index method exists
                         *
                         * @param int $index
                         * @return bool
                         */
                        public function index($index) {
                            return true;
                        }

                        public function current() {
                            return 2;
                        }

                        public function next() {}

                        public function key() {
                            return 1;
                        }

                        public function valid() {
                            return false;
                        }

                        public function rewind() {}
                    }

                    $iter = new IteratorIterator(new Subject());
                    $b = $iter->index(0);',
                'assertions' => [
                    '$b' => 'bool',
                ],
            ],
            'templatedMixin' => [
                'code' => '<?php

                    /**
                     * @template T
                     */
                    abstract class Foo {
                        /** @return T */
                        abstract public function hi();
                    }

                    /**
                     * @mixin Foo<string>
                     */
                    class Bar {}

                    $bar = new Bar();
                    $b = $bar->hi();',
                'assertions' => [
                    '$b' => 'string',
                ],
            ],
            'templatedMixinSelf' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Animal {
                        /** @var T */
                        private $item;

                        /**
                         * @param T $item
                         */
                        public function __construct($item) {
                            $this->item = $item;
                        }

                        /**
                         * @return T
                         */
                        public function get() {
                            return $this->item;
                        }
                    }

                    /**
                     * @mixin Animal<self>
                     */
                    class Dog {
                        public function __construct() {}
                    }

                    function getDog(): Dog {
                        return (new Dog())->get();
                    }',
            ],
            'inheritPropertyAnnotations' => [
                'code' => '<?php
                    /**
                     * @property string $foo
                     */
                    class A {}

                    /**
                     * @mixin A
                     */
                    class B {
                        /** @return mixed */
                        public function __get(string $s) {
                            return 5;
                        }
                    }

                    function toArray(B $b) : string {
                        return $b->foo;
                    }',
            ],
            'inheritTemplatedMixinWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     * @psalm-consistent-constructor
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }

                        public function __callStatic(string $name, array $args) {
                            return (new static)->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress PropertyNotSetInConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    function test2() : FooGrandChild {
                        return FooGrandChild::type();
                    }

                    function test() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }',
            ],
            'inheritTemplatedMixinWithStaticAndFinalClass' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return self<T>
                         */
                        public function getMixin() {
                            return $this;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress MissingConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    /**
                    * @psalm-return Mixin<FooGrandChild>
                    */
                    function test() : Mixin {
                        return (new FooGrandChild)->getMixin();
                    }',
            ],
            'mixinParseWithTextAfter' => [
                'code' => '<?php
                    class M {}

                    /**
                     * @mixin M
                     * Hello
                     */
                    class C {}',
            ],
            'templatedMixinWithTemplateWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T as object
                     * @mixin T
                     */
                    class Builder {
                        private $t;

                        /** @param T $t */
                        public function __construct(object $t) {
                            $this->t = $t;
                        }

                        public function __call(string $method, array $parameters) {
                            /** @psalm-suppress MixedMethodCall */
                            return $this->t->$method($parameters);
                        }
                    }

                    /**
                     * @method self active()
                     */
                    class Model {
                        /**
                         * @return Builder<static>
                         */
                        public function query(): Builder {
                            return new Builder($this);
                        }

                        public function __call(string $method, array $parameters) {
                            if ($method === "active") {
                                return new Model();
                            }
                        }
                    }

                    /** @param Builder<Model> $b */
                    function foo(Builder $b) : Model {
                        return $b->active();
                    }',
            ],
            'multipleMixins' => [
                'code' => '<?php
                    class MixinA {
                        function a(): string { return "foo"; }
                    }

                    class MixinB {
                        function b(): int { return 0; }
                    }

                    /**
                     * @mixin MixinA
                     * @mixin MixinB
                     */
                    class Test {}

                    $test = new Test();

                    $a = $test->a();
                    $b = $test->b();',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'int',
                ],
            ],
            'inheritMultipleTemplatedMixinsWithStatic' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T
                     */
                    class OtherMixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function other() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @template T2 as string
                     * @mixin Mixin<T>
                     * @mixin OtherMixin<T2>
                     * @psalm-consistent-constructor
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        /** @var OtherMixin<T2> */
                        public object $otherObj;

                        public function __call(string $name, array $args) {
                            if ($name === "type") {
                                return $this->obj->$name(...$args);
                            }

                            return $this->otherObj->$name(...$args);
                        }

                        public function __callStatic(string $name, array $args) {
                            if ($name === "type") {
                                return (new static)->obj->$name(...$args);
                            }

                            return (new static)->otherObj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<static, string>
                     */
                    abstract class FooChild extends Foo{}

                    /**
                     * @psalm-suppress PropertyNotSetInConstructor
                     */
                    final class FooGrandChild extends FooChild {}

                    function test() : FooGrandChild {
                        return FooGrandChild::type();
                    }

                    function testStatic() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }

                    function other() : string {
                        return FooGrandChild::other();
                    }

                    function otherStatic() : string {
                        return (new FooGrandChild)->other();
                    }',
            ],
            'multipleMixinsWithSameMethod' => [
                'code' => '<?php

                    class Mix1
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    class Mix2
                    {
                        public function foo(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin Mix1
                     * @mixin Mix2
                     */
                    class Bar
                    {

                    }

                    $bar = new Bar();

                    $bar->foo();',
            ],
            'severalMixinsDeclaringTheSameMethodBindStaticToTheHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Labels
                     * @mixin Repository<static>
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Tag {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @mixin Repository<static> */
                    final class Comment {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    $p = (new Post)->first();
                    $t = (new Tag)->first();
                    $c = (new Comment)->first();',
                'assertions' => [
                    '$p===' => 'string',
                    '$t===' => 'Tag|null',
                    '$c===' => 'Comment|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'severalMixinsDeclaringTheSameMethodBindStaticToTheHostForAStaticCall' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }

                    $post = Post::first();',
                'assertions' => [
                    '$post===' => 'Post|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinCallDoesNotRebindTheTemplatedMixinOfTheMixinTarget' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /** @mixin Target */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /**
                     * @template T
                     * @mixin Repository<T>
                     */
                    final class Target {
                        public function foo(): void {}
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    (new Host)->foo();

                    /** @var Target<string> $target */
                    $target = new Target;
                    $r = $target->first();',
                'assertions' => [
                    '$r===' => 'null|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedShadowedMixinBindsStaticToTheChildHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    abstract class Model {
                        public function __call(string $name, array $args): mixed { return null; }
                        public static function __callStatic(string $name, array $args): mixed { return null; }
                    }

                    final class Child extends Model {}

                    $instance = (new Child)->first();
                    $static = Child::first();',
                'assertions' => [
                    '$instance===' => 'Child|null',
                    '$static===' => 'Child|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shadowedMixinCalledThroughThisBindsStaticToTheHost' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @mixin Repository<static>
                     * @mixin Labels
                     */
                    final class Post {
                        public function __call(string $name, array $args): mixed { return null; }

                        public function run(): void {
                            $r = $this->first();
                            /** @psalm-check-type-exact $r = Post|null */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shadowedMixinOfATemplatedHostBindsTheTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Repository {
                        /** @return T|null */
                        public function first(): mixed { return null; }
                    }

                    final class Labels {
                        public function first(): string { return ""; }
                    }

                    /**
                     * @template T
                     * @mixin Repository<T>
                     * @mixin Labels
                     */
                    final class Box {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var Box<int> $box */
                    $box = new Box;
                    $r = $box->first();',
                'assertions' => [
                    '$r===' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstOfSeveralTemplatedMixinsDeclaringTheMethodWins' => [
                'code' => '<?php
                    final class A {
                        public function foo(): int { return 1; }
                    }

                    final class B {
                        public function foo(): string { return ""; }
                    }

                    /**
                     * @template TA of object
                     * @template TB of object
                     * @mixin TA
                     * @mixin TB
                     */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var Host<A, B> $host */
                    $host = new Host;
                    $r = $host->foo();',
                'assertions' => [
                    '$r===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstOfSeveralTemplatedMixinsDeclaringTheMethodAsPseudoMethodWins' => [
                'code' => '<?php
                    /** @method int foo() */
                    final class PA {}

                    /** @method string foo() */
                    final class PB {}

                    final class RA {
                        public function foo(): int { return 1; }
                    }

                    /**
                     * @template TA of object
                     * @template TB of object
                     * @mixin TA
                     * @mixin TB
                     */
                    final class H {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    /** @var H<PA, PB> $h */
                    $h = new H;
                    $r = $h->foo();

                    /** @var H<RA, PB> $h2 */
                    $h2 = new H;
                    $r2 = $h2->foo();',
                'assertions' => [
                    '$r===' => 'int',
                    '$r2===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBindStatic' => [
                'code' => '<?php
                    /**
                     * @template-covariant TModel of Model
                     */
                    class QueryBuilder {
                        /**
                         * @return list<TModel>
                         */
                        public function getInner() {
                            return [];
                        }
                    }

                    /**
                     * @mixin QueryBuilder<static>
                     */
                    abstract class Model {}

                    class FooModel extends Model {}

                    $f = new FooModel();
                    $g = $f->getInner();',
                'assertions' => [
                    '$g' => 'list<FooModel>',
                ],
            ],
            'mixinInheritMagicMethods' => [
                'code' => '<?php
                    /**
                     * @method $this active()
                     */
                    class A {
                        public function __call(string $name, array $arguments) {}
                    }

                    /**
                     * @mixin A
                     */
                    class B {
                        public function __call(string $name, array $arguments) {}
                    }

                    $b = new B;
                    $c = $b->active();',
                'assertions' => [
                    '$c' => 'B',
                ],
            ],
            'nestedMixinResolvesTransitiveMethod' => [
                'code' => '<?php
                    namespace T;

                    class QueryB {
                        public function whereNull(string $c): static { return $this; }
                    }

                    /** @mixin \T\QueryB */
                    class EloquentB {}

                    /** @mixin \T\EloquentB */
                    class ClassHost {}

                    /** @mixin \T\EloquentB */
                    interface IfaceContract {}

                    function direct(EloquentB $q): void   { $q->whereNull("x"); }
                    function viaClass(ClassHost $q): void { $q->whereNull("x"); }
                    function viaIface(IfaceContract $q): void { $q->whereNull("x"); }',
            ],
            'nestedMixinResolvesReturnType' => [
                'code' => '<?php
                    namespace T;

                    class Base {
                        public function value(): int { return 1; }
                    }

                    /** @mixin \T\Base */
                    class Middle {}

                    /** @mixin \T\Middle */
                    class Top {}

                    $top = new Top();
                    $result = $top->value();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinDirectShadowsTransitive' => [
                'code' => '<?php
                    namespace T;

                    class Deep {
                        public function foo(): int { return 1; }
                    }

                    /** @mixin \T\Deep */
                    class Near {
                        public function foo(): string { return ""; }
                    }

                    /** @mixin \T\Near */
                    class Host {}

                    $host = new Host();
                    $result = $host->foo();',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'mutualMixinsDoNotRecurseInfinitely' => [
                'code' => '<?php
                    namespace T;

                    /** @mixin \T\Pong */
                    class Ping {
                        public function ping(): void {}
                    }

                    /** @mixin \T\Ping */
                    class Pong {
                        public function pong(): void {}
                    }

                    function test(Ping $p): void {
                        $p->ping();
                        $p->pong();
                    }',
            ],
            'nestedMixinStaticCall' => [
                'code' => '<?php
                    namespace T;

                    class StaticBase {
                        public static function make(): int { return 1; }
                    }

                    /** @mixin \T\StaticBase */
                    class StaticMiddle {}

                    /** @mixin \T\StaticMiddle */
                    class StaticTop {}

                    $result = StaticTop::make();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinPropertyFetch' => [
                'code' => '<?php
                    namespace T;

                    class PropBase {
                        public int $count = 0;
                    }

                    /** @mixin \T\PropBase */
                    class PropMiddle {}

                    /** @mixin \T\PropMiddle */
                    class PropTop {}

                    $top = new PropTop();
                    $result = $top->count;',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'templatedMixinPropertyFetchViaThisInSubclass' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {
                        public function title(): string {
                            $result = $this->headline;
                            /** @psalm-check-type-exact $result = string */
                            return $result;
                        }
                    }',
            ],
            'templatedMixinPropertyFetchViaGenericReceiver' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @param Wrapper<Post> $w */
                    function test(Wrapper $w): string {
                        $result = $w->headline;
                        /** @psalm-check-type-exact $result = string */
                        return $result;
                    }',
            ],
            'templatedMixinPropertyFetchViaSubclassReceiver' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    function test(PostWrapper $w): string {
                        $result = $w->headline;
                        /** @psalm-check-type-exact $result = string */
                        return $result;
                    }',
            ],
            'templatedMixinUnresolvedKeepsIntersectionFallback' => [
                'code' => '<?php
                    namespace T;

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    class HasProp {
                        public int $views = 0;
                    }

                    /** @param Host&HasProp $x */
                    function test(Host $x): int {
                        return $x->views;
                    }',
            ],
            'templatedMixinResolvedWithoutMatchKeepsIntersectionFallback' => [
                'code' => '<?php
                    namespace T;

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    class EmptyTarget {}

                    class HasProp {
                        public int $views = 0;
                    }

                    /** @param Host<EmptyTarget>&HasProp $x */
                    function test(Host $x): int {
                        return $x->views;
                    }',
            ],
            'ownMixinOfTheChildWinsOverTheTemplatedMixinOfTheParentForAProperty' => [
                'code' => '<?php
                    namespace T;

                    class ParentTarget {
                        public int $views = 0;
                    }

                    class LocalTarget {
                        public string $views = "";
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    class Host {}

                    /**
                     * @extends Host<ParentTarget>
                     * @mixin LocalTarget
                     */
                    class Child extends Host {}

                    $child = new Child();
                    $result = $child->views;',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'templatedMixinPropertyFetchRealProperty' => [
                'code' => '<?php
                    namespace T;

                    class Post {
                        public int $views = 0;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {}

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    $w = new PostWrapper();
                    $result = $w->views;',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinDiamondResolvesSharedTarget' => [
                'code' => '<?php
                    namespace T;

                    class Shared {
                        public function shared(): int { return 1; }
                    }

                    /** @mixin \T\Shared */
                    class LeftArm {}

                    /** @mixin \T\Shared */
                    class RightArm {}

                    /**
                     * @mixin \T\LeftArm
                     * @mixin \T\RightArm
                     */
                    class Diamond {}

                    $d = new Diamond();
                    $result = $d->shared();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinTargetInheritsMixinFromParent' => [
                'code' => '<?php
                    namespace T;

                    class GrandChildMethods {
                        public function deep(): int { return 1; }
                    }

                    /** @mixin \T\GrandChildMethods */
                    class MixinParent {}

                    class MixinChild extends MixinParent {}

                    /** @mixin \T\MixinChild */
                    class HostDeclaredFirst {}

                    $host = new HostDeclaredFirst();
                    $result = $host->deep();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinOfTheFirstSiblingWins' => [
                'code' => '<?php
                    namespace T;

                    class SibTargetA { public function val(): int { return 1; } }
                    class SibTargetB { public function val(): string { return ""; } }

                    /** @mixin \T\SibTargetA */
                    class SibLeft {}

                    /** @mixin \T\SibTargetB */
                    class SibRight {}

                    /**
                     * @mixin \T\SibLeft
                     * @mixin \T\SibRight
                     */
                    class SibHost {}

                    $host = new SibHost();
                    $result = $host->val();',
                'assertions' => [
                    '$result===' => 'int',
                ],
            ],
            'nestedMixinPseudoMethodViaMagicCall' => [
                'code' => '<?php
                    namespace T;

                    /** @method string pseudo() */
                    class PseudoBase {
                        public function __call(string $n, array $a) {}
                    }

                    /** @mixin \T\PseudoBase */
                    class PseudoMiddle {}

                    /** @mixin \T\PseudoMiddle */
                    class PseudoTop {
                        public function __call(string $n, array $a) {}
                    }

                    $result = (new PseudoTop())->pseudo();',
                'assertions' => [
                    '$result===' => 'string',
                ],
            ],
            'PHP81-firstClassCallableStaticCallForwardedThroughMixin' => [
                'code' => '<?php
                    class Builder {
                        public function has(string $relation): self { return $this; }
                    }

                    /** @mixin Builder */
                    class Model {
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new Builder())->$name(...$args);
                        }
                    }

                    $has = Model::has(...);',
                'assertions' => [
                    '$has' => 'Closure[impure](string):Builder',
                ],
            ],
            'mixinMissingMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /** @mixin Inner */
                    final class Outer
                    {
                        public function __call(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(Outer $o, ?DateTimeImmutable $d): void
                    {
                        $o->missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'unsealedMixinMissingMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /**
                     * @mixin Inner
                     * @psalm-no-seal-methods
                     */
                    final class Outer
                    {
                        public function __call(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(Outer $o, ?DateTimeImmutable $d): void
                    {
                        $o->missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'mixinMissingStaticMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Inner {}

                    /** @mixin Inner */
                    final class Outer
                    {
                        public static function __callStatic(string $name, array $arguments): mixed
                        {
                            return [$name, $arguments];
                        }
                    }

                    function f(?DateTimeImmutable $d): void
                    {
                        Outer::missing($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'selfAndStaticInTheMixinOfATraitMeanTheClassUsingIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Builder
                    {
                        /** @return T */
                        public function first(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    abstract class Model {}

                    /** @template T of Model */
                    final class ModelBuilder
                    {
                        /** @return T */
                        public function firstModel(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /** @mixin Builder<self> */
                    trait HasSelfBuilder {}

                    /** @mixin ModelBuilder<static> */
                    trait HasModelBuilder {}

                    final class Document
                    {
                        use HasSelfBuilder;
                    }

                    final class Customer extends Model
                    {
                        use HasModelBuilder;
                    }

                    $a = (new Document())->first();
                    $b = (new Customer())->firstModel();',
                'assertions' => [
                    '$a===' => 'Document',
                    '$b===' => 'Customer',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericTraitMixinIsLookedUpWithOtherTemplateArguments' => [
                'code' => '<?php
                    final class EmptyReader {}

                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-covariant W of object
                     * @mixin W
                     */
                    final class Box {}

                    /**
                     * @template-covariant V of object
                     * @mixin Box<V>
                     */
                    trait HasBox {}

                    /**
                     * @template-covariant U of object
                     */
                    class TraitWrapper
                    {
                        /** @use HasBox<U> */
                        use HasBox;
                    }

                    /**
                     * @template T of TraitWrapper<EmptyReader>
                     * @mixin T
                     * @mixin TraitWrapper<Reader>
                     */
                    final class TraitHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var TraitHost<TraitWrapper<EmptyReader>> $trait_host */
                    $trait_host = new TraitHost();
                    $from_trait = $trait_host->read();',
                'assertions' => [
                    '$from_trait===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'starProjectedMixinIsLookedUpWithConcreteTemplateArgument' => [
                'code' => '<?php
                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-contravariant P of object
                     * @mixin P
                     */
                    final class Pair {}

                    /**
                     * @template W of object
                     * @mixin W
                     */
                    final class Box {}

                    /**
                     * @template U of Reader
                     * @mixin Box<Pair<U>>
                     */
                    final class StarWrapper {}

                    /**
                     * @mixin StarWrapper<*>
                     * @mixin StarWrapper<Reader>
                     */
                    final class StarHost
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $from_star = (new StarHost())->read();',
                'assertions' => [
                    '$from_star===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'sharedTraitStaticBindingIsPreservedOnGenericHost' => [
                'code' => '<?php
                    /** @template TModel */
                    final class Builder
                    {
                        /** @return TModel */
                        public function first(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Builder<static> */
                    trait HasBuilder {}

                    final class ChildB
                    {
                        use HasBuilder;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template T
                     * @mixin ChildB
                     */
                    final class ChildA
                    {
                        use HasBuilder;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var ChildA<int> $host */
                    $host = new ChildA();
                    $a = $host->first();',
                'assertions' => [
                    '$a===' => 'ChildA<int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'genericClassWithTraitSelfMixinPreservesTemplateArguments' => [
                'code' => '<?php
                    /** @template V */
                    final class Box
                    {
                        /** @return V */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @template U
                     * @mixin Box<U>
                     */
                    abstract class Base {}

                    /** @mixin self */
                    trait SelfTrait {}

                    /**
                     * @template U
                     * @extends Base<U>
                     */
                    final class Host extends Base
                    {
                        use SelfTrait;

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template U
                     * @extends Base<U>
                     */
                    abstract class TraitBase extends Base
                    {
                        use SelfTrait;
                    }

                    /**
                     * @template U
                     * @extends TraitBase<U>
                     */
                    final class SubHost extends TraitBase
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var Host<int> $host */
                    $host = new Host();
                    $a = $host->get();

                    /** @var SubHost<string> $sub */
                    $sub = new SubHost();
                    $b = $sub->get();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfAMixinUnreachableWithoutMagicMethodsDoesNotHideALaterMixin' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     * @property string $bar
                     */
                    final class Magic
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    final class Real
                    {
                        public int $bar = 1;

                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /** @template T */
                    final class Builder
                    {
                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Magic
                     * @mixin Real
                     */
                    final class Host {}

                    /**
                     * @mixin Magic
                     * @mixin Builder<static>
                     */
                    class StaticHost
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = (new Host())->bar;
                    $c = StaticHost::foo();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfTheFirstMixinWinsWhenTheClassHasMagicMethods' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     * @property string $bar
                     */
                    final class Magic
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    final class Real
                    {
                        public int $bar = 1;

                        public function foo(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @mixin Magic
                     * @mixin Real
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Host())->foo();
                    $b = (new Host())->bar;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinNamingAClassAlias' => [
                'code' => '<?php
                    final class Real
                    {
                        public function real(): int
                        {
                            return 1;
                        }
                    }

                    final class Other
                    {
                        public function other(): string
                        {
                            return "";
                        }
                    }

                    class_alias(Real::class, "Aliased");

                    /** @mixin Other */
                    abstract class ParentHost {}

                    /** @mixin Aliased */
                    final class Host extends ParentHost {}

                    $a = (new Host())->real();
                    $b = (new Host())->other();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
            ],
            'mixinDeclaredFirstWinsBetweenANamedAndATemplatedMixin' => [
                'code' => '<?php
                    final class Target
                    {
                        public int $p = 1;

                        public function m(): int
                        {
                            return 1;
                        }
                    }

                    final class Named
                    {
                        public string $p = "";

                        public function m(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @mixin Named
                     * @mixin T
                     */
                    final class NamedFirst {}

                    /**
                     * @template T
                     * @mixin T
                     * @mixin Named
                     */
                    final class TemplatedFirst {}

                    /** @return NamedFirst<Target> */
                    function namedFirst(): NamedFirst
                    {
                        throw new Exception();
                    }

                    /** @return TemplatedFirst<Target> */
                    function templatedFirst(): TemplatedFirst
                    {
                        throw new Exception();
                    }

                    $a = namedFirst()->m();
                    $b = namedFirst()->p;
                    $c = templatedFirst()->m();
                    $d = templatedFirst()->p;',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                    '$c===' => 'int',
                    '$d===' => 'int',
                ],
            ],
            'inheritedPseudoMethodWinsOverTheOwnMixinOfTheClass' => [
                'code' => '<?php
                    final class QueryBuilder
                    {
                        public function find(): self
                        {
                            return $this;
                        }
                    }

                    /** @method string find() */
                    abstract class Model
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin QueryBuilder */
                    final class Post extends Model {}

                    /** @method int find() */
                    interface HasFind {}

                    /** @mixin QueryBuilder */
                    final class Comment implements HasFind
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $a = (new Post())->find();
                    $b = (new Comment())->find();',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfTheGenericMixinOfAnInterface' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @property-read Expectation<TValue> $not
                     */
                    final class Expectation
                    {
                        /** @var TValue */
                        public mixed $value;

                        /** @param TValue $value */
                        public function __construct(mixed $value)
                        {
                            $this->value = $value;
                        }

                        public function __get(string $name): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Expectation<string> */
                    interface StringExpectation {}

                    function f(StringExpectation $e): void
                    {
                        $not = $e->not;
                        $value = $e->value;
                        /** @psalm-check-type-exact $not = Expectation<string> */
                        /** @psalm-check-type-exact $value = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBoundToAnIntersectionReachesTheMembersOfEachClass' => [
                'code' => '<?php
                    class A
                    {
                        public int $count = 0;

                        public function a(): int
                        {
                            return 1;
                        }

                        public static function make(): int
                        {
                            return 1;
                        }
                    }

                    /** @template V */
                    interface Box
                    {
                        /** @return V */
                        public function get(): mixed;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }

                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return $args;
                        }

                        public function __get(string $name): mixed
                        {
                            return $name;
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    interface HostInterface {}

                    /**
                     * @param Host<A&Box<string>> $class_first
                     * @param Host<Box<string>&A> $class_last
                     * @param Host<object{foo: int}&A> $shape_first
                     * @param Host<iterable<int>&A> $iterable_first
                     * @param HostInterface<A&Box<string>> $interface
                     * @param class-string<Host<Box<string>&A>> $class_string
                     */
                    function f(
                        Host $class_first,
                        Host $class_last,
                        Host $shape_first,
                        Host $iterable_first,
                        HostInterface $interface,
                        string $class_string,
                    ): void {
                        $a1 = $class_first->a();
                        $get1 = $class_first->get();
                        $count1 = $class_first->count;
                        $a2 = $class_last->a();
                        $get2 = $class_last->get();
                        $count2 = $class_last->count;
                        $a3 = $interface->a();
                        $a4 = $shape_first->a();
                        $count4 = $shape_first->count;
                        $a5 = $iterable_first->a();
                        $get3 = $interface->get();
                        $make = $class_string::make();
                        /** @psalm-check-type-exact $a1 = int */
                        /** @psalm-check-type-exact $get1 = string */
                        /** @psalm-check-type-exact $count1 = int */
                        /** @psalm-check-type-exact $a2 = int */
                        /** @psalm-check-type-exact $get2 = string */
                        /** @psalm-check-type-exact $count2 = int */
                        /** @psalm-check-type-exact $a3 = int */
                        /** @psalm-check-type-exact $a4 = int */
                        /** @psalm-check-type-exact $count4 = int */
                        /** @psalm-check-type-exact $a5 = int */
                        /** @psalm-check-type-exact $get3 = string */
                        /** @psalm-check-type-exact $make = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memberOfAnIntersectionATemplatedMixinIsBoundToWinsOverTheMixinsOfItsClasses' => [
                'code' => '<?php
                    final class Deep
                    {
                        public function read(): string
                        {
                            return "";
                        }

                        public function deep(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Deep */
                    class A {}

                    interface B
                    {
                        public function read(): int;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }
                    }

                    /** @param Host<A&B> $host */
                    function f(Host $host): void
                    {
                        $read = $host->read();
                        $deep = $host->deep();
                        /** @psalm-check-type-exact $read = int */
                        /** @psalm-check-type-exact $deep = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBoundToATemplateIsLookedUpThroughTheBoundOfThatTemplate' => [
                'code' => '<?php
                    class Reader
                    {
                        public int $count = 0;

                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    interface Tagged
                    {
                        public function tag(): string;
                    }

                    final class Other
                    {
                        public string $count = "";

                        public function read(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }

                        public function __get(string $name): mixed
                        {
                            return $name;
                        }
                    }

                    /**
                     * @template U of Reader
                     * @template V of U
                     * @template W of Reader&Tagged
                     * @template Y of object{foo: int}&Reader
                     * @param Host<U> $u
                     * @param Host<V> $v
                     * @param Host<W> $w
                     * @param Host<U&Tagged> $x
                     * @param Host<Y> $y
                     */
                    function f(Host $u, Host $v, Host $w, Host $x, Host $y): void
                    {
                        $read_u = $u->read();
                        $count_u = $u->count;
                        $read_v = $v->read();
                        $read_w = $w->read();
                        $tag_w = $w->tag();
                        $read_x = $x->read();
                        $tag_x = $x->tag();
                        $read_y = $y->read();
                        /** @psalm-check-type-exact $read_u = int */
                        /** @psalm-check-type-exact $count_u = int */
                        /** @psalm-check-type-exact $read_v = int */
                        /** @psalm-check-type-exact $read_w = int */
                        /** @psalm-check-type-exact $tag_w = string */
                        /** @psalm-check-type-exact $read_x = int */
                        /** @psalm-check-type-exact $tag_x = string */
                        /** @psalm-check-type-exact $read_y = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinOfThisIsLookedUpThroughTheBoundOfTheTemplate' => [
                'code' => '<?php
                    class Reader
                    {
                        public int $count = 0;

                        public function read(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class Other
                    {
                        public function read(string $id): string
                        {
                            return $id;
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }

                        public function __get(string $name): mixed
                        {
                            return $name;
                        }

                        public function readAll(): int
                        {
                            return $this->read(42) + $this->count;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interfaceHasTheMixinsOfTheInterfacesItExtends' => [
                'code' => '<?php
                    /**
                     * @template TValue
                     * @property-read TValue $magic
                     * @method TValue pseudo()
                     */
                    final class Expectation
                    {
                        /** @var TValue */
                        public mixed $value;

                        /** @param TValue $value */
                        public function __construct(mixed $value)
                        {
                            $this->value = $value;
                        }

                        /** @return TValue */
                        public function get(): mixed
                        {
                            return $this->value;
                        }

                        public function __call(string $name, array $args): mixed
                        {
                            return $this->value;
                        }

                        public function __get(string $name): mixed
                        {
                            return $this->value;
                        }
                    }

                    final class Near
                    {
                        public function near(): int
                        {
                            return 1;
                        }
                    }

                    final class Far
                    {
                        public function near(): string
                        {
                            return "";
                        }

                        public function far(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @mixin Expectation<T>
                     * @mixin Far
                     */
                    interface Base {}

                    /**
                     * @template U
                     * @extends Base<list<U>>
                     * @mixin Near
                     */
                    interface Middle extends Base {}

                    /** @extends Middle<int> */
                    interface Child extends Middle, Countable {}

                    function f(Child $child): void
                    {
                        $get = $child->get();
                        $pseudo = $child->pseudo();
                        $value = $child->value;
                        $magic = $child->magic;
                        $near = $child->near();
                        $far = $child->far();
                        /** @psalm-check-type-exact $get = list<int> */
                        /** @psalm-check-type-exact $pseudo = list<int> */
                        /** @psalm-check-type-exact $value = list<int> */
                        /** @psalm-check-type-exact $magic = list<int> */
                        /** @psalm-check-type-exact $near = int */
                        /** @psalm-check-type-exact $far = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfTheMixinOfAnInterface' => [
                'code' => '<?php
                    /** @method int bar() */
                    class WithBar
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin WithBar */
                    interface HasBar {}

                    function f(HasBar $object): int
                    {
                        $result = $object->bar();
                        /** @psalm-check-type-exact $result = int */
                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'interfacePseudoMethodOfTheMixinOfAnInterface' => [
                'code' => '<?php
                    /** @method int bar() */
                    interface DeclaresBar {}

                    class WithBar implements DeclaresBar
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin WithBar */
                    interface HasBar {}

                    function f(HasBar $object): int
                    {
                        $result = $object->bar();
                        /** @psalm-check-type-exact $result = int */
                        return $result;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMemberOfAnInterfacesMixinWithoutMagicMethodsDoesNotHideALaterMixin' => [
                'code' => '<?php
                    /**
                     * @method int bar()
                     * @property int $p
                     */
                    final class NoMagic {}

                    final class Real
                    {
                        public string $p = "";

                        public function bar(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @mixin NoMagic
                     * @mixin Real
                     */
                    interface HasBar {}

                    function f(HasBar $object): void
                    {
                        $a = $object->bar();
                        $b = $object->p;
                        /** @psalm-check-type-exact $a = string */
                        /** @psalm-check-type-exact $b = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedMethodOfTheClassIsHiddenByItsMixinPseudoMethodThroughMagicCall' => [
                'code' => '<?php
                    /** @method Registrar prefix(string $prefix) */
                    class Registrar
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new Registrar())->$method(...$parameters);
                        }

                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $registrar = $router->prefix("{locale}");
                        /** @psalm-check-type-exact $registrar = Registrar */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privateMethodOfTheClassIsHiddenByTheRealMethodOfItsMixinThroughMagicCall' => [
                'code' => '<?php
                    final class RouteRegistrar
                    {
                        public function prefix(string $prefix): int
                        {
                            return strlen($prefix);
                        }
                    }

                    /** @mixin RouteRegistrar */
                    final class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new RouteRegistrar())->$method(...$parameters);
                        }

                        private function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $length = $router->prefix("{locale}");
                        /** @psalm-check-type-exact $length = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedMethodOfTheClassStaysCalledFromInsideTheClassWithItsMixin' => [
                'code' => '<?php
                    /** @method Registrar prefix(string $prefix) */
                    class Registrar
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    class Router
                    {
                        public function __call(string $method, array $parameters): mixed
                        {
                            return (new Registrar())->$method(...$parameters);
                        }

                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }

                        public function group(): string
                        {
                            $prefix = $this->prefix("api");
                            /** @psalm-check-type-exact $prefix = string */

                            return $prefix;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedStaticMethodOfTheClassIsHiddenByTheStaticMethodOfItsMixinThroughMagicCallStatic' => [
                'code' => '<?php
                    final class RouteRegistrar
                    {
                        public static function prefix(string $prefix): int
                        {
                            return strlen($prefix);
                        }
                    }

                    /** @mixin RouteRegistrar */
                    final class Router
                    {
                        public static function __callStatic(string $method, array $parameters): mixed
                        {
                            return RouteRegistrar::$method(...$parameters);
                        }

                        protected static function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(): void
                    {
                        $length = Router::prefix("{locale}");
                        /** @psalm-check-type-exact $length = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cycleOfGenericMixinsEnds' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @mixin Right<T>
                     */
                    final class Left {}

                    /**
                     * @template T
                     * @mixin Left<T>
                     */
                    final class Right
                    {
                        /** @return T */
                        public function get(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /** @param Left<int> $left */
                    function f(Left $left): int
                    {
                        return $left->get();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinResolvingToItsOwnClassIsFollowedThroughTheTypeArgument' => [
                'code' => '<?php
                    final class Reader
                    {
                        public int $count = 1;

                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-covariant U of object
                     * @mixin U
                     */
                    final class Wrapper {}

                    /**
                     * @template-covariant U of object
                     * @mixin U
                     */
                    abstract class Base {}

                    /**
                     * @template-covariant V of object
                     * @extends Base<V>
                     */
                    final class Child extends Base {}

                    /** @mixin Wrapper<Wrapper<Reader>> */
                    final class Host {}

                    /**
                     * @param Wrapper<Wrapper<Wrapper<Wrapper<Wrapper<Wrapper<Wrapper<Wrapper<Wrapper<Reader>>>>>>>>> $deep
                     * @param Child<Child<Reader>> $child
                     */
                    function f(Wrapper $deep, Child $child, Host $host): void
                    {
                        $b = $deep->read();
                        /** @psalm-check-type-exact $b = int */
                        $c = $deep->count;
                        /** @psalm-check-type-exact $c = int */
                        $d = $child->read();
                        /** @psalm-check-type-exact $d = int */
                        $e = $host->read();
                        /** @psalm-check-type-exact $e = int */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedGenericMixinIsFollowedAfterATemplatedMixinReachedItsClassWithOtherTypeArguments' => [
                'code' => '<?php
                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-covariant U of object
                     * @mixin U
                     */
                    final class Box {}

                    /**
                     * @template-covariant T of object
                     * @mixin T
                     * @mixin Box<Reader>
                     */
                    final class Wrapper {}

                    /** @param Wrapper<Wrapper<Box<stdClass>>> $w */
                    function f(Wrapper $w): int
                    {
                        return $w->read();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBoundToAnAncestorOfTheReceiverIsSkipped' => [
                'code' => '<?php
                    class Ancestor
                    {
                        protected function read(): int
                        {
                            return 1;
                        }
                    }

                    final class Delegate
                    {
                        public function read(): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     * @mixin Delegate
                     */
                    final class Child extends Ancestor
                    {
                        /** @param list<mixed> $a */
                        public function __call(string $n, array $a): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Child<Ancestor> $c */
                    function f(Child $c): string
                    {
                        return $c->read();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cyclicGrowingGenericMixinTerminatesAndFallsThroughToLaterMixin' => [
                'code' => '<?php
                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin SelfCycle<SelfCycle<T>>
                     */
                    final class SelfCycle {}

                    /**
                     * @template T
                     * @mixin MutualB<MutualA<T>>
                     */
                    final class MutualA {}

                    /**
                     * @template T
                     * @mixin MutualA<MutualB<T>>
                     */
                    final class MutualB {}

                    /**
                     * @mixin SelfCycle<int>
                     * @mixin MutualA<string>
                     * @mixin Reader
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $result = (new Host())->read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cyclicGrowingGenericMixinOfARecursiveTypeAlias' => [
                'code' => '<?php
                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     */
                    final class Box {}

                    /**
                     * @template T
                     * @mixin SelfCycle<SelfCycle<T>>
                     */
                    final class SelfCycle {}

                    /**
                     * @psalm-type Nested = null|Box<Nested>
                     * @mixin SelfCycle<Nested>
                     * @mixin Reader
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $r = (new Host())->read();',
                'assertions' => [
                    '$r===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cyclicBareMixinToGenericHostPreservesTemplateArguments' => [
                'code' => '<?php
                    /** @template V */
                    final class Box
                    {
                        /** @return V */
                        public function get(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin Host */
                    final class Companion {}

                    /**
                     * @template T
                     * @mixin Companion
                     * @mixin Box<T>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template U
                     * @mixin Box<U>
                     */
                    abstract class Base {}

                    /** @mixin Base */
                    final class BaseCompanion {}

                    /**
                     * @template U
                     * @extends Base<U>
                     * @mixin BaseCompanion
                     */
                    final class SubHost extends Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var Host<int> $host */
                    $host = new Host();
                    $a = $host->get();

                    /** @var SubHost<string> $sub */
                    $sub = new SubHost();
                    $b = $sub->get();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringKeepsTheTemplateParamsOfTheClassForItsGenericMixin' => [
                'code' => '<?php
                    /** @template M */
                    final class Builder
                    {
                        /** @return M */
                        public function read(): mixed
                        {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template X
                     * @template Y
                     * @mixin Builder<X>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<int, string>> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringBindsTheTemplatedMixinOfTheClass' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }

                        public static function make(): float
                        {
                            return 1.0;
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<Builder>> $class */
                    $class = Host::class;
                    $read = $class::read();
                    $make = $class::make();',
                'assertions' => [
                    '$read===' => 'int',
                    '$make===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnTheClassOfAnObjectBindsTheTemplatedMixinOfTheClass' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Host<Builder> $host */
                    function viaGetClass(Host $host): int
                    {
                        $class = get_class($host);
                        return $class::read();
                    }

                    /**
                     * @template T of Host<Builder>
                     * @param T $host
                     */
                    function viaTemplate(Host $host): int
                    {
                        return $host::read();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringOfATemplateBindsTheTemplatedMixinOfItsBound' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template T of Host<Builder>
                     * @param class-string<T> $class
                     */
                    function viaClassString(string $class): int
                    {
                        return $class::read();
                    }

                    /**
                     * @template T of Host<Builder>
                     * @param T $host
                     */
                    function viaTemplateGetClass(Host $host): int
                    {
                        $class = get_class($host);
                        return $class::read();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithoutTemplateParamsReachesTheMixinOfTheClass' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T of Builder
                     * @mixin T
                     */
                    final class TemplatedHost
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Builder */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<TemplatedHost> $templated_class */
                    $templated_class = TemplatedHost::class;
                    $templated_read = $templated_class::read();
                    /** @var class-string<Host> $class */
                    $class = Host::class;
                    $read = $class::read();',
                'assertions' => [
                    '$templated_read===' => 'int',
                    '$read===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAnIntersectionClassStringIsTheCallOfTheClass' => [
                'code' => '<?php
                    /** @mixin Other */
                    interface Tag {}

                    final class Other
                    {
                        public function read(string $value): int
                        {
                            return 1;
                        }
                    }

                    /** @template T */
                    final class Builder
                    {
                        /**
                         * @param T $value
                         * @return T
                         */
                        public function read(mixed $value): mixed
                        {
                            return $value;
                        }
                    }

                    /** @mixin Builder<string> */
                    final class Host implements Tag
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host&Tag> $class */
                    $class = Host::class;
                    $result = $class::read("ok");',
                'assertions' => [
                    '$result===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAnIntersectionClassStringReachesTheMixinOfTheClassDeclaringTheMethod' => [
                'code' => '<?php
                    interface Tag {}

                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    /** @mixin Box<int> */
                    final class Host implements Tag
                    {
                        protected static function read(): string
                        {
                            return "hidden";
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /** @var class-string<Tag&Host> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithTemplateParamsOutsideTheMixinBoundReachesTheBound' => [
                'code' => '<?php
                    interface Tagged {}

                    class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    final class A extends Reader implements Tagged {}

                    final class B extends Reader implements Tagged {}

                    /**
                     * @template T of Reader
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var class-string<Host<A|B>> $union */
                    $union = Host::class;
                    $from_union = $union::read();

                    /** @var class-string<Host<Tagged&Reader>> $intersection */
                    $intersection = Host::class;
                    $from_intersection = $intersection::read();

                    /**
                     * @template U of Reader
                     * @param class-string<Host<U>> $class
                     */
                    function read(string $class): int
                    {
                        return $class::read();
                    }',
                'assertions' => [
                    '$from_union===' => 'int',
                    '$from_intersection===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithAUnionTemplateParamKeepsTheOrderOfTheMixins' => [
                'code' => '<?php
                    class Reader
                    {
                        public function read(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class A extends Reader {}

                    final class B extends Reader {}

                    final class Other
                    {
                        public function read(string $id): string
                        {
                            return $id;
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return (new A())->read(42);
                        }
                    }

                    /** @var class-string<Host<A|B>> $class */
                    $class = Host::class;
                    $result = $class::read(42);',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceCallAndPropertyFetchWithTemplateParamsOutsideTheMixinBoundKeepTheOrderOfTheMixins' => [
                'code' => '<?php
                    interface Tagged {}

                    class Reader
                    {
                        public int $count = 0;

                        public function read(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class A extends Reader implements Tagged {}

                    final class B extends Reader implements Tagged {}

                    final class Other
                    {
                        public string $count = "";

                        public function read(string $id): string
                        {
                            return $id;
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        public function __get(string $name): mixed
                        {
                            return null;
                        }
                    }

                    /** @param Host<A|B> $host */
                    function fromUnion(Host $host): int
                    {
                        return $host->read(42) + $host->count;
                    }

                    /** @param Host<Tagged&Reader> $host */
                    function fromIntersection(Host $host): int
                    {
                        return $host->read(42) + $host->count;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callsThroughATemplateMixinBoundedByAnotherTemplateKeepTheOrderOfTheMixins' => [
                'code' => '<?php
                    interface Tagged
                    {
                        public static function tag(int $id): int;
                    }

                    class Reader
                    {
                        public static function read(int $id): int
                        {
                            return $id;
                        }

                        public function load(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class A extends Reader implements Tagged
                    {
                        public static function tag(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class B extends Reader implements Tagged
                    {
                        public static function tag(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class Other
                    {
                        public static function read(string $id): string
                        {
                            return $id;
                        }

                        public static function tag(string $id): string
                        {
                            return $id;
                        }

                        public function load(string $id): string
                        {
                            return $id;
                        }
                    }

                    abstract class Magic
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template U of Reader
                     * @template T of U
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host extends Magic {}

                    /**
                     * @template U of Reader
                     * @template T of U&Tagged
                     * @mixin T
                     * @mixin Other
                     */
                    final class TaggedHost extends Magic {}

                    /** @param class-string<Host<A|B, A|B>> $class */
                    function fromStatic(string $class): int
                    {
                        return $class::read(42);
                    }

                    /** @param Host<A|B, A|B> $host */
                    function fromInstance(Host $host): int
                    {
                        return $host->load(42) + $host->read(42);
                    }

                    /** @param class-string<TaggedHost<A|B, A|B>> $class */
                    function fromStaticOfAnIntersection(string $class): int
                    {
                        return $class::read(42) + $class::tag(42);
                    }

                    /** @param TaggedHost<A|B, A|B> $host */
                    function fromInstanceOfAnIntersection(TaggedHost $host): int
                    {
                        return $host->load(42) + $host->tag(42);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOnThisOfAHostWithATemplateMixinKeepsTheOrderOfTheMixins' => [
                'code' => '<?php
                    class Reader
                    {
                        public function read(int $id): int
                        {
                            return $id;
                        }
                    }

                    final class Other
                    {
                        public function read(string $id): string
                        {
                            return $id;
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin T
                     * @mixin Other
                     */
                    final class Host
                    {
                        public function readFirst(): int
                        {
                            return $this->read(42);
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'mixinBoundNamingAnotherTemplateIsBoundForTheReceiver' => [
                'code' => '<?php
                    /** @template V */
                    abstract class Coll
                    {
                        /** @return V */
                        abstract public function first(): mixed;
                    }

                    /** @extends Coll<int> */
                    final class IntColl extends Coll
                    {
                        public function first(): int
                        {
                            return 1;
                        }
                    }

                    /** @extends Coll<int> */
                    final class IntColl2 extends Coll
                    {
                        public function first(): int
                        {
                            return 2;
                        }
                    }

                    /**
                     * @template V
                     * @template T of Coll<V>
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }

                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @var Host<int, IntColl|IntColl2> $host */
                    $host = new Host();
                    $from_instance = $host->first();

                    /** @var class-string<Host<int, IntColl|IntColl2>> $class */
                    $class = Host::class;
                    $from_static = $class::first();',
                'assertions' => [
                    '$from_instance===' => 'int',
                    '$from_static===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughAGenericMixinReachesTheMethodTheStaticLookupFound' => [
                'code' => '<?php
                    class Base {}

                    /** @method string read() */
                    final class Extra extends Base {}

                    /** @template T */
                    final class Box
                    {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        public function read(): mixed
                        {
                            return $this->value;
                        }
                    }

                    /**
                     * @template T of Base
                     * @mixin T
                     * @mixin Box<int>
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return (new Box(42))->read();
                        }

                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "instance";
                        }
                    }

                    /** @var class-string<Host<Extra>> $class */
                    $class = Host::class;
                    $result = $class::read();',
                'assertions' => [
                    '$result===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAClassStringWithAUnionTemplateParamReachesANestedTemplatedMixinThroughItsBound' => [
                'code' => '<?php
                    class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    final class A extends Reader {}

                    final class B extends Reader {}

                    /**
                     * @template-covariant U of Reader
                     * @mixin U
                     */
                    final class Wrapper {}

                    trait ForwardRead
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return (new Reader())->read();
                        }
                    }

                    /**
                     * @template T of Reader
                     * @mixin Wrapper<T>
                     */
                    final class GenericHost
                    {
                        use ForwardRead;
                    }

                    /**
                     * @template T of Wrapper<Reader>
                     * @mixin T
                     */
                    final class TemplateHost
                    {
                        use ForwardRead;
                    }

                    /** @var class-string<GenericHost<A|B>> $generic */
                    $generic = GenericHost::class;
                    $through_wrapper = $generic::read();

                    /** @var class-string<TemplateHost<Wrapper<A|B>>> $template */
                    $template = TemplateHost::class;
                    $through_template = $template::read();',
                'assertions' => [
                    '$through_wrapper===' => 'int',
                    '$through_template===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallThroughAGenericMixinOnAnIntersectionKeepsTheMixinOfTheOtherMember' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    final class Narrow
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Narrow */
                    interface NarrowReader {}

                    /** @mixin Box<int|string> */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int|string
                        {
                            return 1;
                        }
                    }

                    /** @param Host&NarrowReader $host */
                    function read(Host $host): int
                    {
                        return $host::read();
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
            'staticCallOnAClassStringOfATemplateDoesNotReachWhatTheMixinLacks' => [
                'code' => '<?php
                    final class Builder
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /**
                     * @template T of Host<Builder>
                     * @param class-string<T> $class
                     */
                    function missing(string $class): void
                    {
                        $class::write();
                    }',
                'error_message' => 'UndefinedMagicMethod - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:29:25 - Magic method Host::write does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnAUnionOfClassStringsIsNotOnlyTheLastMixin' => [
                'code' => '<?php
                    final class IntMixin {
                        public function read(): int {
                            return 1;
                        }
                    }

                    final class StringMixin {
                        public function read(): string {
                            return "a";
                        }
                    }

                    /** @mixin IntMixin */
                    final class A {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new IntMixin())->read();
                        }
                    }

                    /** @mixin StringMixin */
                    final class B {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return (new StringMixin())->read();
                        }
                    }

                    /** @param class-string<A>|class-string<B> $class */
                    function read(string $class): string {
                        return $class::read();
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'inaccessiblePropertyOfAClassWithGetterAndNoMixinIsStillReported' => [
                'code' => '<?php
                    final class Host {
                        private int $secret = 1;

                        public function __get(string $name): string {
                            return "";
                        }
                    }

                    $host = new Host();
                    $secret = $host->secret;',
                'error_message' => 'InaccessibleProperty',
            ],
            'propertyThatCannotBeReadOnTheMixinIsNotDocumentedForTheGetter' => [
                'code' => '<?php
                    class Builder {
                        protected string $from = "";
                    }

                    /** @mixin Builder */
                    final class Car {
                        public function __get(string $name): string {
                            return $name;
                        }
                    }

                    $car = new Car();
                    echo $car->from;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'undefinedMixinOfATrait' => [
                'code' => '<?php
                    /** @mixin Missing */
                    trait ForwardsCalls {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'undefinedMixinOfAnInterface' => [
                'code' => '<?php
                    /** @mixin Missing */
                    interface ForwardsCalls {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'mixinOfATraitNamingStaticIsCheckedForTheClassUsingIt' => [
                'code' => '<?php
                    abstract class Model {}

                    /** @template T of Model */
                    final class ModelBuilder {}

                    /** @mixin ModelBuilder<static> */
                    trait HasModelBuilder {}

                    final class NotAModel
                    {
                        use HasModelBuilder;
                    }',
                'error_message' => 'InvalidTemplateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:33',
            ],
            'mixinCallDoesNotSuppressTheMixinCheckOfTheMixinTarget' => [
                'code' => '<?php
                    /** @mixin Target */
                    final class Host {
                        public function __call(string $name, array $args): mixed { return null; }
                    }

                    function call(Host $host): void {
                        $host->foo();
                    }

                    /** @mixin Missing */
                    class Target {
                        public function foo(): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfNoneOfSeveralMixins' => [
                'code' => '<?php
                    interface Mixin
                    {
                        public static function mix(): void;
                    }

                    interface OtherMixin
                    {
                        public static function otherMix(): void;
                    }

                    /**
                     * @mixin Mixin
                     * @mixin OtherMixin
                     */
                    class Bar {}

                    Bar::missing();',
                'error_message' => 'UndefinedMethod',
            ],
            'protectedMethodOfAClassWithoutMagicCallIsNotForwardedToTheMixin' => [
                'code' => '<?php
                    final class Registrar
                    {
                        public function prefix(string $prefix): Registrar
                        {
                            return $this;
                        }
                    }

                    /** @mixin Registrar */
                    final class Router
                    {
                        protected function prefix(string $uri): string
                        {
                            return $uri;
                        }
                    }

                    function register(Router $router): void
                    {
                        $router->prefix("{locale}");
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'argumentOfAnInterfacePseudoMethodOfAMixinIsChecked' => [
                'code' => '<?php
                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    final class Mixin implements Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    (new Host())->run("first", 2);',
                'error_message' => 'InvalidArgument',
            ],
            'closureGivenToAMixinMethodWhoseParamTakesNoMixinIsInvalid' => [
                'code' => '<?php
                    class Builder {
                        /** @param Closure(static): mixed $callback */
                        public function where(Closure $callback): void {}
                    }

                    /** @mixin Builder */
                    class Relation {
                        /** @return mixed */
                        public function __call(string $name, array $arguments) {
                            return null;
                        }
                    }

                    class User {
                        public function run(Relation $relation): void {
                            $relation->where(fn(User $user): int => 1);
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:46 - Argument 1 of Builder::where expects Closure[impure](Builder&static):mixed, but Closure[pure](User):1 provided',
            ],
            'mixinMethodChargesTheCallOfTheClassUsingTheMixin' => [
                'code' => '<?php
                    final class Connection {
                        /** @psalm-pure */
                        public function send(string $data): int {
                            return strlen($data);
                        }
                    }

                    /** @mixin Connection */
                    final class Wrapper {
                        public function __call(string $name, array $args): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'templatedMixinMethodChargesTheCallOfTheClassUsingTheMixin' => [
                'code' => '<?php
                    final class Connection {
                        /** @psalm-pure */
                        public function send(string $data): int {
                            return strlen($data);
                        }
                    }

                    /**
                     * @template T
                     * @mixin T
                     */
                    final class Wrapper {
                        public function __call(string $name, array $args): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /**
                     * @param Wrapper<Connection> $wrapper
                     * @psalm-pure
                     */
                    function send(Wrapper $wrapper): int {
                        return $wrapper->send("x");
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'undefinedMixinClass' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}',
                'error_message' => 'UndefinedDocblockClass',
            ],
            'undefinedMixinClassWithPropertyFetch' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo;',
                'error_message' => 'UndefinedPropertyFetch',
            ],
            'undefinedMixinClassWithPropertyFetch_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @property string $baz
                     * @mixin B
                     */
                    class A {
                        public function __get(string $name): string {
                            return "";
                        }
                    }

                    (new A)->foo;',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'templatedMixinPropertyFetchMissingOnResolvedMixin' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class Post {
                        public function __get(string $name): string { return ""; }
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {}

                    function test(PostWrapper $w): void {
                        echo $w->missing;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'templatedMixinPropertyFetchMissingOnResolvedMixinViaThis' => [
                'code' => '<?php
                    namespace T;

                    class Post {
                        public int $views = 0;
                    }

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {}

                    /** @extends Wrapper<Post> */
                    final class PostWrapper extends Wrapper {
                        public function test(): void {
                            echo $this->missing;
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'templatedMixinPropertyFetchUnionIsNotPicked' => [
                'code' => '<?php
                    namespace T;

                    /** @property string $headline */
                    class A {
                        public function __get(string $name): string { return ""; }
                    }

                    class B {}

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    abstract class Wrapper {
                        public function __get(string $name): int { return 0; }
                    }

                    /** @extends Wrapper<A|B> */
                    final class AorBWrapper extends Wrapper {}

                    function test(AorBWrapper $w): void {
                        echo $w->headline;
                    }',
                'error_message' => 'UndefinedMagicPropertyFetch',
            ],
            'methodOfNoClassOfTheIntersectionATemplatedMixinIsBoundTo' => [
                'code' => '<?php
                    interface A {}

                    interface B {}

                    /**
                     * @template T of object
                     * @mixin T
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }
                    }

                    /** @param Host<A&B> $host */
                    function f(Host $host): void
                    {
                        $host->missing();
                    }',
                'error_message' => 'UndefinedMagicMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'templatedMixinBoundToATemplateWhoseBoundIsTheClassEnds' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @mixin T
                     */
                    final class Host
                    {
                        public function __call(string $name, array $args): mixed
                        {
                            return $args;
                        }
                    }

                    /**
                     * @template U of Host<Host<U>>
                     * @param Host<U> $host
                     */
                    function f(Host $host): void
                    {
                        $host->missing();
                    }',
                'error_message' => 'UndefinedMagicMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'mixinCallbackIsAClass' => [
                'code' => '<?php
                    /** @mixin callback */
                    class A {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 - Docblock-defined class, interface or enum named callback does not exist',
            ],
            'mixinBooleanIsAClass' => [
                'code' => '<?php
                    /** @mixin Boolean */
                    class A {}',
                'error_message' => 'UndefinedDocblockClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 - Docblock-defined class, interface or enum named Boolean does not exist',
            ],
            'undefinedMixinClassWithPropertyAssignment' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo = "bar";',
                'error_message' => 'UndefinedPropertyAssignment',
            ],
            'undefinedMixinClassWithPropertyAssignment_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @property string $baz
                     * @mixin B
                     */
                    class A {
                        public function __set(string $name, string $value) {}
                    }

                    (new A)->foo = "bar";',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => ['UndefinedMagicPropertyAssignment'],
            ],
            'templatedMixinsOfTheSameClassWithGrowingTypeArgumentsEnd' => [
                'code' => '<?php
                    /**
                     * @template-covariant U of object
                     * @mixin U
                     */
                    abstract class Base {}

                    /**
                     * @template T of object
                     * @extends Base<Grow<Grow<T>>>
                     */
                    final class Grow extends Base {}

                    /** @param Grow<stdClass> $g */
                    function f(Grow $g): void
                    {
                        $g->missing();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:29',
            ],
            'undefinedMixinClassWithMethodCall' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    (new A)->foo();',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedMixinClassWithMethodCall_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @method baz()
                     * @mixin B
                     */
                    class A {
                        public function __call(string $name, array $arguments) {}
                    }

                    (new A)->foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'undefinedMixinClassWithStaticMethodCall' => [
                'code' => '<?php
                    /** @mixin B */
                    class A {}

                    A::foo();',
                'error_message' => 'UndefinedMethod',
            ],
            'undefinedMixinClassWithStaticMethodCall_WithMagicMethod' => [
                'code' => '<?php
                    /**
                     * @method baz()
                     * @mixin B
                     */
                    class A {
                        public static function __callStatic(string $name, array $arguments) {}
                    }

                    A::foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'inheritTemplatedMixinWithSelf' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Mixin {
                        /**
                         * @psalm-var T
                         */
                        private $var;

                        /**
                         * @psalm-param T $var
                         */
                        public function __construct ($var) {
                            $this->var = $var;
                        }

                        /**
                         * @psalm-return T
                         */
                        public function type() {
                            return $this->var;
                        }
                    }

                    /**
                     * @template T as object
                     * @mixin Mixin<T>
                     */
                    abstract class Foo {
                        /** @var Mixin<T> */
                        public object $obj;

                        public function __call(string $name, array $args) {
                            return $this->obj->$name(...$args);
                        }
                    }

                    /**
                     * @extends Foo<self>
                     */
                    abstract class FooChild extends Foo{}

                    final class FooGrandChild extends FooChild {}

                    function test() : FooGrandChild {
                        return (new FooGrandChild)->type();
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'mixinStaticCallShouldNotPolluteContext' => [
                'code' => '<?php
                    /**
                     * @template T
                     */
                    class Foo
                    {
                        public function foobar(): void {}
                    }

                    /**
                     * @template T
                     * @mixin Foo<T>
                     */
                    class Bar
                    {
                        public function baz(): self
                        {
                            self::foobar();
                            return $__tmp_mixin_var__;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'unparseableMixinTypeIsAnIssue' => [
                'code' => '<?php
                    /** @mixin Foo< */
                    class A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:27 -'
                    . ' No generic params provided for type in docblock for A',
            ],
            'staticCallOnAClassStringOfATemplateWithSeveralClassesIsNotTypedByTheFirstOne' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    /**
                     * @template X
                     * @mixin Box<X>
                     */
                    final class A
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    final class B
                    {
                        public static function read(): string
                        {
                            return "b";
                        }
                    }

                    /**
                     * @template T of A<int>|B
                     * @param class-string<T> $class
                     */
                    function read(string $class): int
                    {
                        return $class::read();
                    }',
                'error_message' => 'MixedReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnATemplateObjectWithSeveralClassesIsNotTypedByTheFirstOne' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box
                    {
                        /** @return T */
                        abstract public function read(): mixed;
                    }

                    /**
                     * @template X
                     * @mixin Box<X>
                     */
                    final class A
                    {
                        /** @param list<mixed> $args */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    final class B
                    {
                        public static function read(): string
                        {
                            return "b";
                        }
                    }

                    /**
                     * @template T of A<int>|B
                     * @param T $object
                     */
                    function read(object $object): int
                    {
                        return $object::read();
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'starProjectedMixinAloneDoesNotResolveTarget' => [
                'code' => '<?php
                    final class Reader
                    {
                        public function read(): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @template-contravariant P of object
                     * @mixin P
                     */
                    final class Pair {}

                    /**
                     * @template W of object
                     * @mixin W
                     */
                    final class Box {}

                    /**
                     * @template U of Reader
                     * @mixin Box<Pair<U>>
                     */
                    final class StarWrapper {}

                    /**
                     * @mixin StarWrapper<*>
                     */
                    final class StarOnlyHost {}

                    (new StarOnlyHost())->read();',
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'genericAncestorWithSameTemplateArgumentsWithoutFallbackSkipsAncestor' => [
                'code' => '<?php
                    /** @template T */
                    class Ancestor
                    {
                        /** @return T */
                        protected function read(): mixed
                        {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @extends Ancestor<int>
                     * @mixin Ancestor<int>
                     */
                    final class Child extends Ancestor
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    function readFromChild(Child $child): int
                    {
                        return $child->read();
                    }',
                'error_message' => 'UndefinedMagicMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
        ];
    }

    public function testTransitiveMixinIsNotCheckedAtHostDeclaration(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace T;

                /** @mixin \T\Mid */
                class Host {}

                /** @mixin \T\Deep */
                class Mid {}

                /** @deprecated */
                class Deep {
                    public function deep(): void {}
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $deprecated_class_lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'DeprecatedClass') {
                $deprecated_class_lines[] = $issue->line_from;
            }
        }

        // Only Mid names the deprecated class; Host merely reaches it through Mid.
        $this->assertSame([8], $deprecated_class_lines);
    }

    public function testInvalidMixinTypeDoesNotDiscardTheNextMixin(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Provider
                {
                    public function hello(): string
                    {
                        return "hello";
                    }
                }

                /**
                 * @mixin Foo<
                 * @mixin Provider
                 */
                final class Host {}

                function greet(Host $host): string
                {
                    return $host->hello();
                }',
        );
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type;
        }

        $this->assertSame(['InvalidDocblock'], $issue_types);
    }

    public function testUnparseableMixinAloneBehavesLikeNoMixin(): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                /** @mixin Foo< */
                final class A {}',
        );
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type;
        }

        $this->assertSame(['InvalidDocblock'], $issue_types);
    }

    public function testProvidersOfTheClassWinOverItsMixinForAMethodHiddenByMagicCall(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(MethodParamsProviderEvent $event): ?array => $event->getMethodNameLowercase() === 'scope'
                ? [new FunctionLikeParameter('id', false, Type::getInt(), Type::getInt())]
                : null,
        );

        $this->assertSame(
            ['InvalidScalarArgument on line 29'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        protected function scope(string $id): string
                        {
                            return $id;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public function __call(string $name, array $arguments)
                        {
                            return null;
                        }

                        protected function scope(string $id): string
                        {
                            return $id;
                        }
                    }

                    function f(Host $host): void
                    {
                        $int = $host->scope(1);
                        /** @psalm-check-type-exact $int = int */
                        $host->scope("a");
                    }',
            ),
        );
    }

    public function testReturnTypeProviderOfTheClassWinsOverItsMixinForAStaticMethodHiddenByMagicCallStatic(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    protected static function scope(): string
                    {
                        return "";
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected static function scope(): string
                    {
                        return "";
                    }
                }

                $int = Host::scope();
                /** @psalm-check-type-exact $int = int */',
        );
    }

    public function testReturnTypeProviderOfTheClassIsAskedOnceForAMethodHiddenByMagicCall(): void
    {
        $calls = [];
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static function (MethodReturnTypeProviderEvent $event) use (&$calls): Union {
                $calls[] = $event->getMethodNameLowercase() . ' on line ' . $event->getStmt()->getLine();

                return Type::getInt();
            },
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(): string
                    {
                        return "";
                    }

                    public static function staticScope(): string
                    {
                        return "";
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): string
                    {
                        return "";
                    }

                    protected static function staticScope(): string
                    {
                        return "";
                    }
                }

                function f(Host $host): void
                {
                    $host->scope();
                    Host::staticScope();
                }',
        );

        $this->assertSame(['scope on line 43', 'staticscope on line 44'], $calls);
    }

    public function testOnlyAParamsProviderGivesTheParamsOfAMethodHiddenByMagicCall(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getInt(),
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(string $id): string
                    {
                        return $id;
                    }

                    public static function staticScope(string $id): string
                    {
                        return $id;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(int $id): string
                    {
                        return (string) $id;
                    }

                    protected static function staticScope(int $id): string
                    {
                        return (string) $id;
                    }

                    private function none(): void
                    {
                    }
                }

                function f(Host $host): void
                {
                    $int = $host->scope("key");
                    /** @psalm-check-type-exact $int = int */
                    $static_int = Host::staticScope("key");
                    /** @psalm-check-type-exact $static_int = int */
                    $none = $host->none(1);
                    /** @psalm-check-type-exact $none = int */
                }',
        );
    }

    public function testCallTypedByAReturnTypeProviderNeedsWhatMagicCallDoes(): void
    {
        $this->registerProvidersTypingEveryMethod();

        $this->assertSame(
            ['ImpureMethodCall on line 46', 'ImpureMethodCall on line 52', 'ImpureMethodCall on line 58'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        public function scope(): int
                        {
                            return 1;
                        }

                        public static function staticScope(): int
                        {
                            return 1;
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public function __call(string $name, array $arguments)
                        {
                            echo $name;
                            return null;
                        }

                        /** @return mixed */
                        public static function __callStatic(string $name, array $arguments)
                        {
                            echo $name;
                            return null;
                        }

                        protected function scope(): int
                        {
                            return 1;
                        }

                        protected static function staticScope(): int
                        {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function hidden(Host $host): int
                    {
                        return $host->scope();
                    }

                    /** @psalm-pure */
                    function hiddenStatic(): int
                    {
                        return Host::staticScope();
                    }

                    /** @psalm-pure */
                    function missing(Host $host): int
                    {
                        return $host->other();
                    }',
            ),
        );
    }

    public function testCallTypedByAReturnTypeProviderThroughAMutationFreeMagicCallStaysPure(): void
    {
        $this->registerProvidersTypingEveryMethod();

        $this->analyzeCode(
            '<?php
                final class Host
                {
                    /**
                     * @return mixed
                     * @psalm-mutation-free
                     */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): int
                    {
                        return 1;
                    }
                }

                /** @psalm-pure */
                function hidden(Host $host): int
                {
                    return $host->scope() + $host->other();
                }',
        );
    }

    public function testMixinStillTypesAHiddenMethodWhenTheReturnTypeProviderOfTheClassDoesNotAnswer(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'other'
                ? Type::getInt()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Mixin
                {
                    public function scope(): float
                    {
                        return 1.0;
                    }

                    public static function staticScope(): float
                    {
                        return 1.0;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public function __call(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    protected function scope(): string
                    {
                        return "";
                    }

                    protected static function staticScope(): string
                    {
                        return "";
                    }
                }

                function f(Host $host): void
                {
                    $float = $host->scope();
                    /** @psalm-check-type-exact $float = float */
                    $static_float = Host::staticScope();
                    /** @psalm-check-type-exact $static_float = float */
                }',
        );
    }

    public function testStaticCallOfAMixinMethodTypedByTheProviderOfTheClassTakesTheArgumentsOfTheMixinMethod(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'scope'
                ? Type::getInt()
                : null,
        );

        $this->assertSame(
            ['TooManyArguments on line 20'],
            $this->getIssues(
                '<?php
                    final class Mixin
                    {
                        public function scope(): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Mixin */
                    final class Host
                    {
                        /** @return mixed */
                        public static function __callStatic(string $name, array $arguments)
                        {
                            return null;
                        }
                    }

                    $int = Host::scope(1);
                    /** @psalm-check-type-exact $int = int */',
            ),
        );
    }

    public function testProviderOfTheClassTypesAStaticCallOfAMixinMethodWithTheTypesOfItsArguments(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === 'read'
                ? $event->getSource()->getNodeTypeProvider()->getType($event->getCallArgs()[0]->value)
                    ?? Type::getObject()
                : null,
        );

        $this->analyzeCode(
            '<?php
                final class Payload {}

                final class Mixin
                {
                    public function read(object $value): object
                    {
                        return $value;
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /** @return mixed */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }
                }

                $payload = Host::read(new Payload());
                /** @psalm-check-type-exact $payload = Payload */',
        );
    }

    public function testProviderOfTheClassIsNotAskedForTheMagicMethodOfItsMixin(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(MethodReturnTypeProviderEvent $event): ?Union => $event->getMethodNameLowercase() === '__call'
                ? Type::getString()
                : null,
        );

        $this->analyzeCode(
            '<?php
                /** @psalm-no-seal-methods */
                final class Mixin
                {
                    private function read(): int
                    {
                        return 1;
                    }

                    /** @param list<mixed> $arguments */
                    public function __call(string $name, array $arguments): int
                    {
                        return $this->read();
                    }
                }

                /** @mixin Mixin */
                final class Host
                {
                    /**
                     * @param list<mixed> $arguments
                     * @return mixed
                     */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }

                    /** @param list<mixed> $arguments */
                    public function __call(string $name, array $arguments): string
                    {
                        return "host";
                    }
                }

                $value = Host::read();
                /** @psalm-check-type-exact $value = int */',
        );
    }

    public function testStaticCallOfGetCodeThroughAnExceptionMixinIsAnInt(): void
    {
        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): ?Union => null,
        );

        $this->analyzeCode(
            '<?php
                final class Failure extends Exception {}

                /** @mixin Failure */
                final class Host
                {
                    /**
                     * @param list<mixed> $arguments
                     * @return mixed
                     */
                    public static function __callStatic(string $name, array $arguments)
                    {
                        return null;
                    }
                }

                $value = Host::getCode();
                /** @psalm-check-type-exact $value = int */',
        );
    }

    private function registerProvidersTypingEveryMethod(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->methods->return_type_provider->registerClosure(
            'Host',
            static fn(): Union => Type::getInt(),
        );
        $codebase->methods->params_provider->registerClosure(
            'Host',
            static fn(): array => [],
        );
    }

    private function analyzeCode(string $code): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * @return list<string>
     */
    private function getIssues(string $code): array
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $issue_types = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            $issue_types[] = $issue->type . ' on line ' . $issue->line_from;
        }

        return $issue_types;
    }
}

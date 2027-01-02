<?php

declare(strict_types=1);

namespace Psalm\Tests;

use ErrorException;
use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Storage\MethodStorage;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use Psalm\Type;

use function restore_error_handler;
use function set_error_handler;

use const DIRECTORY_SEPARATOR;

final class MagicMethodAnnotationTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testPhpDocMethodWhenUndefined(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method string getString()
                 * @method  void setInteger(int $integer)
                 * @method setString(int $integer)
                 * @method  getBool(string $foo) : bool
                 * @method (string|int)[] getArray()
                 * @method (callable() : string) getCallable()
                 */
                class Child {}

                $child = new Child();

                $a = $child->getString();
                $child->setInteger(4);
                /** @psalm-suppress MixedAssignment */
                $b = $child->setString(5);
                $c = $child->getBool("hello");
                $d = $child->getArray();
                $e = $child->getCallable();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocMethodWhenUndefinedWithStatic(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method static string getString()
                 * @method static void setInteger(int $integer)
                 * @method static mixed setString(int $integer)
                 * @method static bool getBool(string $foo)
                 * @method static (string|int)[] getArray()
                 * @method static (callable() : string) getCallable()
                 */
                class Child {}

                $a = Child::getString();
                Child::setInteger(4);
                /** @psalm-suppress MixedAssignment */
                $b = Child::setString(5);
                $c = Child::getBool("hello");
                $d = Child::getArray();
                $e = Child::getCallable();',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPhpDocMethodWhenTemplated(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @template T */
                class A {
                    /** @return ?T */
                    public function find() {
                        return null;
                    }
                }

                /** @psalm-suppress MissingTemplateParam */
                class B extends A {}

                class Obj {}

                /**
                 * @method Obj|null find()
                 */
                class C extends B {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSelfInPhpDocMethodOfATraitWithoutMagicCall(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method self me()
                 */
                trait Tags {}

                class Item {
                    use Tags;
                }

                final class SmallItem extends Item {}

                $me = (new SmallItem())->me();
                /** @psalm-check-type-exact $me = Item */;',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAnnotationWithoutCallConfig(): void
    {
        $this->expectExceptionMessage('UndefinedMethod');
        $this->expectException(CodeException::class);
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method string getString()
                 */
                class Child {}

                $child = new Child();

                $child->getString();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testAnnotationWithoutCallConfigWithStatic(): void
    {
        $this->expectExceptionMessage('UndefinedMethod');
        $this->expectException(CodeException::class);
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = false;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method static string getString()
                 */
                class Child {}

                Child::getString();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testAnnotationWithoutCallConfigWithExtends(): void
    {
        $this->expectExceptionMessage('UndefinedMethod');
        $this->expectException(CodeException::class);
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class MyParent {}
                /**
                 * @method string getString()
                 */
                class Child extends MyParent {}

                $child = new Child();

                $child->getString();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testAnnotationWithoutCallConfigWithExtendsWithStatic(): void
    {
        $this->expectExceptionMessage('UndefinedMethod');
        $this->expectException(CodeException::class);
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = false;

        $this->addFile(
            'somefile.php',
            '<?php
                class MyParent {}
                /**
                 * @method static string getString()
                 */
                class Child extends MyParent {}

                Child::getString();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testOverrideParentClassReturnType(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class ParentClass {
                    public static function getMe() : self {
                        return new self();
                    }
                }

                /**
                 * @method getMe() : Child
                 */
                class Child extends ParentClass {}

                $child = Child::getMe();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('Child', (string) $context->vars_in_scope['$child']);
    }

    public function testOverrideExceptionMethodReturn(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method int getCode()
                 */
                class MyException extends Exception {}

                function foo(MyException $e): int {
                    return $e->getCode();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testOverridePdoExceptionMethodReturn(): void
    {
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method int getCode()
                 */
                class MyException extends PDOException {}

                function foo(MyException $e): int {
                    return $e->getCode();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testPseudoMethodOfAStubbedParentOverridesItsInheritedMethod(): void
    {
        $this->addFile(
            'Base.php',
            '<?php
                class Base {
                    public function foo(): int|string {
                        return 1;
                    }
                }',
        );

        $this->addStubFile(
            'base.phpstub',
            '<?php
                /** @method int foo() */
                class Base {
                    public function foo(): int|string {}
                }',
        );

        $this->addFile(
            'somefile.php',
            '<?php
                class Child extends Base {}

                $foo = (new Child)->foo();',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('int', (string) $context->vars_in_scope['$foo']);
    }

    public function testPseudoMethodOfAStubbedParentReplacesTheOneOfTheOverriddenClass(): void
    {
        $this->addFile(
            'Base.php',
            '<?php
                /** @method static int foo() */
                class Base {
                    public static function __callStatic(string $name, array $args) {
                        return null;
                    }
                }',
        );

        $this->addStubFile(
            'base.phpstub',
            '<?php
                /** @method static string foo() */
                class Base {}',
        );

        $this->addFile(
            'somefile.php',
            '<?php
                class Child extends Base {}

                $foo = Child::foo();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('string', (string) $context->vars_in_scope['$foo']);
    }

    public function testPseudoMethodsOfAStubAreNotOverloadsOfThoseOfTheClassItStubs(): void
    {
        $this->addFile(
            'Base.php',
            '<?php
                /**
                 * @method static int foo()
                 * @method int bar()
                 */
                class Base {
                    public static function __callStatic(string $name, array $args) {
                        return null;
                    }

                    public function __call(string $name, array $args) {
                        return null;
                    }
                }',
        );

        $this->addStubFile(
            'base.phpstub',
            '<?php
                /**
                 * @method static string foo()
                 * @method string bar()
                 */
                class Base {}',
        );

        $this->addFile(
            'somefile.php',
            '<?php
                $foo = Base::foo();
                $bar = (new Base)->bar();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('string', (string) $context->vars_in_scope['$foo']);
        $this->assertSame('string', (string) $context->vars_in_scope['$bar']);
    }

    public function testClassInheritsSealsClearedByAPlugin(): void
    {
        $hook = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $storage = $event->getStorage();
                if ($storage->name === 'Child') {
                    $storage->sealed_methods = null;
                    $storage->sealed_properties = null;
                }
            }
        };
        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @psalm-no-seal-methods
                 * @psalm-no-seal-properties
                 */
                class Base {}

                /**
                 * @psalm-seal-methods
                 * @psalm-seal-properties
                 */
                trait SealedTrait {}

                /**
                 * @psalm-seal-methods
                 * @psalm-seal-properties
                 */
                class Child extends Base {
                    use SealedTrait;
                }',
        );

        $codebase->scanFiles();

        $storage = $codebase->classlike_storage_provider->get('Child');
        self::assertSame([false, false], [$storage->sealed_methods, $storage->sealed_properties]);
    }

    public function testPseudoMethodAPluginAddsWithoutDeclaringIdIsInherited(): void
    {
        $hook = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $storage = $event->getStorage();

                if ($storage->name === 'Base') {
                    $method_storage = new MethodStorage();
                    $method_storage->cased_name = 'foo';
                    $method_storage->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;
                    $method_storage->return_type = Type::getString();
                    $storage->pseudo_methods['foo'] = $method_storage;
                }
            }
        };
        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class Base {
                    public function __call(string $name, array $args) {
                        return null;
                    }
                }

                class Child extends Base {}

                $foo = (new Child)->foo();',
        );

        $context = new Context();

        // as the CLI does, so that reading the missing id fails the test
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new ErrorException($errstr, 0, $errno);
        });

        try {
            $this->analyzeFile('somefile.php', $context);
        } finally {
            restore_error_handler();
        }

        $this->assertSame('string', (string) $context->vars_in_scope['$foo']);
    }

    public function testPseudoMethodsAPluginAddsWithoutDeclaringIdAreCallable(): void
    {
        $hook = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $storage = $event->getStorage();

                if ($storage->name === 'Magic') {
                    $method_storage = new MethodStorage();
                    $method_storage->cased_name = 'foo';
                    $method_storage->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;
                    $method_storage->return_type = Type::getInt();
                    $storage->pseudo_methods['foo'] = $method_storage;

                    $static_method_storage = clone $method_storage;
                    $static_method_storage->cased_name = 'bar';
                    $static_method_storage->is_static = true;
                    $storage->pseudo_static_methods['bar'] = $static_method_storage;
                }
            }
        };
        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class Magic {
                    public function __call(string $name, array $args): int {
                        return 1;
                    }

                    public static function __callStatic(string $name, array $args): int {
                        return 1;
                    }
                }

                /** @return callable(): int */
                function ofObject(Magic $magic): callable {
                    return [$magic, "foo"];
                }

                /** @return callable(): int */
                function ofClass(): callable {
                    return [Magic::class, "bar"];
                }

                $closure = Closure::fromCallable([new Magic(), "foo"]);',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('Closure[impure]():int', $context->vars_in_scope['$closure']->getId());
    }

    public function testPseudoMethodAPluginAddsWithoutDeclaringIdYieldsToProtectedMethodWhereItIsVisible(): void
    {
        $hook = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $storage = $event->getStorage();

                if ($storage->name === 'Base') {
                    $method_storage = new MethodStorage();
                    $method_storage->cased_name = 'product';
                    $method_storage->visibility = ClassLikeAnalyzer::VISIBILITY_PUBLIC;
                    $method_storage->return_type = Type::getInt();
                    $storage->pseudo_methods['product'] = $method_storage;
                }
            }
        };
        $codebase = $this->project_analyzer->getCodebase();
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($hook::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class Base {
                    public function __call(string $name, array $args): int {
                        return 1;
                    }

                    protected function product(): string {
                        return "Screen";
                    }
                }

                final class Child extends Base {
                    public function test(): string {
                        return $this->product();
                    }
                }

                $a = (new Child)->product();',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);

        $this->assertSame('int', (string) $context->vars_in_scope['$a']);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'returnTypeAfterTheParamsNamesAGlobalClassAnImportShadows' => [
                'code' => '<?php
                    namespace Vendor\I18n {
                        final class DateTime {}
                    }

                    namespace App {
                        use Vendor\I18n\DateTime;

                        /**
                         * @method native(): \DateTime
                         * @method nativeList(): list<\DateTime>
                         * @method imported(): DateTime
                         */
                        final class Clock {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        $clock = new Clock();
                        $native = $clock->native();
                        $native_list = $clock->nativeList();
                        $imported = $clock->imported();
                    }',
                'assertions' => [
                    '$native===' => 'DateTime',
                    '$native_list===' => 'list<DateTime>',
                    '$imported===' => 'Vendor\I18n\DateTime',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTypeAfterTheParamsIsATemplateOfTheClass' => [
                'code' => '<?php
                    namespace App {
                        /**
                         * @template T
                         * @method get(): T
                         * @method all(): list<T>
                         * @method make(): \Closure(int): T
                         */
                        final class Box {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        /** @var Box<int> $box */
                        $box = new Box();
                        $get = $box->get();
                        $all = $box->all();
                        $make = $box->make();
                    }',
                'assertions' => [
                    '$get===' => 'int',
                    '$all===' => 'list<int>',
                    '$make===' => 'Closure[impure](int):int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTypeAfterTheParamsKeepsMoreThanThreeLiterals' => [
                'code' => '<?php
                    /**
                     * @method mode(): \'a\'|\'b\'|\'c\'|\'d\'
                     * @method level(): 1|2|3|4
                     */
                    final class Foo {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    $mode = (new Foo())->mode();
                    $level = (new Foo())->level();',
                'assertions' => [
                    '$mode===' => "'a'|'b'|'c'|'d'",
                    '$level===' => '1|2|3|4',
                ],
            ],
            'returnTypeAfterTheParamsKeepsANonEmptyArrayAndTheTypesOfAnIntersection' => [
                'code' => '<?php
                    /**
                     * @method nonEmpty(): non-empty-array<int, string>
                     * @method nonEmptyValues(): non-empty-array<string>
                     * @method nonEmptyMixed(): non-empty-array
                     * @method countableIterable(): iterable<int, string>&Countable
                     * @method countableObject(): ArrayObject<int, string>&Countable
                     */
                    class A {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $a = new A();
                    $nonEmpty = $a->nonEmpty();
                    $nonEmptyValues = $a->nonEmptyValues();
                    $nonEmptyMixed = $a->nonEmptyMixed();
                    $countableIterable = $a->countableIterable();
                    $countableObject = $a->countableObject();',
                'assertions' => [
                    '$nonEmpty===' => 'non-empty-array<int, string>',
                    '$nonEmptyValues===' => 'non-empty-array<array-key, string>',
                    '$nonEmptyMixed===' => 'non-empty-array<array-key, mixed>',
                    '$countableIterable===' => 'iterable<int, string>&Countable',
                    '$countableObject===' => 'ArrayObject<int, string>&Countable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTypeAfterTheParamsNamesAClassInANamespaceNamedLikeATemplateAnImportShadows' => [
                'code' => '<?php
                    namespace Vendor\\Package\\Item {
                        final class Marker {}
                    }

                    namespace Vendor\\Package {
                        final class Item {}
                    }

                    namespace App\\T {
                        final class Item {}
                    }

                    namespace App {
                        use Vendor\\Package as T;

                        /**
                         * @template T
                         * @method item(): \\App\\T\\Item
                         */
                        final class Box {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        $box = new Box();
                        $item = $box->item();
                    }',
                'assertions' => [
                    '$item===' => 'App\\T\\Item',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'returnTypeAfterTheParamsNamesAClassNamedLikeATemplateOfTheClass' => [
                'code' => '<?php
                    namespace App {
                        final class T {}

                        /**
                         * @template T
                         * @method get(): \\App\\T
                         */
                        final class Box {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        /** @var Box<int> $box */
                        $box = new Box();
                        $got = $box->get();
                    }',
                'assertions' => [
                    '$got===' => 'App\\T',
                ],
                'ignored_issues' => ['ReservedWord'],
                'php_version' => '8.0',
            ],
            'returnTypeAfterTheParamsNamesAGlobalClassAnImportShadowsOutsideANamespace' => [
                'code' => '<?php
                    namespace Vendor\I18n {
                        final class DateTime {}
                    }

                    namespace {
                        use Vendor\I18n\DateTime;

                        /**
                         * @method native(): \DateTime
                         * @method imported(): DateTime
                         */
                        final class Clock {
                            public function __call(string $name, array $args): mixed {
                                return null;
                            }
                        }

                        $clock = new Clock();
                        $native = $clock->native();
                        $imported = $clock->imported();
                    }',
                'assertions' => [
                    '$native===' => 'DateTime',
                    '$imported===' => 'Vendor\I18n\DateTime',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callKeepsTheByRefParamOfAMethodItsMethodTagDeclaresByValue' => [
                'code' => '<?php
                    class Base {
                        public function fill(?int &$a): object {
                            $a = 1;
                            return new stdClass;
                        }
                    }

                    /**
                     * @method stdClass fill(?int $a)
                     */
                    final class Child extends Base {}

                    (new Child)->fill($r);',
                'assertions' => ['$r===' => 'int|null'],
                'ignored_issues' => ['MethodSignatureMismatch'],
            ],
            'callTakesTheParamsOfTheMethodAfterThoseOfAShorterMethodTag' => [
                'code' => '<?php
                    interface Meta {}
                    interface OrmMeta extends Meta {}

                    interface Manager {
                        /** @param class-string $className */
                        public function get(string $className, int $depth = 0): Meta;
                    }

                    /**
                     * @method OrmMeta get(string $className)
                     */
                    interface OrmManager extends Manager {}

                    function f(OrmManager $m): void {
                        $m->get("hello", 1);
                        $m->get(className: "hello", depth: 2);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MethodSignatureMismatch'],
                'php_version' => '8.0',
            ],
            'callTakesTheParamsOfAMethodTagThatWidensAParentMethod' => [
                'code' => '<?php
                    interface ClassMetadata {}

                    interface ORMClassMetadata extends ClassMetadata {
                        public function foo(): void;
                    }

                    interface ObjectManager {
                        /** @param class-string $className */
                        public function getClassMetadata(string $className): ClassMetadata;
                    }

                    /**
                     * @method ORMClassMetadata getClassMetadata(string $className)
                     */
                    interface EntityManagerInterface extends ObjectManager {}

                    function f(EntityManagerInterface $em): void {
                        $em->getClassMetadata(stdClass::class)->foo();
                        $em->getClassMetadata("hello");
                    }',
            ],
            'callTakesTheParamsOfAMethodTagOfTheClassUsingTheTraitOfTheMethod' => [
                'code' => '<?php
                    trait FindsByClass {
                        /** @param class-string $name */
                        public function find(string $name): string {
                            return $name;
                        }
                    }

                    /**
                     * @method string find(string $name)
                     */
                    final class Finder {
                        use FindsByClass;
                    }

                    (new Finder)->find("hello");',
            ],
            'callTakesTheWiderParamsOfAMethodImplementingAnInterfaceWithAMethodTag' => [
                'code' => '<?php
                    /**
                     * @method string find(non-empty-string $name)
                     */
                    interface Finds {
                        /** @param non-empty-string $name */
                        public function find(string $name): string;
                    }

                    final class Finder implements Finds {
                        /** @param string $name */
                        public function find(string $name): string {
                            return $name;
                        }
                    }

                    (new Finder)->find("");',
            ],
            'callToAMethodDeclaredInAParentKeepsItsParamWhenTheMethodTagUsesATemplateOfTheClass' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param mixed $v */
                        public function set($v): object {
                            return new stdClass;
                        }
                    }

                    /**
                     * @template T
                     * @extends Box<T>
                     * @method stdClass set(T $v)
                     */
                    final class TBox extends Box {}

                    /** @param TBox<int> $b */
                    function a(TBox $b): void {
                        $b->set(1);
                        $b->set("a");
                    }',
            ],
            'methodTagRefiningAMethodOfAGenericParentTakesTheTemplatesOfItsClass' => [
                'code' => '<?php
                    /** @template T of object */
                    class EntityRepository {
                        /** @return T|null */
                        public function find(int $id): ?object {
                            return null;
                        }
                    }

                    /**
                     * @method T|null find(int $id)
                     * @template T of object
                     * @extends EntityRepository<T>
                     */
                    abstract class AbstractRepository extends EntityRepository {}

                    /**
                     * @method U|null find(int $id)
                     * @template U of object
                     * @extends EntityRepository<U>
                     */
                    abstract class RenamedRepository extends EntityRepository {}

                    final class Mail {}

                    /** @extends AbstractRepository<Mail> */
                    final class MailRepository extends AbstractRepository {}

                    /** @extends RenamedRepository<Mail> */
                    final class RenamedMailRepository extends RenamedRepository {}

                    /** @param AbstractRepository<Mail> $generic */
                    function f(MailRepository $mails, RenamedMailRepository $renamed, AbstractRepository $generic): void {
                        $mail = $mails->find(1);
                        /** @psalm-check-type-exact $mail = Mail|null */;
                        $renamedMail = $renamed->find(1);
                        /** @psalm-check-type-exact $renamedMail = Mail|null */;
                        $genericMail = $generic->find(1);
                        /** @psalm-check-type-exact $genericMail = Mail|null */;
                    }

                    /**
                     * @method T|null find(int $id)
                     * @template T of Mail
                     * @extends EntityRepository<T>
                     */
                    abstract class MailBoundRepository extends EntityRepository {}

                    function raw(MailBoundRepository $raw): void {
                        $found = $raw->find(1);
                        /** @psalm-check-type-exact $found = Mail|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namedArgumentTakesTheParamTypeOfAMethodTagThatRenamesTheParam' => [
                'code' => '<?php
                    interface ObjectManager {
                        /** @param class-string $className */
                        public function getClassMetadata(string $className): object;
                    }

                    /**
                     * @method stdClass getClassMetadata(string $name)
                     */
                    interface EntityManagerInterface extends ObjectManager {}

                    function f(EntityManagerInterface $em): void {
                        $em->getClassMetadata(className: "hello");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodOverridingAParentPseudoMethodCompatiblyOrNotPublicly' => [
                'code' => '<?php
                    /**
                     * @method static int fine(string $s)
                     * @method string wider(int $i)
                     * @method void hidden(int $i)
                     * @method void viaTrait(int $i)
                     */
                    class Base {
                        public static function __callStatic(string $m, array $a) {}
                        public function __call(string $m, array $a) {}
                    }

                    trait T {
                        public function viaTrait(object $x): void {}
                    }

                    final class Child extends Base {
                        use T { viaTrait as protected; }

                        public static function fine(string $s): int {
                            return 1;
                        }

                        /** @param int|string $i */
                        public function wider($i): string {
                            return "";
                        }

                        protected function hidden(array $x): void {}
                    }',
            ],
            'abstractMethodRedeclaringAParentPseudoMethod' => [
                'code' => '<?php
                    /**
                     * @method void create(array $a)
                     * @method static void make(array $a)
                     */
                    class Model {
                        public function __call(string $m, array $a): mixed { return null; }
                        public static function __callStatic(string $m, array $a): mixed { return null; }
                    }

                    abstract class AbstractModel extends Model {
                        abstract public function create(array $a): void;
                        abstract public static function make(array $a): void;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overloadAcceptingTheArgumentExactlyWinsOverAStaticOneAcceptingItByCoercion' => [
                'code' => '<?php
                    /**
                     * @method int pick(static $o)
                     * @method string pick(ExactI $o)
                     */
                    interface ExactI {}

                    function f(ExactI $i): void {
                        $p = $i->pick($i);
                        /** @psalm-check-type-exact $p = string */;
                    }',
            ],
            'staticReturnOfAStaticMethodTagForwardedBySelfStaysLate' => [
                'code' => '<?php
                    /**
                     * @method static static make()
                     */
                    class W {
                        public static function __callStatic(string $name, array $args) {
                            throw new Exception();
                        }

                        public static function copy(): static {
                            return self::make();
                        }
                    }',
            ],
            'staticInTheConditionOfAMethodTagStaysLateOnAnObject' => [
                'code' => '<?php
                    /**
                     * @method ($other is static ? int : string) check(object $other)
                     */
                    class Magic {
                        public function __call(string $name, array $args) {
                            return 1;
                        }
                    }

                    /** @var Magic */
                    $m = null;
                    /** @var Magic */
                    $o = null;
                    $r = $m->check($o);',
                'assertions' => [
                    '$r===' => 'int|string',
                ],
            ],
            'staticInAConditionNestedInTheReturnTypeOfAMethodTag' => [
                'code' => '<?php
                    /**
                     * @method list<($x is static ? int : string)> nest(mixed $x)
                     * @method array{r: ($x is static ? int : string)} shape(mixed $x)
                     */
                    class Tree
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }

                        /** @return list<int> */
                        public function nestThis(): array
                        {
                            return $this->nest($this);
                        }

                        public function shapeThis(): int
                        {
                            return $this->shape($this)["r"];
                        }
                    }

                    $object = (new Tree())->nest(new Tree());',
                'assertions' => ['$object===' => 'list<int|string>'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnOfAMethodTagIsTheClassOfTheObject' => [
                'code' => '<?php
                    /**
                     * @method static magic()
                     */
                    class M {
                        public function __call(string $name, array $args) {
                            return $this;
                        }
                    }

                    /** @var M */
                    $m = null;
                    $r = $m->magic();',
                'assertions' => [
                    '$r===' => 'M',
                ],
            ],
            'staticReturnOfAMethodTagIsTheTemplateItIsCalledOn' => [
                'code' => '<?php
                    /** @method static where(string $column) */
                    class Builder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    /** @method static where(string $column) */
                    interface Query {}

                    /**
                     * @template T of Builder
                     * @param T $builder
                     * @return T
                     */
                    function active(Builder $builder): Builder
                    {
                        return $builder->where("active")->where("visible");
                    }

                    /**
                     * @template T of Query
                     * @param T $query
                     * @return T
                     */
                    function visible(Query $query): Query
                    {
                        return $query->where("active")->where("visible");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnOfAMethodTagIsTheTemplateBoundedByStatic' => [
                'code' => '<?php
                    /** @method static fluent() */
                    class Builder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }

                        /**
                         * @template T of static
                         * @param T $builder
                         * @return T
                         */
                        public function on(self $builder): self
                        {
                            return $builder->fluent();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticReturnOfAMethodTagReplacesTheTemplatesOfTheObjectOnce' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method static filter()
                     */
                    class Collection
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }

                        /**
                         * @param static<list<T>> $lists
                         * @return static<list<T>>
                         */
                        public function nonEmpty(self $lists): self
                        {
                            return $lists->filter();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'magicMethodGetsTheNameAsTheCallWritesIt' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class Reader
                    {
                        /**
                         * @param list<mixed> $args
                         * @return ($name is "getCount" ? int : string)
                         */
                        public function __call(string $name, array $args): int|string
                        {
                            return $name === "getCount" ? 1 : "";
                        }
                    }

                    $count = (new Reader())->getCount();
                    $other = (new Reader())->getcount();',
                'assertions' => [
                    '$count===' => 'int',
                    '$other===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodParamsWithAClosedGenericShapeOrParenthesisBeforeTheMarker' => [
                'code' => '<?php
                    /**
                     * @method void generic(array<int> &$x)
                     * @method void shape(array{a: int} &$x)
                     * @method void parenthesized((int|string) &$x)
                     * @method void genericVariadic(array<int>...$x)
                     * @method void shapeVariadic(array{a: int}...$x)
                     * @method void callableParam(callable(array<int> &$y): void $x)
                     * @method void unsealedShape(array{a: int, ...} $x)
                     * @method void unsealedList(list{int, ...<string>} $x)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    function f(C $c): void {
                        $a = [1];
                        $c->generic($a);
                        $s = ["a" => 1];
                        $c->shape($s);
                        $i = 1;
                        $c->parenthesized($i);
                        $c->genericVariadic([1], [2]);
                        $c->shapeVariadic(["a" => 1], ["a" => 2]);
                        $c->callableParam(function (array &$y): void {});
                        $c->unsealedShape(["a" => 1, "b" => 2]);
                        $c->unsealedList([1, "a"]);
                    }',
            ],
            'methodParamsWithNoSpaceBeforeTheEllipsis' => [
                'code' => '<?php
                    interface I1 {}

                    /**
                     * @method void byRef(I1 &$x)
                     * @method void variadic(I1...$x)
                     * @method void spacedVariadic(I1 ...$x)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    function f(C $c, I1 $i): void {
                        $c->byRef($i);
                        $c->variadic($i, $i, $i);
                        $c->spacedVariadic($i, $i);
                    }',
            ],
            'methodParamWithAUnionType' => [
                'code' => '<?php
                    /** @method void handle(int|string $value) */
                    final class A {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodTagOrOfAMixinMethodTag' => [
                'code' => '<?php
                    /**
                     * @method static ($other is null ? int : string) make(static|null $other = null)
                     * @method ($other is null ? int : string) compare(static|null $other = null)
                     */
                    class Magic {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }

                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /**
                     * @method ($other is null ? int : string) compare(static|null $other = null)
                     */
                    final class FinalMagic {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin FinalMagic */
                    final class Holder {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    function made(Magic $m): string {
                        return Magic::make($m);
                    }

                    function viaMixin(Holder $h, FinalMagic $m): string {
                        return $h->compare($m);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticParamOfAMixinMethodTagIsTheMixinAndItsThisReturnTheCaller' => [
                'code' => '<?php
                    /**
                     * @method $this with(static $other)
                     * @method ($other is null ? $this : int) pick(static|null $other = null)
                     */
                    final class MixedIn {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    /** @mixin MixedIn */
                    final class Caller {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    $result = (new Caller)->with(new MixedIn);
                    $picked = (new Caller)->pick();
                    $number = (new Caller)->pick(new MixedIn);',
                'assertions' => [
                    '$result' => 'Caller',
                    '$picked' => 'Caller',
                    '$number===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shapeReturnTypesOfAMethod' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method array{a: int, ...<string, string>} unsealed()
                     * @method list{int, ...<string>} unsealedList()
                     * @method array{a: int, b?: string} sealed()
                     * @method list{0: int, 1?: string} optionalListKey()
                     * @method list{int, string} sealedList()
                     * @method non-empty-list<int> nonEmptyList()
                     * @method callable-array{object, string} callableArray()
                     */
                    final class A {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }

                    $unsealed = (new A)->unsealed();
                    $unsealedList = (new A)->unsealedList();
                    $sealed = (new A)->sealed();
                    $optionalListKey = (new A)->optionalListKey();
                    $sealedList = (new A)->sealedList();
                    $nonEmptyList = (new A)->nonEmptyList();
                    $callableArray = (new A)->callableArray();
                    PHP,
                'assertions' => [
                    '$unsealed===' => 'array{a: int, ...<string, string>}',
                    '$unsealedList===' => 'list{int, ...<string>}',
                    '$sealed===' => 'array{a: int, b?: string}',
                    '$optionalListKey===' => 'list{0: int, 1?: string}',
                    '$sealedList===' => 'list{int, string}',
                    '$nonEmptyList===' => 'non-empty-list<int>',
                    '$callableArray===' => 'callable-list{object, string}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAMethodTagOfAnInterfaceIsTheObjectItIsCalledOn' => [
                'code' => '<?php
                    /**
                     * @method ($o is null ? int : string) cmp(static|null $o = null)
                     */
                    interface Box {}

                    function getBox(): Box {
                        throw new RuntimeException();
                    }

                    $b = getBox();
                    $r = $b->cmp($b);',
                'assertions' => [
                    '$r===' => 'string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodTagIsTheNamedClass' => [
                'code' => '<?php
                    /** @method static int make(static $o) */
                    class SM {
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    final class SMB extends SM {}

                    function f(SMB $smb): void {
                        SM::make($smb);
                        SMB::make($smb);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfOverloadedMethodTagsIsResolvedBeforeTheOverloadIsChosen' => [
                'code' => '<?php
                    /**
                     * @method int pick(static $o)
                     * @method string pick(int $o)
                     * @method static int spick(static $o)
                     * @method static string spick(int $o)
                     */
                    final class OBox {
                        public function __call(string $name, array $args): mixed { throw new RuntimeException(); }
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    function ov(OBox $b): void {
                        $b->pick($b);
                        OBox::spick($b);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'overloadWithAStaticParamIsChosenForAnObjectOfANonFinalReceiver' => [
                'code' => '<?php
                    /**
                     * @method int pick(static $o)
                     * @method string pick(int $o)
                     */
                    interface PickI {}

                    /**
                     * @method int pick(static $o)
                     * @method string pick(int $o)
                     */
                    class PickC {
                        public function __call(string $name, array $args): mixed { throw new RuntimeException(); }
                    }

                    /** @var PickI $i */
                    $i = null;
                    /** @var PickC $c */
                    $c = null;
                    $fromInterface = $i->pick($i);
                    $fromClass = $c->pick($c);
                    $other = $c->pick(5);',
                'assertions' => [
                    '$fromInterface===' => 'int',
                    '$fromClass===' => 'int',
                    '$other===' => 'string',
                ],
                'ignored_issues' => ['ArgumentTypeCoercion'],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAMethodTagIsTheClassItIsCalledOn' => [
                'code' => '<?php
                    /**
                     * @method ($other is null ? int : string) compare(static|null $other = null)
                     * @method ($callback is null ? int : string) tap((callable(static): mixed)|null $callback = null)
                     */
                    final class MagicBox {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    function compared(MagicBox $box): string {
                        return $box->compare($box);
                    }

                    function tapped(MagicBox $box): string {
                        return $box->tap(fn (MagicBox $_x): int => 1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'shapeParamsOfAMethod' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method void unsealed(array{a: int, ...<string, string>} $x)
                     * @method void unsealedList(list{int, ...<string>} $x)
                     * @method void sealed(array{a: int, b?: string} $x)
                     * @method void optionalListKey(list{0: int, 1?: string} $x)
                     * @method void sealedList(list{int, string} $x)
                     * @method void nonEmptyList(non-empty-list<int> $x)
                     */
                    final class A {
                        public function __call(string $n, array $a): void {}
                    }

                    function f(A $o): void {
                        $o->unsealed(['a' => 1, 'b' => 'x']);
                        $o->unsealedList([1, 'x', 'y']);
                        $o->sealed(['a' => 1]);
                        $o->sealed(['a' => 1, 'b' => 'x']);
                        $o->optionalListKey([1]);
                        $o->sealedList([1, 'x']);
                        $o->nonEmptyList([1, 2]);
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intersectionTypeOfAMethodParam' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}
                    interface I3 {}

                    /**
                     * @method int m(I1&I2 $x)
                     * @method int n(I1 & I2 $x)
                     * @method int o(I1&I2&I3 $x, int $y)
                     * @method int p(I1&I2 &$x)
                     * @method int q(I1&I2 ...$x)
                     * @method int r(I1&I2 &...$x)
                     * @method int s(I1 &$x)
                     * @method int t(I1 &...$x)
                     */
                    final class C {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    function f(I1&I2 $a, I1&I2&I3 $b, I1 $c): void {
                        $byRef = $a;
                        $byRefVariadic = $a;
                        $plain = $c;
                        $o = new C();
                        $o->m($a);
                        $o->n($a);
                        $o->o($b, 1);
                        $o->p($byRef);
                        $o->q($a, $a);
                        $o->r($byRefVariadic);
                        $o->s($plain);
                        $o->t($plain);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'returnTypeAfterParamsWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @method exists(string $path): bool;
                     * @method readStream(string $path): ?resource;
                     * @method string url(string $url): string;
                     */
                    final class Filesystem {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    $f = new Filesystem();
                    $exists = $f->exists("a");
                    $stream = $f->readStream("a");
                    $url = $f->url("a");',
                'assertions' => [
                    '$exists===' => 'bool',
                    '$stream===' => 'null|resource',
                    '$url===' => 'string',
                ],
            ],
            'callableParamWithTrailingComma' => [
                'code' => '<?php
                    /**
                     * @method bool each(callable(int, string,): bool $callback, callable(int,) $other)
                     */
                    final class Items {
                        public function __call(string $name, array $args) {
                            return true;
                        }
                    }

                    $result = (new Items())->each(
                        fn($a, $b) => $a > 0 && $b !== "",
                        fn($c) => $c + 1,
                    );',
                'assertions' => [
                    '$result===' => 'bool',
                ],
            ],
            'emptyReturnTypeAfterParamsWithTrailingSemicolon' => [
                'code' => '<?php
                    /**
                     * @method foo(): ;
                     * @method bar():
                     */
                    final class A {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    $a = new A();
                    $foo = $a->foo();
                    $bar = $a->bar();',
                'assertions' => [
                    '$foo===' => 'mixed',
                    '$bar===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'magicMethodOverloadsAreChosenByTheTypeOfTheArgument' => [
                'code' => '<?php
                    interface Query {}
                    final class LimitedQuery implements Query {}
                    final class UnlimitedQuery implements Query {}

                    final class PagedResult {
                        public function getPageCount(): int {
                            return 1;
                        }
                    }

                    final class PlainResult {
                        public function getAllRecords(): array {
                            return [];
                        }
                    }

                    /**
                     * @method PagedResult search(LimitedQuery $q)
                     * @method PlainResult search(UnlimitedQuery $q)
                     */
                    final class Searcher {
                        public function __call(string $name, array $args): object {
                            return new PlainResult();
                        }
                    }

                    $searcher = new Searcher();

                    $paged = $searcher->search(new LimitedQuery());
                    $plain = $searcher->search(new UnlimitedQuery());',
                'assertions' => [
                    '$paged===' => 'PagedResult',
                    '$plain===' => 'PlainResult',
                ],
            ],
            'magicMethodOverloadsAndTemplatesOfAParentInterfaceAreInherited' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method int run(int $i)
                     * @method string run(string $s)
                     * @method T get()
                     */
                    interface Base {}

                    /** @extends Base<float> */
                    interface Child extends Base {}

                    final class Runner implements Child
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    $int = (new Runner())->run(1);
                    $string = (new Runner())->run("");
                    $get = (new Runner())->get();',
                'assertions' => [
                    '$int===' => 'int',
                    '$string===' => 'string',
                    '$get===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'firstClassCallableOfAnOverloadedMethodTagOfAnInterface' => [
                'code' => '<?php
                    /**
                     * @method int search(string $q)
                     * @method string search(int $q)
                     */
                    interface Searcher {}

                    function f(Searcher $searcher): Closure {
                        return $searcher->search(...);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'magicMethodOverloadsAreChosenByTheNumberOfArguments' => [
                'code' => '<?php
                    /**
                     * @method int pick(string $a)
                     * @method string pick(int $a, int $b)
                     * @method float pick(int $a, int $b, int $c, int ...$more)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $many = new Many();

                    $one = $many->pick("a");
                    $two = $many->pick(1, 2);
                    $many_args = $many->pick(1, 2, 3, 4, 5);',
                'assertions' => [
                    '$one===' => 'int',
                    '$two===' => 'string',
                    '$many_args===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticMagicMethodOverloadsAreChosenByTheTypeOfTheArgument' => [
                'code' => '<?php
                    /**
                     * @method static int load(string $id)
                     * @method static string load(int $id)
                     */
                    final class Repository {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $byName = Repository::load("a");
                    $byId = Repository::load(1);',
                'assertions' => [
                    '$byName===' => 'int',
                    '$byId===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticMagicMethodOverloadsAreInherited' => [
                'code' => '<?php
                    /**
                     * @method static int load(string $id)
                     * @method static string load(int $id)
                     */
                    class Repository {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    final class UserRepository extends Repository {}

                    $byName = UserRepository::load("a");
                    $byId = UserRepository::load(1);',
                'assertions' => [
                    '$byName===' => 'int',
                    '$byId===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOfAMagicStaticMethodCalledThroughParentIsTheCallingClass' => [
                'code' => '<?php
                    /** @method static static make() */
                    class Base {
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new Exception();
                        }
                    }

                    class Child extends Base {
                        public static function create(): static { return parent::make(); }
                    }

                    $child = Child::create();
                    $base = Base::make();',
                'assertions' => [
                    '$child===' => 'Child',
                    '$base===' => 'Base',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'magicStaticMethodsOfAUnionOfClassStringsGiveTheTypesOfEach' => [
                'code' => '<?php
                    final class Declared {
                        public static function make(): string { return ""; }
                    }

                    final class Hidden {
                        private static function make(): void {}

                        public static function __callStatic(string $name, array $args): int { self::make(); return 1; }
                    }

                    /** @var class-string<Declared>|class-string<Hidden> $class */
                    $class = Declared::class;
                    $made = $class::make();

                    /** @var class-string<Hidden>|class-string<Declared> $class */
                    $class = Declared::class;
                    $madeInReverse = $class::make();',
                'assertions' => [
                    '$made===' => 'int|string',
                    '$madeInReverse===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmMethodOverloadsReplaceTheMethodsOfTheSameName' => [
                'code' => '<?php
                    /**
                     * @method bool pick(float $a)
                     * @psalm-method int pick(string $a)
                     * @psalm-method string pick(int $a)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $many = new Many();

                    $byString = $many->pick("a");
                    $byInt = $many->pick(1);',
                'assertions' => [
                    '$byString===' => 'int',
                    '$byInt===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'magicMethodOverloadsAreChosenByTheNamesOfTheArguments' => [
                'code' => '<?php
                    /**
                     * @method int pick(string $name)
                     * @method string pick(int $id)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $many = new Many();

                    $byName = $many->pick(name: "a");
                    $byId = $many->pick(id: 5);',
                'assertions' => [
                    '$byName===' => 'int',
                    '$byId===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'magicMethodOverloadWithAVariadicTypesTheNamesNoParameterHas' => [
                'code' => '<?php
                    /**
                     * @method int pick(int ...$values)
                     * @method string pick(string $name)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    $many = new Many();

                    $byName = $many->pick(name: "hello");
                    $byValues = $many->pick(first: 1, second: 2);',
                'assertions' => [
                    '$byName===' => 'string',
                    '$byValues===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'magicMethodOverloadDoesNotLoseTheNarrowingOfAnArgument' => [
                'code' => '<?php
                    final class Foo {
                        public function bar(): int {
                            return 1;
                        }
                    }

                    /**
                     * @method int pick(string $a)
                     * @method string pick(int $a)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    function check(Many $many, mixed $x): int {
                        if ($x instanceof Foo) {
                            $many->pick($x->bar());

                            return $x->bar();
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodNamedLikeATypeKeyword' => [
                'code' => '<?php
                    /**
                     * @method static string callable(int $a)
                     * @method int Closure()
                     * @method float pure(string $s): float
                     */
                    class Foo {
                        public function __call(string $name, array $arguments) { return null; }
                        public static function __callStatic(string $name, array $arguments) { return null; }
                    }

                    $a = Foo::callable(1);
                    $b = (new Foo)->Closure();
                    $c = (new Foo)->pure("x");',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'int',
                    '$c===' => 'float',
                ],
            ],
            'trailingReturnTypes' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                        public static function __callStatic(string $name, array $args) {}
                    }

                    /**
                     * @method getClosure(): Closure[pure](int): string
                     * @method getList(): list<int> with some text
                     * @method getShape(): array{a: int, b: string}
                     * @method getUnion(int $x): int|string with some text
                     * @method static getStatic(): ?string
                     * @method static getInstance(): static
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getClosure();
                    $b = $child->getList();
                    $c = $child->getShape();
                    $d = $child->getUnion(1);
                    $e = Child::getStatic();
                    $f = Child::getInstance();',
                'assertions' => [
                    '$a' => 'Closure[pure](int):string',
                    '$b' => 'list<int>',
                    '$c' => 'array{a: int, b: string}',
                    '$d' => 'int|string',
                    '$e' => 'null|string',
                    '$f' => 'Child',
                ],
            ],
            'purityInParams' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void run(Closure[io](): int $f, array $defaults = [1, 2])
                     */
                    class Child extends ParentClass {}

                    (new Child())->run(function (): int {
                        echo "x";
                        return 1;
                    });',
            ],
            'purityTemplateInParams' => [
                'code' => '<?php
                    /**
                     * @psalm-purity-template P
                     * @method int run(Closure[P](): int $f)
                     */
                    final class Runner {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    (new Runner())->run(fn(): int => 1);',
            ],
            'wildcardPurityInParams' => [
                'code' => '<?php
                    /**
                     * @method int run(Closure[_](): int $f)
                     * @method int runAll(list<Closure[_](): int> $fs)
                     * @method void runWithoutReturnType(Closure[_](): int $f)
                     * @method int runBoth(Closure[_](): int $f, Closure[_](): int $g)
                     * @method int runSecond(int $x, Closure[_](): int $g)
                     * @method static int runStatic(Closure[_](): int $f, Closure[_](): int $g)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }

                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function usePure(Runner $r): int {
                        $r->runWithoutReturnType(fn(): int => 1);
                        return $r->run(fn(): int => 1)
                            + $r->runAll([fn(): int => 1, fn(): int => 2])
                            + $r->runBoth(fn(): int => 1, fn(): int => 2)
                            + $r->runSecond(1, fn(): int => 2)
                            + Runner::runStatic(fn(): int => 1, fn(): int => 2);
                    }

                    /** @psalm-capabilities io */
                    function useIo(Runner $r): int {
                        return $r->runBoth(fn(): int => 1, function (): int {
                            echo "x";
                            return 2;
                        });
                    }',
            ],
            'validSimpleAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method string getString() dsa sada
                     * @method  void setInteger(int $integer) dsa sada
                     * @method setString(int $integer) dsa sada
                     * @method setMixed(mixed $foo) dsa sada
                     * @method setImplicitMixed($foo) dsa sada
                     * @method setAnotherImplicitMixed( $foo, $bar,$baz) dsa sada
                     * @method setYetAnotherImplicitMixed( $foo  ,$bar,  $baz    ) dsa sada
                     * @method  getBool(string $foo)  :   bool dsa sada
                     * @method (string|int)[] getArray() with some text dsa sada
                     * @method (callable() : string) getCallable() dsa sada
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getString();
                    $child->setInteger(4);
                    /** @psalm-suppress MixedAssignment */
                    $b = $child->setString(5);
                    $c = $child->getBool("hello");
                    $d = $child->getArray();
                    $e = $child->getCallable();
                    $child->setMixed("hello");
                    $child->setMixed(4);
                    $child->setImplicitMixed("hello");
                    $child->setImplicitMixed(4);',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'mixed',
                    '$c' => 'bool',
                    '$d' => 'array<array-key, int|string>',
                    '$e' => 'callable[impure]():string',
                ],
            ],
            'validSimpleAnnotationsWithStatic' => [
                'code' => '<?php
                    class ParentClass {
                        public function __callStatic(string $name, array $args) {}
                    }

                    /**
                     * @method static string getString() dsa sada
                     * @method static void setInteger(int $integer) dsa sada
                     * @method static mixed setString(int $integer) dsa sada
                     * @method static mixed setMixed(mixed $foo) dsa sada
                     * @method static mixed setImplicitMixed($foo) dsa sada
                     * @method static mixed setAnotherImplicitMixed( $foo, $bar,$baz) dsa sada
                     * @method static mixed setYetAnotherImplicitMixed( $foo  ,$bar,  $baz    ) dsa sada
                     * @method static bool getBool(string $foo)   dsa sada
                     * @method static (string|int)[] getArray() with some text dsa sada
                     * @method static (callable() : string) getCallable() dsa sada
                     * @method static static getInstance() dsa sada
                     */
                    class Child extends ParentClass {}

                    $a = Child::getString();
                    Child::setInteger(4);
                    /** @psalm-suppress MixedAssignment */
                    $b = Child::setString(5);
                    $c = Child::getBool("hello");
                    $d = Child::getArray();
                    $e = Child::getCallable();
                    $f = Child::getInstance();
                    Child::setMixed("hello");
                    Child::setMixed(4);
                    Child::setImplicitMixed("hello");
                    Child::setImplicitMixed(4);',
                'assertions' => [
                    '$a' => 'string',
                    '$b' => 'mixed',
                    '$c' => 'bool',
                    '$d' => 'array<array-key, int|string>',
                    '$e' => 'callable[impure]():string',
                    '$f' => 'Child',
                ],
            ],
            'validAnnotationWithDefault' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void setArray(array $arr = array(), int $foo = 5) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setArray(["boo"]);
                    $child->setArray(["boo"], 8);',
            ],
            'validAnnotationWithByRefParam' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @template T
                     * @method void configure(string $string, array &$arr)
                     */
                    class Child extends ParentClass
                    {
                        /** @psalm-param T $t */
                        public function getChild($t): void {}
                    }
                    $child = new Child();

                    $array = [];
                    $child->configure("foo", $array);',
            ],
            'validAnnotationWithNonEmptyDefaultArray' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void setArray(array $arr = [1, 2, 3]) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setArray(["boo"]);
                    $child->setArray(["boo"]);',
            ],
            'validAnnotationWithNonEmptyDefaultOldStyleArray' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void setArray(array $arr = array(1, 2, 3)) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setArray(["boo"]);
                    $child->setArray(["boo"]);',
            ],
            'defaultsAreAnyConstantExpression' => [
                'code' => '<?php
                    /**
                     * @method int url(string $url = "https://example.com", int $b = 1)
                     * @method int commentMarker(string $a = "//") // a comment that isn\'t a default
                     * @method int escaped(string $a = "\")", string $b = \'it\\\'s)\', int $c = 1)
                     * @method int constants(array $a = [self::A, \'b\', C::B], int $b = 1)
                     * @method int oldArray(array $a = array("a" => 1, "b" => array(self::A)), int $b = 1)
                     * @method int nested(array $a = [[1, 2], [3.5, -4]], int $b = 1)
                     * @method int object(?C $a = new C(1, 2), int $b = 1)
                     * @method int comparison(bool $a = 1 > 2, int $b = 1)
                     * @method returnTypeAfter(array $a = ["a" => 1], bool $b = 1 > 2, int $c = 1): int
                     */
                    final class C {
                        public const A = 1;
                        public const B = 2;

                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    $c = new C();
                    $url = $c->url("a", 2);
                    $comment_marker = $c->commentMarker();
                    $escaped = $c->escaped("a", "b", 2);
                    $constants = $c->constants([], 2);
                    $old_array = $c->oldArray([], 2);
                    $nested = $c->nested([], 2);
                    $object = $c->object(null, 2);
                    $comparison = $c->comparison(true, 2);
                    $return_type_after = $c->returnTypeAfter([], true, 2);',
                'assertions' => [
                    '$url' => 'int',
                    '$comment_marker' => 'int',
                    '$escaped' => 'int',
                    '$constants' => 'int',
                    '$old_array' => 'int',
                    '$nested' => 'int',
                    '$object' => 'int',
                    '$comparison' => 'int',
                    '$return_type_after' => 'int',
                ],
            ],
            'methodOverSeveralLines' => [
                'code' => '<?php
                    /**
                     * @method static
                     *     int typeOnTheNextLine(int $a)
                     * @method static | null union(int $a)
                     * @method static
                     *     | null unionOnTheNextLine(int $a)
                     * @method returnTypeOnTheNextLine(int $a)
                     *     : int
                     * @method shape(): array{
                     *     a: int,
                     *     // a comment
                     *     b: string,
                     * }
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }

                        public static function __callStatic(string $name, array $args) {
                            return null;
                        }
                    }

                    $a = C::typeOnTheNextLine(1);
                    $b = (new C())->union(1);
                    $c = (new C())->unionOnTheNextLine(1);
                    $d = (new C())->returnTypeOnTheNextLine(1);
                    $e = (new C())->shape();',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'C|null',
                    '$c' => 'C|null',
                    '$d' => 'int',
                    '$e' => 'array{a: int, b: string}',
                ],
            ],
            'literalsKeepTheirSpaces' => [
                'code' => '<?php
                    /**
                     * @method status(\'in progress\'|\'a, b\'|\'(\' $status): \'not done\'|array{\'a key\': int}
                     * @method int twoSpaces(\'a  b\' $x)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    $a = (new C())->status(\'in progress\');
                    (new C())->status(\'a, b\');
                    (new C())->status(\'(\');
                    (new C())->twoSpaces(\'a  b\');',
                'assertions' => [
                    '$a===' => "'not done'|array{'a key': int}",
                ],
            ],
            'methodWithAOneLetterOrNonAsciiName' => [
                'code' => '<?php
                    /**
                     * @method t(string $text) translates the text
                     * @method été(string $text) is a season
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new C())->t("a");
                    (new C())->été("a");',
            ],
            'validStaticAnnotationWithDefault' => [
                'code' => '<?php
                    class ParentClass {
                        public static function __callStatic(string $name, array $args) {}
                    }

                    /**
                     * @method static string getString(int $foo) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child::getString(5);',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'validAnnotationWithVariadic' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void setInts(int ...$foo) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setInts(1, 2, 3, 4);',
            ],
            'validUnionAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method setBool(string $foo, string|bool $bar)  :   bool dsa sada
                     * @method void setAnotherArray(int[]|string[] $arr = [], int $foo = 5) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $b = $child->setBool("hello", true);
                    $c = $child->setBool("hello", "true");
                    $child->setAnotherArray(["boo"]);',
                'assertions' => [
                    '$b' => 'bool',
                    '$c' => 'bool',
                ],
            ],
            'namespacedValidAnnotations' => [
                'code' => '<?php
                    namespace Foo;

                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method setBool(string $foo, string|bool $bar)  :   bool
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $c = $child->setBool("hello", true);
                    $c = $child->setBool("hello", "true");',
            ],
            'globalMethod' => [
                'code' => '<?php
                    /** @method void global() */
                    class A {
                        public function __call(string $s) {}
                    }',
            ],
            'magicMethodInternalCall' => [
                'code' => '<?php
                    /**
                     * @method I[] work()
                     */
                    class I {
                        function __call(string $method, array $args) { return [new I, new I]; }

                        function zugzug(): void {
                            echo count($this->work());
                        }
                    }',
            ],
            'magicMethodOverridesParentWithMoreSpecificType' => [
                'code' => '<?php
                    class C {}
                    class D extends C {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /** @method D foo(string $s) */
                    class B extends A {}',
            ],
            'complicatedMagicMethodInheritance' => [
                'code' => '<?php
                    class BaseActiveRecord {
                        /**
                         * @param string $class
                         * @param array $link
                         * @return ActiveQueryInterface
                         */
                        public function hasMany($class, $link)
                        {
                            return new ActiveQuery();
                        }
                    }

                    /**
                     * @method ActiveQuery hasMany($class, array $link)
                     */
                    class ActiveRecord extends BaseActiveRecord {}

                    interface ActiveQueryInterface {}

                    class ActiveQuery implements ActiveQueryInterface {
                        /**
                         * @param string $tableName
                         * @param array $link
                         * @param callable $callable
                         * @return $this
                         */
                        public function viaTable($tableName, $link, callable $callable = null)
                        {
                            return $this;
                        }
                    }

                    class Boom extends ActiveRecord {
                        /**
                         * @return ActiveQuery
                         */
                        public function getUsers()
                        {
                            $query = $this->hasMany("User", ["id" => "user_id"])
                                ->viaTable("account_to_user", ["account_id" => "id"]);

                            return $query;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedSyntax'],
            ],
            'magicMethodReturnSelf' => [
                'code' => '<?php
                    /**
                     * @method static self getSelf()
                     * @method $this getThis()
                     */
                    class C {
                        public static function __callStatic(string $c, array $args) {}
                        public function __call(string $c, array $args) {}
                    }

                    $a = C::getSelf();
                    $b = (new C)->getThis();',
                'assertions' => [
                    '$a' => 'C',
                    '$b' => 'C',
                ],
            ],
            'allowMagicMethodStatic' => [
                'code' => '<?php
                    /** @method static getStatic() */
                    class C {
                        public function __call(string $c, array $args) {}
                    }

                    class D extends C {}

                    $c = (new C)->getStatic();
                    $d = (new D)->getStatic();',
                'assertions' => [
                    '$c' => 'C',
                    '$d' => 'D',
                ],
            ],
            'validSimplePsalmAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @psalm-method string getString() dsa sada
                     * @psalm-method  void setInteger(int $integer) dsa sada
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getString();
                    $child->setInteger(4);',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'overrideMethodAnnotations' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method int getString() dsa sada
                     * @method  void setInteger(string $integer) dsa sada
                     * @psalm-method string getString() dsa sada
                     * @psalm-method  void setInteger(int $integer) dsa sada
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $a = $child->getString();
                    $child->setInteger(4);',
                'assertions' => [
                    '$a' => 'string',
                ],
            ],
            'alwaysAllowAnnotationOnInterface' => [
                'code' => '<?php
                    /**
                     * @method string sayHello()
                     */
                    interface A {}

                    function makeConcrete() : A {
                        return new class implements A {
                            function sayHello() : string {
                                return "Hello";
                            }
                        };
                    }

                    echo makeConcrete()->sayHello();',
            ],
            'inheritInterfacePseudoMethodsFromParent' => [
                'code' => '<?php
                    namespace Foo;

                    interface ClassMetadata {}
                    interface ORMClassMetadata extends ClassMetadata {}

                    interface EntityManagerInterface {
                        public function getClassMetadata() : ClassMetadata;
                    }

                    /**
                     * @method ORMClassMetadata getClassMetadata()
                     * @method int getOtherMetadata()
                     */
                    interface ORMEntityManagerInterface extends EntityManagerInterface{}

                    interface ConcreteEntityManagerInterface extends ORMEntityManagerInterface {}

                    /** @psalm-suppress InvalidReturnType */
                    function em(): ORMEntityManagerInterface {}
                    /** @psalm-suppress InvalidReturnType */
                    function concreteEm(): ConcreteEntityManagerInterface {}

                    function test(ORMClassMetadata $metadata): void {}
                    function test2(int $metadata): void {}

                    test(em()->getClassMetadata());
                    test(concreteEm()->getClassMetadata());

                    test2(em()->getOtherMetadata());
                    test2(concreteEm()->getOtherMetadata());',
            ],
            'firstClassCallableOfAnInterfacePseudoMethod' => [
                'code' => '<?php
                    /** @method int run(int $first, int $second) */
                    interface Runner {}

                    final class MagicRunner implements Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    function read(MagicRunner $runner): int
                    {
                        $run = $runner->run(...);

                        return $run(1, 2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodDoesWhatTheMagicMethodDoes' => [
                'code' => '<?php
                    /**
                     * @method int run(int $i)
                     * @method static int make(int $i)
                     * @method static int twice(int $i)
                     */
                    final class Runner
                    {
                        /**
                         * @param list<mixed> $args
                         * @psalm-pure
                         */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }

                        /**
                         * @param list<mixed> $args
                         * @psalm-pure
                         */
                        public static function __callStatic(string $name, array $args): int
                        {
                            return 1;
                        }

                        /** @psalm-pure */
                        public static function twice(int $i): int
                        {
                            return $i * 2;
                        }
                    }

                    /**
                     * @return list<int>
                     * @psalm-pure
                     */
                    function run(Runner $runner): array
                    {
                        return [
                            ...array_map($runner->run(...), [1]),
                            ...array_map(Runner::make(...), [1]),
                            ...array_map(Runner::twice(...), [1]),
                        ];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodWithoutReturnTypeReturnsWhatTheMagicMethodDoes' => [
                'code' => '<?php
                    /** @method run(int $i) */
                    final class Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    $run = (new Runner())->run(...);',
                'assertions' => ['$run===' => 'Closure[impure](int):string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodWithoutReturnTypeKeepsTheTypesOfItsParams' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method put(T $value)
                     */
                    class Forwarder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    /** @mixin Forwarder<int> */
                    final class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    class Base
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    /**
                     * @template T
                     * @method put(T $value)
                     */
                    interface Putter {}

                    /**
                     * @implements Putter<int>
                     * @method chain(self $self, parent $parent)
                     */
                    final class Child extends Base implements Putter {}

                    $mixin = (new Host())->put(...);
                    $interface = (new Child())->put(...);
                    $chain = (new Child())->chain(...);',
                'assertions' => [
                    '$mixin===' => 'Closure[impure](int):string',
                    '$interface===' => 'Closure[impure](int):string',
                    '$chain===' => 'Closure[impure](Child, Base):string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodOfAMixinReturnsWhatTheCallDoes' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method static fluent()
                     * @method T get()
                     */
                    class Forwarder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Forwarder<int> */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    $call = (new Host())->fluent();
                    $closure = (new Host())->fluent(...);
                    $get = (new Host())->get(...);',
                'assertions' => [
                    '$call===' => 'Host',
                    '$closure===' => 'Closure[impure]():Host',
                    '$get===' => 'Closure[impure]():int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodOfAMixinTakesTheMixinAsStatic' => [
                'code' => '<?php
                    /** @method static add(static $other) */
                    class Forwarder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    /** @mixin Forwarder */
                    class Host
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    $add = (new Host())->add(...);',
                'assertions' => ['$add===' => 'Closure[impure](Forwarder&static):Host'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInterfacePseudoMethodKeepsTheTypeOfTheOtherMembers' => [
                'code' => '<?php
                    /** @method int|string run() */
                    interface Wide {}

                    /** @method other() */
                    interface Unrelated {}

                    interface Narrow
                    {
                        public function run(): int;
                    }

                    /** @return Wide&Narrow */
                    function wideFirst(): object
                    {
                        throw new Exception();
                    }

                    /** @return Narrow&Wide */
                    function narrowFirst(): object
                    {
                        throw new Exception();
                    }

                    /** @return Wide&Unrelated */
                    function unrelated(): object
                    {
                        throw new Exception();
                    }

                    $wide_first = wideFirst()->run(...);
                    $narrow_first = narrowFirst()->run(...);
                    $unrelated = unrelated()->run(...);',
                'assertions' => [
                    '$wide_first===' => 'Closure[impure]():int',
                    '$narrow_first===' => 'Closure[impure]():int',
                    '$unrelated===' => 'Closure[impure]():(int|string)',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodOfSeveralClasses' => [
                'code' => '<?php
                    /** @method int run() */
                    interface IntRunner {}

                    /** @method string run() */
                    interface StringRunner {}

                    final class MagicIntRunner implements IntRunner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return 1;
                        }
                    }

                    final class MagicStringRunner implements StringRunner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return "";
                        }
                    }

                    final class RealRunner
                    {
                        public function run(): float
                        {
                            return 1.0;
                        }
                    }

                    $int_or_string = (rand(0, 1) ? new MagicIntRunner() : new MagicStringRunner())->run(...);
                    $string_or_int = (rand(0, 1) ? new MagicStringRunner() : new MagicIntRunner())->run(...);
                    $real_or_string = (rand(0, 1) ? new RealRunner() : new MagicStringRunner())->run(...);
                    $string_or_real = (rand(0, 1) ? new MagicStringRunner() : new RealRunner())->run(...);',
                'assertions' => [
                    '$int_or_string===' => 'Closure[impure]():int|Closure[impure]():string',
                    '$string_or_int===' => 'Closure[impure]():int|Closure[impure]():string',
                    '$real_or_string===' => 'Closure[impure]():float|Closure[impure]():string',
                    '$string_or_real===' => 'Closure[impure]():float|Closure[impure]():string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodOfSeveralInterfaces' => [
                'code' => '<?php
                    /** @method int run() */
                    interface IntRunner {}

                    /** @method string run() */
                    interface StringRunner {}

                    /** @return IntRunner|StringRunner */
                    function intOrString(): object
                    {
                        throw new Exception();
                    }

                    /** @return StringRunner|IntRunner */
                    function stringOrInt(): object
                    {
                        throw new Exception();
                    }

                    $int_or_string = intOrString()->run(...);
                    $string_or_int = stringOrInt()->run(...);',
                'assertions' => [
                    '$int_or_string===' => 'Closure[impure]():int|Closure[impure]():string',
                    '$string_or_int===' => 'Closure[impure]():int|Closure[impure]():string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodTagOfAnInterfaceWithoutReturnTypeKeepsTheTypeOfTheOtherMembers' => [
                'code' => '<?php
                    /** @method foo() */
                    interface I {}

                    interface A {
                        public function foo(): int;
                    }

                    /**
                     * @param I&A $a
                     * @param A&I $b
                     */
                    function f(object $a, object $b): int {
                        return $a->foo() + $b->foo();
                    }',
            ],
            'firstClassCallableForwardedToTheMagicCallOfSeveralClasses' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    final class IntForwarder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /** @psalm-no-seal-methods */
                    final class StringForwarder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string
                        {
                            return "";
                        }
                    }

                    $int_or_string = (rand(0, 1) ? new IntForwarder() : new StringForwarder())->run(...);
                    $string_or_int = (rand(0, 1) ? new StringForwarder() : new IntForwarder())->run(...);',
                'assertions' => [
                    '$int_or_string===' => 'Closure[impure]:int|Closure[impure]:string',
                    '$string_or_int===' => 'Closure[impure]:int|Closure[impure]:string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodOnlyOneOfSeveralClassesHas' => [
                'code' => '<?php
                    /** @method int run() */
                    final class Runner
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return 1;
                        }
                    }

                    /** @psalm-seal-methods */
                    final class Other
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return null;
                        }
                    }

                    $runner_or_other = (rand(0, 1) ? new Runner() : new Other())->run(...);
                    $other_or_runner = (rand(0, 1) ? new Other() : new Runner())->run(...);',
                'assertions' => [
                    '$runner_or_other===' => 'Closure[impure]|Closure[impure]():int',
                    '$other_or_runner===' => 'Closure[impure]|Closure[impure]():int',
                ],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.1',
            ],
            'callOnAUnionWithAClassWhoseSealedMagicCallRefusesItReturnsWhatTheMagicCallReturns' => [
                'code' => '<?php
                    final class Dao {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): static {
                            return $this;
                        }

                        public function fetchAll(): array {
                            return [];
                        }
                    }

                    final class Sql {
                        public function where(string $value): Sql {
                            return $this;
                        }
                    }

                    /** @template T */
                    final class Box {
                        /**
                         * @param list<mixed> $args
                         * @return T
                         */
                        public function __call(string $name, array $args): mixed {
                            throw new Exception();
                        }
                    }

                    final class Untyped {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return 1;
                        }
                    }

                    function query(Dao|Sql $query): void {
                        $query = $query->where("b");
                        /** @psalm-check-type-exact $query = Dao|Sql */;

                        if ($query instanceof Dao) {
                            $query->fetchAll();
                        }
                    }

                    /** @param Box<int>|Sql $box */
                    function box(Box|Sql $box): void {
                        $r = $box->where("b");
                        /** @psalm-check-type-exact $r = Sql|int */;
                    }

                    function untyped(Untyped|Sql $untyped): void {
                        $r = $untyped->where("b");
                        /** @psalm-check-type-exact $r = Sql */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'correlatedCallOfAMethodTheSealedMagicCallRefusesReturnsOnlyWhatTheOtherClassReturns' => [
                'code' => '<?php
                    final class A {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): string {
                            return $name;
                        }

                        public function a(): int {
                            return 1;
                        }
                    }

                    final class B {
                        public function b(): int {
                            return 2;
                        }
                    }

                    function f(A|B $r): int {
                        $m = $r instanceof A ? "a" : "b";
                        return $r->$m();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOnAUnionWithAClassWhoseSealedMagicCallRefusesItResolvesWhatTheMagicCallReturnsForTheName' => [
                'code' => '<?php
                    final class Sql {
                        public function where(string $v): Sql {
                            return $this;
                        }
                    }

                    final class Conditional {
                        /**
                         * @param list<mixed> $args
                         * @return ($name is "where" ? int : string)
                         */
                        public function __call(string $name, array $args): int|string {
                            return $name === "where" ? 1 : "";
                        }
                    }

                    final class Named {
                        /**
                         * @template TName of string
                         * @param TName $name
                         * @param list<mixed> $args
                         * @return TName
                         */
                        public function __call(string $name, array $args): string {
                            return $name;
                        }
                    }

                    final class Counted {
                        /**
                         * @param list<mixed> $args
                         * @return (func_num_args() is 2 ? int : string)
                         */
                        public function __call(string $name, array $args): int|string {
                            return 1;
                        }
                    }

                    /** @psalm-suppress UndefinedMagicMethod */
                    function conditional(Conditional|Sql $q): int|Sql {
                        return $q->where("b");
                    }

                    /**
                     * @psalm-suppress UndefinedMagicMethod
                     * @return "where"|Sql
                     */
                    function named(Named|Sql $q): string|Sql {
                        return $q->where("b");
                    }

                    /** @psalm-suppress UndefinedMagicMethod */
                    function counted(Counted|Sql $q): int|Sql {
                        return $q->where("b");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'correlatedCallOfMethodsASealedMagicCallRefusesCanReturnWhatTheMagicCallReturns' => [
                'code' => '<?php
                    final class Dao {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): static {
                            return $this;
                        }
                    }

                    final class Sql {
                        public function where(): Sql {
                            return $this;
                        }

                        public function having(): Sql {
                            return $this;
                        }
                    }

                    function g(Dao|Sql $q, bool $b): void {
                        $m = $b ? "where" : "having";
                        /** @psalm-suppress UndefinedMagicMethod */
                        $r = $q->$m();
                        if ($r instanceof Dao) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedCallOnAUnionWithAClassWhoseSealedMagicCallRefusesItKeepsItsNarrowing' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Magic {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): ?string {
                            return null;
                        }
                    }

                    /** @psalm-immutable */
                    final class Real {
                        public function __construct(private ?string $name) {}

                        public function getName(): ?string {
                            return $this->name;
                        }
                    }

                    function g(Magic|Real $o): int {
                        if ($o->getName() !== null) {
                            return strlen($o->getName());
                        }

                        return 0;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'conditionOnAMemoizedCallThatASealedMagicCallRefusesCanHoldWhatTheMagicCallReturns' => [
                'code' => '<?php
                    final class Dao {}

                    /** @psalm-immutable */
                    final class Sql {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): Dao {
                            return new Dao();
                        }
                    }

                    /** @psalm-immutable */
                    final class Builder {
                        public function where(): self {
                            return $this;
                        }
                    }

                    function h(Sql|Builder $o): void {
                        if ($o->where() instanceof Dao) {
                            echo "dao";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMagicMethod'],
                'php_version' => '8.0',
            ],
            'fullyQualifiedParam' => [
                'code' => '<?php
                    namespace Foo {
                        /**
                         * @method  void setInteger(\Closure $c)
                         */
                        class Child {
                            public function __call(string $s, array $args) {}
                        }
                    }

                    namespace {
                        $child = new Foo\Child();
                        $child->setInteger(function() : void {});
                    }',
            ],
            'allowMethodsNamedBooleanAndInteger' => [
                'code' => '<?php
                    /**
                     * @method boolean(int $foo) : bool
                     * @method integer(int $foo) : bool
                     */
                    class Child {
                        public function __call(string $name, array $args) {}
                    }

                    $child = new Child();

                    $child->boolean(5);
                    $child->integer(5);',
            ],
            'overrideWithSelfBeforeMethodName' => [
                'code' => '<?php
                    class A {
                        public static function make(): self {
                            return new self();
                        }
                    }

                    /**
                     * @method static self make()
                     */
                    class B extends A {}

                    function makeB(): B {
                        return B::make();
                    }',
            ],
            'validMethodAsAnnotation' => [
                'code' => '<?php
                    /**
                     * @method string as(string $value)
                     */
                    class Foo {}',
            ],
            'annotationWithSealedSuppressingUndefinedMagicMethod' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method string getString()
                     */
                    class Child extends ParentClass {}

                    $child = new Child();
                    /** @psalm-suppress UndefinedMagicMethod */
                    $child->foo();',
            ],
            'noSealMethodsOfAClassWinsOverItsSealedParentTraitOrInterface' => [
                'code' => '<?php
                    /** @method int known() */
                    class SealedParent {
                        public function __call(string $name, array $args): mixed { return 1; }
                    }
                    /** @psalm-no-seal-methods */
                    class OpenChild extends SealedParent {}
                    class OpenGrandchild extends OpenChild {}

                    /** @method int known() */
                    trait SealedTrait {}
                    /** @psalm-no-seal-methods */
                    class OpenUser {
                        use SealedTrait;
                        public function __call(string $name, array $args): mixed { return 1; }
                    }

                    /** @psalm-seal-methods */
                    interface SealedInterface {
                        public function __call(string $name, array $args): mixed;
                    }
                    /** @psalm-no-seal-methods */
                    interface OpenInterface extends SealedInterface {}

                    function call(OpenChild $a, OpenGrandchild $b, OpenUser $c, OpenInterface $d): void {
                        $a->anything();
                        $b->anything();
                        $c->anything();
                        $d->anything();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTagOfAChildOfAnUnsealedClassDoesNotSealIt' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class OpenParent {
                        public function __call(string $name, array $args): mixed { return 1; }
                    }
                    /** @method int known() */
                    class Child extends OpenParent {}

                    (new Child())->anything();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'allowFinalOverrider' => [
                'code' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public static function foo()
                        {
                            return new static();
                        }

                        final public function __construct() {}
                    }

                    /**
                     * @method static B foo()
                     */
                    final class B extends A {}',
            ],
            'namespacedMethod' => [
                'code' => '<?php
                    declare(strict_types = 1);

                    namespace App;

                    interface FooInterface {}

                    /**
                     * @method \IteratorAggregate<int, FooInterface> getAll():\IteratorAggregate
                     */
                    class Foo
                    {
                        private \IteratorAggregate $items;

                        /**
                         * @psalm-suppress MixedReturnTypeCoercion
                         */
                        public function getAll(): \IteratorAggregate
                        {
                            return $this->items;
                        }

                        public function __construct(\IteratorAggregate $foos)
                        {
                            $this->items = $foos;
                        }
                    }

                    /**
                     * @method \IteratorAggregate<int, FooInterface> getAll():\IteratorAggregate
                     */
                    class Bar
                    {
                        private \IteratorAggregate $items;

                        /**
                         * @psalm-suppress MixedReturnTypeCoercion
                         */
                        public function getAll(): \IteratorAggregate
                        {
                            return $this->items;
                        }

                        public function __construct(\IteratorAggregate $foos)
                        {
                            $this->items = $foos;
                        }
                    }',
            ],
            'parseFloatInDefault' => [
                'code' => '<?php
                    namespace Foo {
                        /**
                         * @method int randomInt()
                         * @method void takesFloat($a = 0.1)
                         */
                        class G
                        {
                            /**
                             * @param string $method
                             * @param array $attributes
                             *
                             * @return mixed
                             */
                            public function __call($method, $attributes)
                            {
                                return null;
                            }
                        }
                    }

                    namespace Bar {
                        (new \Foo\G)->randomInt();
                    }',
            ],
            'negativeInDefault' => [
                'code' => '<?php
                    /**
                     * @method void foo($a = -0.1, $b = -12)
                     */
                    class G
                    {
                        public function __call(string $method, array $attributes): void
                        {
                        }
                    }
                    (new G)->foo();',
            ],
            'namespacedNegativeInDefault' => [
                'code' => '<?php
                    namespace Foo {
                        /**
                         * @method void foo($a = -0.1, $b = -12)
                         */
                        class G
                        {
                            public function __call(string $method, array $attributes): void
                            {
                            }
                        }
                        (new G)->foo();
                    }',
            ],
            'namespacedUnion' => [
                'code' => '<?php
                    namespace Foo;

                    /**
                     * @method string bar(\DateTimeInterface|\DateInterval|self $a, Cache|\Exception $e)
                     */
                    class Cache {
                        public function __call(string $method, array $args) {
                            return $method;
                        }
                    }

                    (new Cache)->bar(new \DateTime(), new Cache());',
            ],
            'magicMethodInheritance' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     */
                    interface I {}

                    /**
                     * @method int bar()
                     */
                    class A implements I {}

                    class B extends A {
                        public function __call(string $method, array $args) {}
                    }

                    $b = new B();

                    function consumeString(string $s): void {}
                    function consumeInt(int $i): void {}

                    consumeString($b->foo());
                    consumeInt($b->bar());',
            ],
            'magicMethodInheritanceOnInterface' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     */
                    interface I {}
                    interface I2 extends I {}
                    function consumeString(string $s): void {}

                    /** @var I2 $i */
                    consumeString($i->foo());',
            ],
            'magicStaticMethodInheritanceOnInterface' => [
                'code' => '<?php
                    /**
                     * @method static int make()
                     * @method static string name()
                     */
                    interface I {
                        public static function __callStatic(string $name, array $arguments): mixed;
                    }

                    /** @method static float name() */
                    interface I2 extends I {}

                    interface I3 extends I2 {}

                    abstract class C implements I3 {}

                    /**
                     * @param class-string<I2> $i2
                     * @param class-string<I3> $i3
                     * @param class-string<C> $c
                     */
                    function make(string $i2, string $i3, string $c): array {
                        return [$i2::make(), $i3::make(), $c::make(), $i3::name(), $c::name()];
                    }

                    /** @var class-string<I2> $class */
                    $made = $class::make();
                    /** @var class-string<I3> $child */
                    $name = $child::name();',
                'assertions' => [
                    '$made===' => 'int',
                    '$name===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticMethodTagOfAParentInterfaceDescribingItsOwnMethodIsInherited' => [
                'code' => '<?php
                    /** @method static int make() */
                    interface Tagged {
                        /** @return int|string */
                        public static function make();
                    }

                    interface Child extends Tagged {}

                    /** @var class-string<Tagged> $tagged */
                    $made = $tagged::make();
                    /** @var class-string<Child> $child */
                    $child_made = $child::make();',
                'assertions' => [
                    '$made===' => 'int',
                    '$child_made===' => 'int',
                ],
            ],
            'staticMethodOfAnInterfaceWinsOverTheStaticMethodTagOfAParentInterface' => [
                'code' => '<?php
                    /** @method static string make() */
                    interface Tagged {}

                    interface Declaring {
                        public static function make(): int;
                    }

                    interface Both extends Declaring, Tagged {}

                    /** @var class-string<Both> $class */
                    $made = $class::make();',
                'assertions' => [
                    '$made===' => 'int',
                ],
            ],
            'magicStaticMethodInheritance' => [
                'code' => '<?php
                    /**
                     * @method static string foo()
                     */
                    interface I {}

                    /**
                     * @method static int bar()
                     */
                    class A implements I {}

                    class B extends A {
                        public static function __callStatic(string $name, array $arguments) {}
                    }

                    function consumeString(string $s): void {}
                    function consumeInt(int $i): void {}

                    consumeString(B::foo());
                    consumeInt(B::bar());',
            ],
            'parentInAnInheritedStaticMethodTagIsTheParentOfTheClassWithTheTag' => [
                'code' => '<?php
                    namespace App;

                    class Base {
                        public const KIND = "base";
                    }

                    /**
                     * @method static parent::KIND kind()
                     * @method static parent make()
                     * @method static void take(parent $base)
                     */
                    class Mid extends Base {
                        public const KIND = "mid";

                        public static function __callStatic(string $name, array $arguments): mixed {
                            return $name === "kind" ? parent::KIND : new parent();
                        }
                    }

                    class Child extends Mid {}

                    $mid = Mid::kind();
                    $child = Child::kind();
                    $closure = Child::kind(...);
                    $called = $closure();
                    $made = Child::make();
                    Child::take(new Base());',
                'assertions' => [
                    '$mid===' => "'base'",
                    '$child===' => "'base'",
                    '$called===' => "'base'",
                    '$made===' => 'App\Base',
                ],
                'ignored_issues' => ['InvalidClassConstantType'],
                'php_version' => '8.1',
            ],
            'parentParamOfAnInheritedStaticMethodTagOfATemplatedClass' => [
                'code' => '<?php
                    class Base {}

                    /**
                     * @template V
                     * @method static void take(parent $base)
                     */
                    class Mid extends Base {
                        public static function __callStatic(string $name, array $arguments): void {}
                    }

                    /** @extends Mid<int> */
                    class Child extends Mid {}

                    Child::take(new Base());',
            ],
            'magicStaticMethodInheritanceWithoutCallStatic' => [
                'code' => '<?php
                    /**
                     * @method static int bar()
                     */
                    class A {}
                    class B extends A {}
                    function consumeInt(int $i): void {}

                    /** @psalm-suppress UndefinedMethod, MixedArgument */
                    consumeInt(B::bar());',
            ],
            'magicStaticMethodInheritanceWithoutCallStatic_WithReturnAndManyArgs' => [
                // This is compatible with "magicMethodInheritanceWithoutCall_WithReturnAndManyArgs"
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method static void bar()
                     */
                    class A {}
                    class B extends A {}

                    /** @psalm-suppress UndefinedMethod, MixedAssignment */
                    $a = B::bar(123, "whatever");
                    PHP,
                'assertions' => [
                    '$a===' => 'mixed',
                ],
            ],
            'magicMethodInheritanceWithoutCall_WithReturnAndManyArgs' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method void bar()
                     */
                    class A {}
                    class B extends A {}

                    $obj = new B();

                    /** @psalm-suppress UndefinedMethod, MixedAssignment */
                    $a = $obj->bar(123, "whatever");
                    PHP,
                'assertions' => [
                    '$a===' => 'mixed',
                ],
            ],
            'callUsingParent' => [
                'code' => '<?php
                    /**
                     * @method static create(array $input)
                     */
                    class Model {
                        public function __call(string $name, array $arguments) {
                            /** @psalm-suppress UnsafeInstantiation */
                            return new static;
                        }
                    }

                    class BlahModel extends Model {
                        /**
                         * @param mixed $input
                         * @return static
                         */
                        public function create($input): BlahModel
                        {
                            return parent::create([]);
                        }
                    }

                    class FooModel extends Model {}

                    function consumeFoo(FooModel $a): void {}
                    function consumeBlah(BlahModel $a): void {}

                    $b = new FooModel();
                    consumeFoo($b->create([]));

                    $d = new BlahModel();
                    consumeBlah($d->create([]));',
            ],
            'returnThisShouldKeepGenerics' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @method $this foo()
                     */
                    class A
                    {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @template E
                     * @method $this foo()
                     */
                    interface I {}

                    class B {}

                    /** @var A<B> $a */
                    $a = new A();
                    $b = $a->foo();

                    /** @var I<B> $i */
                    $c = $i->foo();',
                'assertions' => [
                    '$b' => 'A<B>',
                    '$c' => 'I<B>',
                ],
            ],
            'genericsOfInheritedMethodsShouldBeResolved' => [
                'code' => '<?php
                    /**
                     * @template E
                     * @method E get()
                     */
                    interface I {}

                    /**
                     * @template E
                     * @implements I<E>
                     */
                    class A implements I
                    {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @template E
                     * @extends I<E>
                     */
                    interface I2 extends I {}

                    class B {}

                    /**
                     * @template E
                     * @method E get()
                     */
                    class C
                    {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @template E
                     * @extends C<E>
                     */
                    class D extends C {}

                    /** @var A<B> $a */
                    $a = new A();
                    $b = $a->get();

                    /** @var I2<B> $i */
                    $c = $i->get();

                    /** @var D<B> $d */
                    $d = new D();
                    $e = $d->get();',
                'assertions' => [
                    '$b' => 'B',
                    '$c' => 'B',
                    '$e' => 'B',
                ],
            ],
            'arrayAsMethodName' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method static void array() */
                    class C {}
                    //C::array();
                    PHP,
            ],
            'DoubleInheritedDontComplain' => [
                'code' => '<?php
                    /**
                     * @method void func(int ...$args)
                     */
                    class Foo {}

                    class Bar extends Foo {
                        public function func(int $i = 0, int ...$args): void {}
                    }

                    class UhOh extends Bar {}',
                'assertions' => [],
                'ignored_issues' => ['ParamNameMismatch'],
            ],
            'parenthesizedUnionTypeInMethodParam' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args): static { return $this; }
                    }

                    /**
                     * @method $this nullable(bool $value = true)
                     * @method $this default(mixed $value)
                     * @method $this lock(("none"|"shared"|"default"|"exclusive") $value)
                     * @method $this foo((int|string) $value)
                     * @method void baz((int|string) $x, int $y)
                     */
                    class Child extends ParentClass {}

                    $child = new Child();
                    $a = $child->nullable();
                    $b = $child->lock("shared");
                    $c = $child->foo(1);
                    $child->baz(1, 2);

                    /**
                     * @method $this lock((\'none\'|\'shared\'|\'default\'|\'exclusive\') $value)
                     */
                    class SingleQuoteChild extends ParentClass {}

                    $sq = new SingleQuoteChild();
                    $d = $sq->lock(\'shared\');',
                'assertions' => [
                    '$a' => 'Child',
                    '$b' => 'Child',
                    '$c' => 'Child',
                    '$d' => 'SingleQuoteChild',
                ],
            ],
            'conditionalReturnTypeInMethodTag' => [
                'code' => '<?php
                    /**
                     * @method ($asText is true ? string : list<string>) words(int $nb = 3, bool $asText = false)
                     * @method static ($asText is true ? string : list<string>) staticWords(bool $asText = false)
                     */
                    class Gen {
                        public function __call(string $name, array $arguments) { return null; }
                        public static function __callStatic(string $name, array $arguments) { return null; }
                    }

                    $g = new Gen();
                    $a = $g->words(3, false);
                    $b = $g->words(3, true);
                    $c = Gen::staticWords(false);
                    $d = Gen::staticWords(true);
                    $e = $g->words();
                    $f = $g->words(asText: true);
                    $h = Gen::staticWords();',
                'assertions' => [
                    '$a' => 'list<string>',
                    '$b' => 'string',
                    '$c' => 'list<string>',
                    '$d' => 'string',
                    '$e' => 'list<string>',
                    '$f' => 'string',
                    '$h' => 'list<string>',
                ],
            ],
            'conditionalReturnTypeWithClassTemplateInInheritedMethodTag' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @method ($flag is true ? T : null) get(bool $flag)
                     * @method static ($flag is true ? T : null) staticGet(bool $flag)
                     * @method static list<T> staticList()
                     */
                    class Box {
                        public function __call(string $name, array $arguments) { return null; }
                        public static function __callStatic(string $name, array $arguments) { return null; }
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {
                        /** @return array{int, null} */
                        public function fromInside(): array {
                            return [static::staticGet(true), self::staticGet(false)];
                        }
                    }

                    $a = (new IntBox())->get(true);
                    $b = IntBox::staticGet(true);
                    $c = IntBox::staticGet(false);
                    $d = IntBox::staticList();',
                'assertions' => [
                    '$a' => 'int',
                    '$b' => 'int',
                    '$c' => 'null',
                    '$d' => 'list<int>',
                ],
            ],
            'staticPseudoMethodAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    /** @method static int foo(DateTimeImmutable $x) */
                    final class StatPseudo
                    {
                        public static function __callStatic(string $name, array $arguments): mixed
                        {
                            return 1;
                        }
                    }

                    function f(?DateTimeImmutable $d): void
                    {
                        StatPseudo::foo($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticCallOnUnionOfMagicAndRealClassAnalyzesNarrowingArgumentOnce' => [
                'code' => '<?php
                    final class Real
                    {
                        public static function foo(?DateTimeImmutable $d): void {}
                    }

                    /** @psalm-no-seal-methods */
                    final class Magic
                    {
                        public static function __callStatic(string $name, array $arguments): mixed
                        {
                            return 1;
                        }
                    }

                    function f(Magic|Real $o, ?DateTimeImmutable $d): void
                    {
                        $o::foo($d ?? throw new LogicException());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodTypesWithSpacesAroundPipeAndAmpersand' => [
                'code' => '<?php
                    final class A {}
                    interface I1 {}
                    interface I2 {}

                    class ParentClass {
                        public function __call(string $name, array $args) {}
                        public static function __callStatic(string $name, array $args) {}
                    }

                    /**
                     * @method static A | null a()
                     * @method static A |null b()
                     * @method static A  |  null c()
                     * @method A |null d()
                     * @method static e(): A |null
                     * @method f(): A  |  null
                     * @method A
                     *     |null g()
                     * @method I1 & I2 h()
                     * @method I1 &I2 i()
                     * @method void j(A |null $x, A | null $y)
                     * @method static k(): I1 &I2
                     * @method l(): A
                     *     |null
                     * @method m(): A |
                     *     null
                     */
                    class Child extends ParentClass {}

                    $a = Child::a();
                    $b = Child::b();
                    $c = Child::c();
                    $d = (new Child)->d();
                    $e = Child::e();
                    $f = (new Child)->f();
                    $g = (new Child)->g();
                    $h = (new Child)->h();
                    $i = (new Child)->i();
                    (new Child)->j(null, null);
                    $k = Child::k();
                    $l = (new Child)->l();
                    $m = (new Child)->m();',
                'assertions' => [
                    '$a' => 'A|null',
                    '$b' => 'A|null',
                    '$c' => 'A|null',
                    '$d' => 'A|null',
                    '$e' => 'A|null',
                    '$f' => 'A|null',
                    '$g' => 'A|null',
                    '$h' => 'I1&I2',
                    '$i' => 'I1&I2',
                    '$k' => 'I1&I2',
                    '$l' => 'A|null',
                    '$m' => 'A|null',
                ],
            ],
            'traitPseudoMethodYieldsToMethodOfAnotherTraitOrOfTheClass' => [
                'code' => '<?php
                    /**
                     * @method static foo(int $x)
                     * @method static string bar()
                     */
                    trait PseudoTrait {}

                    trait RealTrait {
                        public function foo(?int $x = null): int {
                            return 1;
                        }
                    }

                    class A {
                        use PseudoTrait, RealTrait;
                    }

                    class B {
                        use RealTrait, PseudoTrait;
                    }

                    class C {
                        use PseudoTrait;

                        public function foo(?int $x = null): int {
                            return 1;
                        }

                        public static function bar(): int {
                            return 1;
                        }
                    }

                    $a = (new A)->foo();
                    $b = (new B)->foo();
                    $c = (new C)->foo();
                    $d = C::bar();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                    '$d===' => 'int',
                ],
            ],
            'selfInMethodTagOfTraitIsTheClassUsingIt' => [
                'code' => '<?php
                    /**
                     * @method void each(callable(self): void $callback)
                     * @method self me()
                     */
                    trait Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Magic;

                        public function use(): void {}
                    }

                    final class SmallItem extends Item {}

                    function run(Item $item, SmallItem $small): void {
                        $item->each(function (Item $checked): void {
                            $checked->use();
                        });

                        $small->each(function ($checked): void {
                            /** @psalm-check-type-exact $checked = Item */;
                        });
                        $me = $small->me();
                        /** @psalm-check-type-exact $me = Item */;
                        $closure = $small->me(...);
                        $from_closure = $closure();
                        /** @psalm-check-type-exact $from_closure = Item */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInMethodTagOfTraitUsedAgainByAChildOrThroughAnotherTrait' => [
                'code' => '<?php
                    /**
                     * @method self me()
                     */
                    trait Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Magic;
                    }

                    final class Again extends Item {
                        use Magic;
                    }

                    trait Outer {
                        use Magic;
                    }

                    final class Nested {
                        use Outer;
                    }

                    $again = (new Again())->me();
                    $nested = (new Nested())->me();',
                'assertions' => [
                    '$again===' => 'Again',
                    '$nested===' => 'Nested',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInMethodTagOfNestedAliasedTraitIsTheClassUsingIt' => [
                'code' => '<?php
                    /** @method self me() */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class_alias(Tags::class, TagsAlias::class);

                    trait Outer {
                        use TagsAlias;
                    }

                    class_alias(Outer::class, OuterAlias::class);

                    class Item {
                        use OuterAlias;
                    }

                    final class Child extends Item {}

                    $me = (new Child())->me();',
                'assertions' => ['$me===' => 'Item'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentInMethodTagOfTraitIsTheParentOfTheClassUsingIt' => [
                'code' => '<?php
                    /**
                     * @method void withParent(callable(parent): void $callback)
                     * @method parent up()
                     */
                    trait Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Base {
                        public function ofBase(): void {}
                    }

                    final class Item extends Base {
                        use Magic;
                    }

                    function run(Item $item): void {
                        $item->withParent(function ($checked): void {
                            $checked->ofBase();
                        });
                        $item->up()->ofBase();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'selfInStaticMethodTagParameterOfTrait' => [
                'code' => '<?php
                    /**
                     * @method static void take(self $item)
                     */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Tags;
                    }

                    final class Child extends Item {}

                    Child::take(new Item());

                    $class = Child::class;
                    $class::take(new Item());

                    /** @param class-string<Child> $class */
                    function takeItem(string $class): void {
                        $class::take(new Item());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInStaticMethodTagReturnOfTrait' => [
                'code' => '<?php
                    /**
                     * @method static self make()
                     * @method static static late()
                     */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Tags;
                    }

                    final class Child extends Item {}

                    $make = Child::make();
                    $late = Child::late();
                    $class = Child::class;
                    $from_class_string = $class::make();',
                'assertions' => [
                    '$make===' => 'Item',
                    '$late===' => 'Child',
                    '$from_class_string===' => 'Item',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentInStaticMethodTagReturnOfTrait' => [
                'code' => '<?php
                    /**
                     * @method static parent up()
                     */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Base {}

                    class Item extends Base {
                        use Tags;
                    }

                    final class Child extends Item {}

                    $up = Child::up();
                    $class = Child::class;
                    $from_class_string = $class::up();',
                'assertions' => ['$up===' => 'Base', '$from_class_string===' => 'Base'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInStaticMethodTagFirstClassCallableOfTrait' => [
                'code' => '<?php
                    /**
                     * @method static self make()
                     */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Tags;
                    }

                    final class Child extends Item {}

                    $make = Child::make(...);',
                'assertions' => ['$make===' => 'Closure[impure]():Item'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInMethodTagFirstClassCallableOfTraitThroughParent' => [
                'code' => '<?php
                    /** @method self me() */
                    trait Tags {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }

                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    class Item {
                        use Tags;
                    }

                    final class Child extends Item {
                        public function run(): void {
                            $me = parent::me(...);
                            /** @psalm-check-type-exact $me = Closure(): Item */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfInMethodTagOfTraitOfAMixin' => [
                'code' => '<?php
                    /**
                     * @method void each(callable(self): void $callback)
                     * @method self me()
                     */
                    trait Magic {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    final class Target {
                        use Magic;

                        public function use(): void {}
                    }

                    /**
                     * @mixin Target
                     */
                    final class Host {
                        /** @param array<mixed> $args */
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    function run(Host $host): void {
                        $host->me()->use();

                        $each = $host->each(...);
                        $each(function (Target $checked): void {
                            $checked->use();
                        });
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentPseudoMethodYieldsToMethodOfATraitOfTheChild' => [
                'code' => '<?php
                    /** @method static foo(int $x) */
                    class ParentClass {}

                    trait RealTrait {
                        public function foo(?int $x = null): int {
                            return 1;
                        }
                    }

                    class Child extends ParentClass {
                        use RealTrait;
                    }

                    $a = (new Child)->foo();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'parentInterfacePseudoMethodYieldsToMethodOfTheInterface' => [
                'code' => '<?php
                    /** @method string foo() */
                    interface ParentInterface {}

                    interface ChildInterface extends ParentInterface {
                        public function foo(): int;
                    }

                    function f(ChildInterface $i): int {
                        return $i->foo();
                    }',
            ],
            'methodOfAnInterfaceWinsOverTheMethodTagAParentInterfaceHasForItsOwnMethod' => [
                'code' => '<?php
                    /**
                     * @method non-empty-string foo()
                     * @method non-empty-string bar()
                     */
                    interface ParentInterface {
                        public function foo(): string;
                        public function bar(): string;
                    }

                    interface ChildInterface extends ParentInterface {
                        /** @return numeric-string */
                        public function foo(): string;
                    }

                    interface GrandChildInterface extends ChildInterface {}

                    function f(ChildInterface $child, GrandChildInterface $grand_child): void {
                        $foo = $child->foo();
                        $bar = $child->bar();
                        $grand_child_foo = $grand_child->foo();
                        /** @psalm-check-type-exact $foo = numeric-string */;
                        /** @psalm-check-type-exact $bar = non-empty-string */;
                        /** @psalm-check-type-exact $grand_child_foo = numeric-string */;
                    }',
            ],
            'staticPseudoMethodOfAParentOrInterfaceYieldsToMethodOfTheClass' => [
                'code' => '<?php
                    /** @method static string foo() */
                    class ParentClass {}

                    /** @method static string foo() */
                    interface SomeInterface {}

                    trait RealTrait {
                        public static function foo(): int {
                            return 1;
                        }
                    }

                    class A extends ParentClass {
                        use RealTrait;
                    }

                    class B extends ParentClass {
                        public static function foo(): int {
                            return 1;
                        }
                    }

                    class C implements SomeInterface {
                        use RealTrait;
                    }

                    $a = A::foo();
                    $b = B::foo();
                    $c = C::foo();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                ],
            ],
            'pseudoMethodStillDescribesANonPublicMethodReachedThroughMagicMethods' => [
                'code' => '<?php
                    /**
                     * @method string foo(string $x)
                     * @method static string bar()
                     */
                    trait PseudoTrait {}

                    abstract class A {
                        use PseudoTrait;

                        abstract protected function foo(string $x): int;

                        abstract protected static function bar(): int;

                        public function __call(string $name, array $args) {
                            return null;
                        }

                        public static function __callStatic(string $name, array $args) {
                            return null;
                        }
                    }

                    /** @method static string baz() */
                    abstract class ParentClass {
                        public static function __callStatic(string $name, array $args) {
                            return null;
                        }
                    }

                    abstract class Child extends ParentClass {
                        abstract protected static function baz(): int;
                    }

                    abstract class GrandParentClass {
                        abstract protected static function qux(): int;

                        public static function __callStatic(string $name, array $args) {
                            return null;
                        }
                    }

                    /** @method static string qux() */
                    interface SomeInterface {}

                    abstract class GrandChild extends GrandParentClass implements SomeInterface {}

                    function foo(A $a): string {
                        return $a->foo("x");
                    }

                    function bar(): string {
                        return A::bar();
                    }

                    function baz(): string {
                        return Child::baz();
                    }

                    function qux(): string {
                        return GrandChild::qux();
                    }',
            ],
            'methodOfAParentInterfaceWinsOverPseudoMethodOfAnother' => [
                'code' => '<?php
                    /** @method string foo() */
                    interface PseudoInterface {}

                    interface RealInterface {
                        public function foo(): int;
                    }

                    interface ChildInterface extends PseudoInterface, RealInterface {}

                    interface GrandParentInterface {
                        public function bar(): int|string;
                    }

                    /** @method int bar() */
                    interface ParentInterface extends GrandParentInterface {}

                    interface GrandChildInterface extends ParentInterface {}

                    function foo(ChildInterface $i): int {
                        return $i->foo();
                    }

                    function bar(GrandChildInterface $i): int {
                        return $i->bar();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pseudoMethodOfTheClassOrOfItsTraitWinsOverOneOfTheParent' => [
                'code' => '<?php
                    /** @method int foo() */
                    class ParentClass {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    /** @method string foo() */
                    trait PseudoTrait {}

                    /** @method string foo() */
                    class A extends ParentClass {}

                    class B extends ParentClass {
                        use PseudoTrait;
                    }

                    $a = (new A)->foo();
                    $b = (new B)->foo();',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'string',
                ],
            ],
            'pseudoMethodOfATraitOrOfTheParentStillOverridesMethodOfTheGrandparent' => [
                'code' => '<?php
                    class GrandParentClass {
                        public function foo(?int $x = null): int|string {
                            return 1;
                        }
                    }

                    /** @method int foo(?int $x = null) */
                    trait PseudoTrait {}

                    class A extends GrandParentClass {
                        use PseudoTrait;
                    }

                    /** @method int foo(?int $x = null) */
                    class ParentClass extends GrandParentClass {}

                    class B extends ParentClass {}

                    $a = (new A)->foo();
                    $b = (new B)->foo();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentPseudoMethodYieldsToPrivateMethodOfTheChildWhereItIsVisible' => [
                'code' => '<?php
                    /** @method int product() */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    final class Child extends ParentClass {
                        public function test(): string {
                            return $this->product();
                        }

                        private function product(): string {
                            return "Screen";
                        }
                    }

                    $a = (new Child)->product();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'pseudoMethodOfATraitOfTheParentYieldsToPrivateMethodOfTheChildWhereItIsVisible' => [
                'code' => '<?php
                    /** @method int product() */
                    trait PseudoTrait {}

                    class ParentClass {
                        use PseudoTrait;

                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    final class Child extends ParentClass {
                        public function test(): string {
                            return $this->product();
                        }

                        private function product(): string {
                            return "Screen";
                        }
                    }

                    $a = (new Child)->product();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'parentPseudoMethodYieldsToProtectedMethodOfTheChildWhereItIsVisible' => [
                'code' => '<?php
                    /** @method int product() */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    class Child extends ParentClass {
                        public function test(): string {
                            return $this->product();
                        }

                        protected function product(): string {
                            return "Screen";
                        }
                    }

                    final class GrandChild extends Child {
                        public function test2(): string {
                            return $this->product();
                        }
                    }

                    $a = (new Child)->product();
                    $b = (new GrandChild)->product();',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                ],
            ],
            'parentPseudoMethodYieldsToTraitMethodTheChildMakesPrivate' => [
                'code' => '<?php
                    /** @method int product() */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    trait RealTrait {
                        public function product(): string {
                            return "Screen";
                        }
                    }

                    final class Child extends ParentClass {
                        use RealTrait {
                            product as private;
                        }

                        public function test(): string {
                            return $this->product();
                        }
                    }',
            ],
            'pseudoMethodOfTheClassYieldsToItsPrivateMethodWhereItIsVisible' => [
                'code' => '<?php
                    /** @method int product() */
                    final class A {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }

                        public function test(): string {
                            return $this->product();
                        }

                        private function product(): string {
                            return "Screen";
                        }
                    }

                    $a = (new A)->product();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'parentStaticPseudoMethodYieldsToPrivateStaticMethodOfTheChildWhereItIsVisible' => [
                'code' => '<?php
                    /** @method static int product() */
                    class ParentClass {
                        public static function __callStatic(string $name, array $args): int {
                            return 1;
                        }
                    }

                    final class Child extends ParentClass {
                        public static function test(): string {
                            return self::product();
                        }

                        public static function test2(): string {
                            return static::product();
                        }

                        private static function product(): string {
                            return "Screen";
                        }
                    }

                    $a = Child::product();',
                'assertions' => [
                    '$a===' => 'int',
                ],
            ],
            'childPseudoMethodRefinesProtectedMethodOfTheParent' => [
                'code' => '<?php
                    interface UserInterface {}

                    final class User implements UserInterface {}

                    abstract class AbstractController {
                        protected function getUser(): ?UserInterface {
                            return null;
                        }

                        protected static function make(): ?UserInterface {
                            return null;
                        }
                    }

                    /**
                     * @method User getUser()
                     * @method static User make()
                     */
                    final class MyController extends AbstractController {
                        public function index(): User {
                            return $this->getUser();
                        }

                        public static function s(): User {
                            return self::make();
                        }

                        public static function s2(): User {
                            return static::make();
                        }
                    }',
            ],
            'pseudoMethodOfTheChildWinsOverInheritedProtectedMethodWithAPseudoMethodOfTheParent' => [
                'code' => '<?php
                    /** @method int product() */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    class Child extends ParentClass {
                        protected function product(): string {
                            return "Screen";
                        }
                    }

                    /** @method float product() */
                    final class GrandChild extends Child {
                        public function test(): float {
                            return $this->product();
                        }
                    }',
            ],
            'parentPseudoMethodYieldsToPrivateMethodOfTheChildInFirstClassCallable' => [
                'code' => '<?php
                    /**
                     * @method int product()
                     * @method static int staticProduct()
                     */
                    class ParentClass {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }

                        public static function __callStatic(string $name, array $args): int {
                            return 1;
                        }
                    }

                    final class Child extends ParentClass {
                        /** @return Closure(): string */
                        public function test(): Closure {
                            return $this->product(...);
                        }

                        /** @return Closure(): string */
                        public static function test2(): Closure {
                            return self::staticProduct(...);
                        }

                        private function product(): string {
                            return "Screen";
                        }

                        private static function staticProduct(): string {
                            return "Screen";
                        }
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
            'callChecksAnArgumentAfterTheParamsOfAShorterMethodTagAgainstTheMethod' => [
                'code' => '<?php
                    interface Meta {}
                    interface OrmMeta extends Meta {}

                    interface Manager {
                        /** @param class-string $className */
                        public function get(string $className, int $depth = 0): Meta;
                    }

                    /**
                     * @method OrmMeta get(string $className)
                     */
                    interface OrmManager extends Manager {}

                    function f(OrmManager $m): void {
                        $m->get("hello", "deep");
                    }',
                'error_message' => 'InvalidScalarArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:42',
                'error_levels' => ['MethodSignatureMismatch'],
            ],
            'callKeepsTheParamTypeOfAMethodWhoseMethodTagLeavesItUntyped' => [
                'code' => '<?php
                    class Base {
                        public function get(int $a): object {
                            return new stdClass;
                        }
                    }

                    /**
                     * @method stdClass get($a)
                     */
                    final class Child extends Base {}

                    (new Child)->get("x");',
                'error_message' => 'InvalidScalarArgument',
            ],
            'callIsCheckedAgainstTheParamsOfAMethodTagOverridingAParentMethod' => [
                'code' => '<?php
                    interface ObjectManager {
                        public function getClassMetadata(string $className): object;
                    }

                    /**
                     * @method stdClass getClassMetadata(non-empty-string $className)
                     */
                    interface EntityManagerInterface extends ObjectManager {}

                    function f(EntityManagerInterface $em): void {
                        $em->getClassMetadata("");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'callIsCheckedAgainstTheParamsOfAMethodDeclaredNextToItsMethodTag' => [
                'code' => '<?php
                    /**
                     * @method ForeignKey onDelete(string $action)
                     */
                    class ForeignKey {
                        /** @param "cascade"|"restrict" $action */
                        public function onDelete(string $action): ForeignKey {
                            echo $action;
                            return $this;
                        }
                    }

                    (new ForeignKey)->onDelete("cascad");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:48',
            ],
            'callIsCheckedAgainstTheParamsOfAParentMethodDeclaredNextToItsMethodTag' => [
                'code' => '<?php
                    /**
                     * @method ForeignKey onDelete(string $action)
                     */
                    class ForeignKey {
                        /** @param "cascade"|"restrict" $action */
                        public function onDelete(string $action): ForeignKey {
                            echo $action;
                            return $this;
                        }
                    }

                    final class ForeignId extends ForeignKey {}

                    (new ForeignId)->onDelete("cascad");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:47',
            ],
            'callIsCheckedAgainstTheParamsOfAnInterfaceMethodDeclaredBelowItsMethodTag' => [
                'code' => '<?php
                    /**
                     * @method string find(string $name)
                     */
                    interface Finds {
                        public function find(string $name): string;
                    }

                    interface FindsByClass extends Finds {
                        /** @param non-empty-string $name */
                        public function find(string $name): string;
                    }

                    function f(FindsByClass $finder): void {
                        $finder->find("");
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:39',
                'error_levels' => ['MoreSpecificImplementedParamType'],
            ],
            'namedArgumentOfAMethodTagThatRenamesTheParamIsNotAParamOfTheMethod' => [
                'code' => '<?php
                    interface ObjectManager {
                        public function getClassMetadata(string $className): object;
                    }

                    /**
                     * @method stdClass getClassMetadata(string $name)
                     */
                    interface EntityManagerInterface extends ObjectManager {}

                    function f(EntityManagerInterface $em): void {
                        $em->getClassMetadata(name: "hello");
                    }',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callIsCheckedAgainstTheParamsOfAMethodTagThatSwapsThem' => [
                'code' => '<?php
                    interface Pair {
                        public function set(string $key, int $value): void;
                    }

                    /**
                     * @method void set(int $value, string $key)
                     */
                    interface SwappedPair extends Pair {}

                    function f(SwappedPair $p): void {
                        $p->set("key", 1);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:33 - Argument 1 of SwappedPair::set expects int',
                'error_levels' => ['ImplementedParamTypeMismatch'],
            ],
            'staticMethodOverridingAParentPseudoMethodWithAnotherParamType' => [
                'code' => '<?php
                    /**
                     * @method static void create(array $a)
                     */
                    class Model {
                        public static function __callStatic(string $method, array $params) {}
                    }

                    final class FooModel extends Model {
                        public static function create(object $x): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:62',
            ],
            'methodOverridingAParentPseudoMethodWithAnotherReturnType' => [
                'code' => '<?php
                    /**
                     * @method int count()
                     */
                    class Model {
                        public function __call(string $method, array $params) {}
                    }

                    final class FooModel extends Model {
                        public function count(): string {
                            return "";
                        }
                    }',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:50',
            ],
            'traitMethodOverridingAParentPseudoMethodWithAnotherParamType' => [
                'code' => '<?php
                    /**
                     * @method void make(array $a)
                     */
                    class Model {
                        public function __call(string $method, array $params) {}
                    }

                    trait T {
                        public function make(object $x): void {}
                    }

                    final class FooModel extends Model {
                        use T;
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'methodOverridingAParentPseudoMethodWithFewerParameters' => [
                'code' => '<?php
                    /**
                     * @method static plus(int $days = 0, ?int $anchor_day = null)
                     */
                    class Date {
                        public function __call(string $method, array $params) {}
                    }

                    final class MyDate extends Date {
                        public function plus(int $days = 0): static {
                            return $this;
                        }
                    }',
                'error_message' => 'MethodSignatureMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:25 - Method MyDate::plus has fewer parameters than parent method Date::plus',
            ],
            'methodOverridingAGrandparentPseudoMethodWithAnotherParamType' => [
                'code' => '<?php
                    /**
                     * @method void send(string $s)
                     */
                    class Base {
                        public function __call(string $method, array $params) {}
                    }

                    class Middle extends Base {}

                    final class Child extends Middle {
                        public function send(int $s): void {}
                    }',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:50',
            ],
            'methodOverridingAParentPseudoMethodWithANarrowerParamType' => [
                'code' => '<?php
                    /**
                     * @method static plus(int|float $days = 0)
                     */
                    class Date {
                        public function __call(string $method, array $params) {}
                    }

                    final class MyDate extends Date {
                        public function plus(int $days = 0): static {
                            return $this;
                        }
                    }',
                'error_message' => 'MoreSpecificImplementedParamType - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:50 - Argument 1 of MyDate::plus has the more specific type \'int\', expecting \'float|int\' as defined by Date::plus',
            ],
            'methodParamWithTheByReferenceMarkerIsPassedByReference' => [
                'code' => '<?php
                    interface I1 {}

                    /**
                     * @method void byRef(I1 &$x)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    function f(C $c): void {
                        $c->byRef(new class implements I1 {});
                    }',
                'error_message' => 'InvalidPassByReference',
            ],
            'methodParamAfterANestedArrayDefaultIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method void m(array $x = ["a" => ["b", "c"]], int $y = 5)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new C())->m([], "s");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:38 - Argument 2 of m expects int, but \'s\' provided',
            ],
            'methodParamAfterACommentIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method int m(
                     *     int $a = 5, // it\'s the first
                     *     // the second
                     *
                     *     array $b = [
                     *         1, // one
                     *     ],
                     *     int $c = 6
                     * )
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new C())->m(1, [], "s");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:41 - Argument 3 of m expects int, but \'s\' provided',
            ],
            'defaultOfACallableTemplateIsNotTheOneOfTheMethodParam' => [
                'code' => '<?php
                    /** @method int m(callable<T = int>(T): T $a, int $b = 1) */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new C())->m(1, 2);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34 - Argument 1 of m expects callable[impure]<T = int>(T):T, but 1 provided',
            ],
            'unclosedMethodParamsAfterADefault' => [
                'code' => '<?php
                    /** @method int m(int $a = 5, int */
                    final class C {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:33 - m(int $a=5,int is not a valid method: Unterminated method',
            ],
            'methodParamAfterADefaultWithConstantsIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method void m(array $x = [self::A, "b"], int $y = 5)
                     */
                    final class C {
                        public const A = 1;

                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new C())->m([], "s");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - Argument 2 of m expects int, but \'s\' provided',
            ],
            'duplicateMethodParamIsReportedOnTheTag' => [
                'code' => '<?php
                    /**
                     * @method int first()
                     * @method void m(int $a, int $a)
                     */
                    final class C {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }',
                'error_message' => 'DuplicateParam - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:',
            ],
            'methodParamWithMoreThanThreeStringLiteralsIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method void lock(\'none\'|\'shared\'|\'default\'|\'exclusive\' $mode)
                     */
                    final class Foo {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new Foo())->lock(\'other\');',
                'error_message' => 'Argument 1 of lock expects \'default\'|\'exclusive\'|\'none\'|\'shared\', but \'other\' provided',
            ],
            'methodParamWithMoreThanThreeIntLiteralsIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method void level(1|2|3|4 $level)
                     */
                    final class Foo {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new Foo())->level(5);',
                'error_message' => 'Argument 1 of level expects 1|2|3|4, but 5 provided',
            ],
            'methodParamWithMoreThanThreeLiteralsInAShapeIsEnforced' => [
                'code' => '<?php
                    /**
                     * @method void set(array{mode: \'a\'|\'b\'|\'c\'|\'d\'} $options)
                     */
                    final class Foo {
                        public function __call(string $name, array $args) {
                            return null;
                        }
                    }

                    (new Foo())->set(["mode" => "e"]);',
                'error_message' => 'InvalidArgument',
            ],
            'staticInTheParamsOfAMethodTagRejectsAnotherClass' => [
                'code' => '<?php
                    /**
                     * @method ($other is null ? int : string) compare(static|null $other = null)
                     * @method ($callback is null ? int : string) tap((callable(static): mixed)|null $callback = null)
                     */
                    final class MagicBox {
                        public function __call(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    final class Other {}

                    function compared(MagicBox $box): void {
                        $box->compare(new Other());
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAMethodTagOfAnInterfaceMayBeAnotherImplementation' => [
                'code' => '<?php
                    /** @method ($o is null ? int : string) cmp(static|null $o = null) */
                    interface MBox {}

                    final class MBoxB implements MBox {}

                    function f(MBox $b, MBoxB $other): void {
                        $b->cmp($other);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodTagCalledOnAnObjectMayBeASubclass' => [
                'code' => '<?php
                    /** @method static int make(static $o) */
                    class SM {
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    final class SMB extends SM {}

                    function f(SM $o, SMB $smb): void {
                        $o::make($smb);
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodTagCalledThroughSelfMayBeASubclass' => [
                'code' => '<?php
                    /** @method static int make(static $o) */
                    class SM {
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }

                        public static function viaSelf(SM $o): void {
                            self::make($o);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodTagCalledThroughParentMayBeASubclass' => [
                'code' => '<?php
                    /** @method static int make(static $o) */
                    class SM {
                        public static function __callStatic(string $name, array $args): mixed {
                            throw new RuntimeException();
                        }
                    }

                    class SMC extends SM {
                        public static function viaParent(SM $o): void {
                            parent::make($o);
                        }
                    }',
                'error_message' => 'ArgumentTypeCoercion',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'intersectionTypeOfAMethodParamIsEnforced' => [
                'code' => '<?php
                    interface I1 {}
                    interface I2 {}

                    /**
                     * @method int m(I1&I2 $x)
                     */
                    final class C {
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    function f(I1 $a): void {
                        (new C())->m($a);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'methodParamOfAShapeIsEnforced' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method static foo(array{k: int, l?: string} $x)
                     */
                    final class Foo
                    {
                        public function __call(string $name, array $arguments): static
                        {
                            return $this;
                        }
                    }

                    function test(Foo $foo): void
                    {
                        $foo->foo(['k' => 'x']);
                    }
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:15',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodParamOfANonEmptyArrayRejectsAnEmptyOne' => [
                'code' => '<?php
                    /**
                     * @method void takes(non-empty-array<string, int> $values)
                     */
                    class A {
                        public function __call(string $name, array $args) {}
                    }

                    (new A())->takes([]);',
                'error_message' => 'InvalidArgument',
            ],
            'methodParamOfAnIterableIntersectionRejectsAnIterableAlone' => [
                'code' => '<?php
                    /**
                     * @method void takes(iterable<string, int>&Countable $values)
                     */
                    class A {
                        public function __call(string $name, array $args) {}
                    }

                    /** @param Generator<string, int> $values */
                    function f(Generator $values): void {
                        (new A())->takes($values);
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'methodParamOfAnUnsealedShapeChecksItsFallbackTypes' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method void take(array{a: int, ...<string, string>} $x)
                     */
                    final class A {
                        public function __call(string $n, array $a): void {}
                    }

                    function f(A $o): void {
                        $o->take(['a' => 1, 'b' => []]);
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodParamOfAnUnsealedListChecksItsFallbackType' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method void take(list{int, ...<string>} $x)
                     */
                    final class A {
                        public function __call(string $n, array $a): void {}
                    }

                    function f(A $o): void {
                        $o->take([1, []]);
                    }
                    PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodParamOfACallableWithASpreadFirstKeepsTheSpreadInTheCallable' => [
                'code' => <<<'PHP'
                    <?php
                    /**
                     * @method void register(callable(...$args) $callback)
                     */
                    final class A {
                        public function __call(string $n, array $a): void {}
                    }

                    function f(A $o): void {
                        $o->register(1);
                    }
                    PHP,
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:18 - Argument 1 of register expects callable[impure](mixed...), but 1 provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overloadWithAStaticParamReportsTheCoercionForAnObjectOfANonFinalReceiver' => [
                'code' => '<?php
                    /**
                     * @method int pick(static $o)
                     * @method string pick(int $o)
                     */
                    interface PickI {}

                    function f(PickI $i): void {
                        $i->pick($i);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34 - '
                    . 'Argument 1 of pick expects PickI&static, but parent type PickI provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'overloadWithAStaticParamIsNotChosenForAnUnrelatedObject' => [
                'code' => '<?php
                    /**
                     * @method int pick(static $o)
                     * @method string pick(int $o)
                     */
                    interface PickI {}

                    function f(PickI $i): void {
                        $i->pick(new stdClass());
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:34 - '
                    . 'Argument 1 of pick expects int, but stdClass provided',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'magicMethodOverloadReportsAMethodOfAnotherResult' => [
                'code' => '<?php
                    final class PagedResult {
                        public function getPageCount(): int {
                            return 1;
                        }
                    }

                    final class PlainResult {
                        public function getAllRecords(): array {
                            return [];
                        }
                    }

                    /**
                     * @method PagedResult search(int $page)
                     * @method PlainResult search(string $query)
                     */
                    final class Searcher {
                        public function __call(string $name, array $args): object {
                            return new PlainResult();
                        }
                    }

                    (new Searcher())->search(1)->getAllRecords();',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:50 - '
                    . 'Method PagedResult::getAllRecords does not exist',
            ],
            'magicMethodOverloadWithoutAMatchingOneReportsTheLastDeclared' => [
                'code' => '<?php
                    /**
                     * @method int pick(string $a)
                     * @method string pick(int $a)
                     * @method float pick(bool $a)
                     */
                    final class Many {
                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    (new Many())->pick(1.5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40 - '
                    . 'Argument 1 of pick expects bool, but float(1.5) provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticMagicMethodOverloadWithoutAMatchingOneReportsTheLastDeclared' => [
                'code' => '<?php
                    /**
                     * @method static int load(string $id)
                     * @method static string load(int $id)
                     * @method static float load(bool $id)
                     */
                    final class Repository {
                        public static function __callStatic(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    Repository::load(1.5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:38 - '
                    . 'Argument 1 of Repository::load expects bool, but float(1.5) provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invalidMagicMethodKeepsItsNameInTheMessage' => [
                'code' => '<?php
                    /**
                     * @method callable(int)
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:27 - callable(int) is not a valid method',
            ],
            'wildcardPurityPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method int run(Closure[_](): int $f)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->run(function (): int {
                            echo "x";
                            return 1;
                        });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'firstClassCallableOfAPseudoMethodWithWildcardPurityStaysImpure' => [
                'code' => '<?php
                    /** @method int run(Closure[_](): int $f) */
                    final class Runner
                    {
                        /**
                         * @param list<mixed> $args
                         * @psalm-pure
                         */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @param Closure(): int $f
                     * @psalm-pure
                     */
                    function run(Runner $runner, Closure $f): int
                    {
                        $run = $runner->run(...);

                        return $run($f);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodWithWildcardPurityWithoutReturnTypeStaysImpure' => [
                'code' => '<?php
                    /** @method run(Closure[_](): int $f) */
                    final class Runner
                    {
                        /**
                         * @param list<mixed> $args
                         * @psalm-pure
                         */
                        public function __call(string $name, array $args): int
                        {
                            return 1;
                        }
                    }

                    /**
                     * @param Closure(): int $f
                     * @psalm-pure
                     */
                    function run(Runner $runner, Closure $f): int
                    {
                        $run = $runner->run(...);

                        return $run($f);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPseudoMethodRefiningAMethodWithWildcardPurityStaysImpure' => [
                'code' => '<?php
                    /** @method static int run(Closure(): int $f) */
                    final class Runner
                    {
                        /**
                         * @param Closure[_](): int $f
                         * @psalm-pure
                         */
                        public static function run(Closure $f): int
                        {
                            return $f();
                        }
                    }

                    /**
                     * @param Closure(): int $f
                     * @psalm-pure
                     */
                    function run(Closure $f): int
                    {
                        $run = Runner::run(...);

                        return $run($f);
                    }',
                'error_message' => 'ImpureFunctionCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'wildcardPurityNestedPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method int runAll(list<Closure[_](): int> $fs)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->runAll([function (): int {
                            echo "x";
                            return 1;
                        }]);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'wildcardPurityWithoutReturnTypePropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method runWithoutReturnType(Closure[_](): int $f)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->runWithoutReturnType(function (): int {
                            echo "x";
                            return 1;
                        }) ? 1 : 0;
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'wildcardPurityInFirstOfTwoParamsPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method int runBoth(Closure[_](): int $f, Closure[_](): int $g)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->runBoth(function (): int {
                            echo "x";
                            return 1;
                        }, fn(): int => 2);
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'wildcardPurityInSecondOfTwoParamsPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method int runBoth(Closure[_](): int $f, Closure[_](): int $g)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->runBoth(fn(): int => 1, function (): int {
                            echo "x";
                            return 1;
                        });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'wildcardPurityOnlyInSecondParamPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method int runSecond(int $x, Closure[_](): int $g)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->runSecond(1, function (): int {
                            echo "x";
                            return 1;
                        });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'staticWildcardPurityOnlyInSecondParamPropagatesImpureClosure' => [
                'code' => '<?php
                    /**
                     * @method static int runSecond(int $x, Closure[_](): int $g)
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public static function __callStatic(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(): int {
                        return Runner::runSecond(1, function (): int {
                            echo "x";
                            return 1;
                        });
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'wildcardPurityInReturnType' => [
                'code' => '<?php
                    /**
                     * @method Closure[_](): int make()
                     */
                    final class Runner {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): int {
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return 1;
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'callNeedsMagicMethodCapabilities' => [
                'code' => '<?php
                    /** @method int run() */
                    final class Runner {
                        public function __call(string $name, array $args): int {
                            echo $name;
                            return 1;
                        }
                    }

                    /** @psalm-pure */
                    function bad(Runner $r): int {
                        return $r->run();
                    }',
                'error_message' => 'ImpureMethodCall',
            ],
            'unparsableReturnTypeAfterParams' => [
                'code' => '<?php
                    /**
                     * @method foo(): bool!
                     */
                    abstract class A {}',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:36 - foo():bool! is not a valid method: Invalid type',
            ],
            'annotationWithBadDocblock' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method string getString(\)
                     */
                    class Child extends ParentClass {}',
                'error_message' => 'InvalidDocblock',
            ],
            'annotationWithByRefParam' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method string getString(&$a)
                     */
                    class Child extends ParentClass {}',
                'error_message' => 'InvalidDocblock',
            ],
            'annotationWithSealed' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method string getString()
                     */
                    class Child extends ParentClass {}

                    $child = new Child();
                    $child->getString();
                    $child->foo();',
                'error_message' => 'UndefinedMagicMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:29 - Magic method Child::foo does not exist',
            ],
            'callOnAUnionWithAClassWhoseSealedMagicCallRefusesItIsStillReported' => [
                'code' => '<?php
                    final class Dao {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): static {
                            return $this;
                        }
                    }

                    final class Sql {
                        public function where(string $value): Sql {
                            return $this;
                        }
                    }

                    function query(Dao|Sql $query): Dao|Sql {
                        return $query->where("b");
                    }',
                'error_message' => 'UndefinedMagicMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:40 - Magic method Dao::where does not exist',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'annotationInvalidArg' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method setString(int $integer)
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setString("five");',
                'error_message' => 'InvalidArgument',
            ],
            'tooFewArgumentsOfAMethodTagAreReportedOnItsName' => [
                'code' => '<?php
                    /**
                     * @method static first()
                     * @method static second(int $i)
                     */
                    final class Builder
                    {
                        /** @param list<mixed> $args */
                        public function __call(string $name, array $args): mixed
                        {
                            return $this;
                        }
                    }

                    (new Builder())
                        ->first()
                        ->second();',
                'error_message' => 'TooFewArguments - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:27',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unionAnnotationInvalidArg' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method setBool(string $foo, string|bool $bar)  :   bool dsa sada
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $b = $child->setBool("hello", 5);',
                'error_message' => 'InvalidArgument',
            ],
            'validAnnotationWithInvalidVariadicCall' => [
                'code' => '<?php
                    class ParentClass {
                        public function __call(string $name, array $args) {}
                    }

                    /**
                     * @method void setInts(int ...$foo) with some more text
                     */
                    class Child extends ParentClass {}

                    $child = new Child();

                    $child->setInts([1, 2, 3]);',
                'error_message' => 'InvalidArgument',
            ],
            'magicMethodOverridesParentWithDifferentReturnType' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /** @method D foo(string $s) */
                    class B extends A {}',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:33',
            ],
            'magicMethodOverridesParentWithDifferentParamType' => [
                'code' => '<?php
                    class C {}
                    class D extends C {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /** @method D foo(int $s) */
                    class B extends A {}',
                'error_message' => 'ImplementedParamTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:33',
            ],
            'magicMethodRepeatedInTheDocblockIsReportedOnItsLastLine' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /**
                     * @method C bar()
                     * @method D foo(string $s)
                     * @method C baz()
                     * @method D foo(string $s)
                     */
                    class B extends A {}',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32',
            ],
            'magicMethodMismatchIsReportedOnItsOwnDocblockOfASecondClass' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /**
                     * @method C foo(string $s)
                     * @method C bar()
                     * @method C baz()
                     * @method C qux()
                     */
                    class B extends A {}

                    /**
                     * @method C one()
                     * @method D foo(string $s)
                     */
                    class E extends A {}',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:',
            ],
            'magicMethodTextAlsoInTheDescriptionIsReportedOnTheTagLine' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /**
                     * Calls D foo(string $s) under the hood.
                     *
                     * @method C bar()
                     * @method D foo(string $s)
                     */
                    class B extends A {}',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:15:32',
            ],
            'magicMethodWithExtraSpacesIsReportedOnTheTagLine' => [
                'code' => '<?php
                    class C {}
                    class D {}

                    class A {
                        public function foo(string $s) : C {
                            return new C;
                        }
                    }

                    /**
                     * @method C bar()
                     * @method D   foo(string  $s)
                     */
                    class B extends A {}',
                'error_message' => 'ImplementedReturnTypeMismatch - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:32',
            ],
            'parseBadMethodAnnotation' => [
                'code' => '<?php
                    /**
                     * @method aaa
                     */
                    class AAA {
                        function __call() {
                            echo $b."\n";
                        }
                    }',
                'error_message' => 'InvalidDocblock',
            ],
            'methodwithDash' => [
                'code' => '<?php
                    /**
                     * A test class
                     *
                     * @method ClientInterface exchange-connect(array $options = [])
                     */
                    abstract class TestClassA {}',
                'error_message' => 'InvalidDocblock',
            ],
            'methodWithAmpersandAndSpace' => [
                'code' => '<?php
                    /**
                     * @method void alloc(string & $result)
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock',
            ],
            'methodParamFollowedByAnotherType' => [
                'code' => '<?php
                    /**
                     * @method void handle(int $value|string)
                     */
                    final class A {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodParamOfTypeThis' => [
                'code' => '<?php
                    /**
                     * @method void accept($this $value)
                     */
                    final class A {
                        public function __call(string $n, array $a): mixed {
                            return null;
                        }
                    }',
                'error_message' => 'InvalidDocblock',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodParamWithAnEllipsisInAnUnclosedGeneric' => [
                'code' => '<?php
                    /**
                     * @method void m(array<int...$x>)
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock',
            ],
            'methodParamWithAnEllipsisInAnUnclosedShape' => [
                'code' => '<?php
                    /**
                     * @method void m(array{a: int...$x})
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock',
            ],
            'methodParamWithAByReferenceMarkerInAnUnclosedGeneric' => [
                'code' => '<?php
                    /**
                     * @method void m(array<int &$x>)
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock',
            ],
            'methodParamWithAByReferenceMarkerInAnUnclosedShape' => [
                'code' => '<?php
                    /**
                     * @method void m(array{a: int &$x})
                     */
                    class Foo {}',
                'error_message' => 'InvalidDocblock',
            ],
            'inheritSealedMethods' => [
                'code' => '<?php
                    /**
                     * @psalm-seal-methods
                     */
                    class A {
                        public function __call(string $method, array $args) {}
                    }

                    class B extends A {}

                    $b = new B();
                    $b->foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'inheritSealedMethodsWithoutPrefix' => [
                'code' => '<?php
                    /**
                     * @seal-methods
                     */
                    class A {
                        public function __call(string $method, array $args) {}
                    }

                    class B extends A {}

                    $b = new B();
                    $b->foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'inheritSealedMethodsWithStatic' => [
                'code' => '<?php
                    /**
                     * @psalm-seal-methods
                     */
                    class A {
                        public static function __callStatic(string $method, array $args) {}
                    }

                    class B extends A {}
                    B::foo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'sealMethodsOfAClassWinsOverItsUnsealedParent' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class Proxy {
                        public function __call(string $_name, array $_arguments): void {}
                    }

                    /** @psalm-seal-methods */
                    final class Strict extends Proxy {}

                    (new Strict())->typo();',
                'error_message' => 'UndefinedMagicMethod',
            ],
            'lonelyMethod' => [
                'code' => '<?php
                    /**
                     * @method
                     */
                    class C {}',
                'error_message' => 'InvalidDocblock',
            ],
            'magicParentCallShouldNotPolluteContext' => [
                'code' => '<?php
                    /**
                     * @method baz(): Foo
                     */
                    class Foo
                    {
                        public function __call()
                        {
                            return new self();
                        }
                    }

                    class Bar extends Foo
                    {
                        public function baz(): Foo
                        {
                            parent::baz();
                            return $__tmp_parent_var__;
                        }
                    }',
                'error_message' => 'UndefinedVariable',
            ],
            'MagicMethodReturnTypesCheckedForClasses' => [
                'code' => '<?php
                    class A
                    {
                        public function a(int $className): int { return 0; }
                    }

                    /**
                     * @method stdClass a(int $a)
                     */
                    class B extends A {}
                    ',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'MagicMethodParamTypesCheckedForClasses' => [
                'code' => '<?php
                    class A
                    {
                        public function a(int $className): int { return 0; }
                    }

                    /**
                     * @method int a(string $a)
                     */
                    class B extends A {}
                    ',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'MagicMethodReturnTypesCheckedForInterfaces' => [
                'code' => '<?php
                    interface A
                    {
                        public function a(int $className): int;
                    }

                    /**
                     * @method stdClass a(int $a)
                     */
                    interface B extends A {}
                    ',
                'error_message' => 'ImplementedReturnTypeMismatch',
            ],
            'MagicMethodParamTypesCheckedForInterfaces' => [
                'code' => '<?php
                    interface A
                    {
                        public function a(string $className): int;
                    }

                    /**
                     * @method int a(int $a)
                     */
                    interface B extends A {}
                    ',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'SKIPPED-MagicMethodMadeConcreteChecksParams' => [ // #3871
                'code' => '<?php
                    /**
                     * @method static void create(array $x)
                     */
                    class Model {
                        public static function __callStatic(string $method, array $params) {
                        }
                    }

                    class FooModel extends Model {
                        public static function create(object $x): void {
                            $x;
                        }
                    }',
                'error_message' => 'ImplementedParamTypeMismatch',
            ],
            'staticInvocationWithMagicMethodFoo' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     */
                    class A {
                        // Has "magic methods"
                        public function __call(string $method, array $args) {}
                        public static function __callStatic(string $method, array $args) {}
                    }

                    A::foo();',
                'error_message' => 'InvalidStaticInvocation',
            ],
            'nonStaticSelfCallWithMagicMethodFoo' => [
                'code' => '<?php
                    /**
                     * @method string foo()
                     */
                    class A {
                        // Has "magic methods"
                        public function __call(string $method, array $args) {}
                        public static function __callStatic(string $method, array $args) {}
                    }

                    class B extends A {
                        public static function bar(): void {
                            self::foo();
                        }
                    }',
                'error_message' => 'NonStaticSelfCall',
            ],
            'staticInvocationWithInstanceMethodFoo' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {}

                        // Has "magic methods"
                        public function __call(string $method, array $args) {}
                        public static function __callStatic(string $method, array $args) {}
                    }

                    A::foo();',
                'error_message' => 'InvalidStaticInvocation',
            ],
            'nonStaticSelfCallWithInstanceMethodFoo' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {}

                        // Has "magic methods"
                        public function __call(string $method, array $args) {}
                        public static function __callStatic(string $method, array $args) {}
                    }

                    class B extends A {
                        public static function bar(): void {
                            self::foo();
                        }
                    }',
                'error_message' => 'NonStaticSelfCall',
            ],
            'suppressUndefinedMethodWithObjectCall_WithNotExistsFunc' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method int bar() */
                    class A {}
                    class B extends A {}

                    $obj = new B();

                    /** @psalm-suppress UndefinedMethod */
                    $a = $obj->bar(function_does_not_exist(123));
                    PHP,
                'error_message' => 'UndefinedFunction',
            ],
            'suppressUndefinedMethodWithStaticCall_WithNotExistsFunc' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method static int bar() */
                    class A {}
                    class B extends A {}

                    /** @psalm-suppress UndefinedMethod */
                    $a = B::bar(function_does_not_exist(123));
                    PHP,
                'error_message' => 'UndefinedFunction',
            ],
        ];
    }

    public function testSealAllMethodsWithoutFoo(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public function __call(string $method, array $args) {}
              }

              class B extends A {}

              $b = new B();
              $b->foo();
              ',
        );

        $error_message = 'UndefinedMagicMethod';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithoutFooWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public static function __callStatic(string $method, array $args) {}
              }

              class B extends A {}

              B::foo();
              ',
        );

        $error_message = 'UndefinedMagicMethod';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoSealAllMethods(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              /** @psalm-no-seal-properties */
              class A {
                public function __call(string $method, array $args) {}
              }

              class B extends A {}

              $b = new B();
              $b->foo();
              ',
        );

        $error_message = 'UndefinedMagicMethod';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNoSealAllMethodsWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              /** @psalm-no-seal-properties */
              class A {
                public static function __callStatic(string $method, array $args) {}
              }

              class B extends A {}

              B::foo();
              ',
        );

        $error_message = 'UndefinedMagicMethod';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFoo(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public function __call(string $method, array $args) {}
                public function foo(): void {}
              }

              class B extends A {}

              $b = new B();
              $b->foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFooWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public static function __callStatic(string $method, array $args) {}
                public static function foo(): void {}
              }

              class B extends A {}

              B::foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFooInSubclass(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public function __call(string $method, array $args) {}
              }

              class B extends A {
                public function foo(): void {}
              }

              $b = new B();
              $b->foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFooInSubclassWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public static function __callStatic(string $method, array $args) {}
              }

              class B extends A {
                public static function foo(): void {}
              }

              B::foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFooAnnotated(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              /** @method foo(): int */
              class A {
                public function __call(string $method, array $args) {}
              }

              class B extends A {}

              $b = new B();
              $b->foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsWithFooAnnotatedWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = true;

        $this->addFile(
            'somefile.php',
            '<?php
              /** @method static int foo() */
              class A {
                public static function __callStatic(string $method, array $args) {}
              }

              class B extends A {}

              B::foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsSetToFalse(): void
    {
        Config::getInstance()->seal_all_methods = false;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public function __call(string $method, array $args) {}
              }

              class B extends A {}

              $b = new B();
              $b->foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testSealAllMethodsSetToFalseWithStatic(): void
    {
        Config::getInstance()->seal_all_methods = false;

        $this->addFile(
            'somefile.php',
            '<?php
              class A {
                public static function __callStatic(string $method, array $args) {}
              }

              class B extends A {}

              B::foo();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testIntersectionTypeWhenMagicMethodDoesNotExistButIsProvidedBySecondType(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
              /** @method foo(): int */
              class A {
                public function __call(string $method, array $args) {}
              }

              class B {
                public function otherMethod(): void {}
              }

              /** @var A & B $b */
              $b = new B();
              $b->otherMethod();
              ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testIntersectionTypeWhenMethodDoesNotExistOnEither(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
              /** @method foo(): int */
              class A {
                public function __call(string $method, array $args) {}
              }

              class B {
                public function otherMethod(): void {}
              }

              /** @var A & B $b */
              $b = new B();
              $b->nonExistentMethod();
              ',
        );

        $error_message = 'UndefinedMagicMethod';
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error_message);
        $this->analyzeFile('somefile.php', new Context());
    }
}

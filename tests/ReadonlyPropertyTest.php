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

use const DIRECTORY_SEPARATOR;

final class ReadonlyPropertyTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testReadonlyPropertyWithoutANativeTypeIsReportedOnce(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final readonly class InAReadonlyClass {
                    /** @var string */
                    public $foo;

                    public function __construct() {
                        $this->foo = "";
                    }
                }

                final class Documented {
                    /** @var string */
                    public readonly $foo;

                    public function __construct() {
                        $this->foo = "";
                    }
                }

                final class Undocumented {
                    public readonly $foo;

                    public function __construct() {
                        $this->foo = "";
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'Properties of readonly classes must have a type',
                'Readonly property Documented::$foo must have a type',
                'Property Undocumented::$foo does not have a declared type - consider string',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testPromotedPropertyOfAReadonlyClassWithoutANativeTypeIsReportedOnce(): void
    {
        $this->project_analyzer->setPhpVersion('8.2', 'tests');
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final readonly class InAReadonlyClass {
                    /** @param string $foo */
                    public function __construct(public $foo) {}
                }

                final class Documented {
                    /** @param string $foo */
                    public function __construct(public readonly $foo) {}
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'Properties of readonly classes must have a type',
                'Readonly property Documented::$foo must have a type',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->message,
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
            'mutablePropertyReferencedInAnArrayLiteral' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public int $x, public readonly int $y) {}
                    }

                    function f(A $a): void {
                        $r = [&$a->x, $a->y];
                        $r[0] = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'mutablePropertyOfAnotherClassReferencedInAnArrayLiteralOfAClassWithAReadonlyOneOfTheSameName' => [
                'code' => '<?php
                    final class B {
                        public int $y = 0;
                    }

                    final class C {
                        public function __construct(public readonly int $y = 1) {}

                        public function run(B $b): array {
                            return [&$b->y];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'mutablePropertyOfAnotherClassPassedByReferenceInAClassWithAReadonlyOneOfTheSameName' => [
                'code' => '<?php
                    final class B {
                        public int $y = 0;
                    }

                    function change(int &$i): void {
                        $i = 2;
                    }

                    final class C {
                        public function __construct(public readonly int $y = 1) {}

                        public function run(B $b): void {
                            change($b->y);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyRedeclaredWhereItIsAllowed' => [ // #7767
                'code' => '<?php
                    class A {
                        private int $private = 1;
                        /** @readonly */
                        public int $documented = 1;

                        public function __construct(private readonly int $privateReadonly) {}

                        public function sum(): int {
                            return $this->private + $this->privateReadonly;
                        }
                    }

                    final class B extends A {
                        public int $privateReadonly = 1;
                        public int $documented = 2;

                        public function __construct(public readonly int $private) {
                            parent::__construct(1);
                        }
                    }

                    class P {
                        public function __construct(public readonly int $both) {}
                    }

                    final class Q extends P {
                        public function __construct(public readonly int $both) {}
                    }

                    abstract class AbstractHooked {
                        abstract public int $x { get; }
                    }

                    final class ReadonlyImpl extends AbstractHooked {
                        public function __construct(public readonly int $x) {}
                    }

                    interface HasY {
                        public int $y { get; }
                    }

                    final class ReadonlyInterfaceImpl implements HasY {
                        public function __construct(public readonly int $y) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyOfReadonlyClassSetInConstructorAndNormalClassUntouched' => [
                'code' => '<?php
                    readonly class Service
                    {
                        public string $t;

                        public function __construct(private string $s)
                        {
                            $this->t = $s;
                        }
                    }

                    class Plain
                    {
                        public function __construct(private string $s) {}

                        public function set(string $s): void
                        {
                            $this->s = $s;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'docblockReadonlyPropertySetInConstructor' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    echo (new A)->bar;',
            ],
            'readonlyTagOnAnInstancePropertyNextToAStaticOne' => [
                'code' => '<?php
                    final class Registry {
                        /** @psalm-readonly */
                        public array $items;

                        /** @psalm-allow-private-mutation */
                        public static int $count = 0;

                        public function __construct() {
                            $this->items = [];
                            self::$count++;
                        }
                    }

                    echo count((new Registry)->items) + Registry::$count;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeReadonlyStaticPropertyOnPhp86WithADocblockTag' => [
                'code' => '<?php
                    final class Registry {
                        /** @psalm-readonly */
                        public static readonly array $items;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'readonlyTagOnAStaticPropertyWithTheIssueSuppressedOnTheProperty' => [
                'code' => '<?php
                    final class Registry {
                        /**
                         * @psalm-suppress InvalidDocblock
                         * @psalm-readonly
                         */
                        public static array $map = [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'readonlyPropertySetInConstructor' => [
                'code' => '<?php
                    class A {
                        public readonly string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    echo (new A)->bar;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertySetOnceOnEveryPathOfTheConstructor' => [
                'code' => '<?php
                    final class Branches {
                        public readonly int $p;

                        public function __construct(bool $b) {
                            if ($b) {
                                $this->p = 1;
                                return;
                            }

                            try {
                                $this->p = self::make();
                            } catch (RuntimeException) {
                                $this->p = 0;
                            }
                        }

                        private static function make(): int {
                            return random_int(0, 1) ? 1 : throw new RuntimeException();
                        }
                    }

                    final class Guards {
                        public readonly int $p;
                        public readonly int $q;
                        public readonly ?int $r;

                        public function __construct() {
                            if (!isset($this->p)) {
                                $this->p = 1;
                            }

                            if (empty($this->q)) {
                                $this->q = 1;
                            }

                            $this->r ??= 1;
                        }
                    }

                    abstract class Base {
                        private readonly int $shadowed;

                        public function __construct() {
                            $this->shadowed = 1;
                        }
                    }

                    final class Child extends Base {
                        private readonly int $shadowed;

                        public function __construct() {
                            parent::__construct();
                            $this->shadowed = 2;
                        }

                        public function get(): int {
                            return $this->shadowed;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertySetInConstructorUnderANameThatCanBeTheOneOfAnotherSetAlready' => [
                'code' => '<?php
                    final class A {
                        public readonly int $p;
                        public readonly ?int $q;

                        /** @param "p"|"q" $name */
                        public function __construct(string $name) {
                            $this->p = 1;
                            $this->$name = 2;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
                'php_version' => '8.1',
            ],
            'mixedReadonlyPropertySetInConstructor' => [
                'code' => '<?php
                    final class A {
                        public readonly mixed $value;

                        public function __construct(mixed $value) {
                            $this->value = $value;
                        }
                    }

                    final readonly class B {
                        private mixed $value;

                        public function __construct(mixed $value) {
                            $this->value = $value;
                        }

                        public function get(): mixed {
                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'readonlyPropertyWithAPropertyTagSetInConstructor' => [
                'code' => '<?php
                    /** @property-read int $id */
                    final class User {
                        public readonly int $id;

                        public function __construct(int $id) {
                            $this->id = $id;
                        }
                    }

                    /** @property int $id */
                    final class Group {
                        public readonly int $id;

                        public function __construct(int $id) {
                            $this->id = $id;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithAPropertyTagOfTheChildSetInTheConstructorOfTheParent' => [
                'code' => '<?php
                    class Registry {}
                    final class SubRegistry extends Registry {}

                    abstract class Base {
                        protected readonly Registry $registry;

                        public function __construct(Registry $registry) {
                            $this->registry = $registry;
                        }
                    }

                    /** @property SubRegistry $registry */
                    final class Child extends Base {
                        private readonly int $order;

                        public function __construct(SubRegistry $registry, int $order) {
                            parent::__construct($registry);
                            $this->order = $order;
                        }

                        public function getOrder(): int {
                            return $this->order;
                        }

                        public function getRegistry(): SubRegistry {
                            return $this->registry;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'docblockReadonlyWithPrivateMutationsAllowedPropertySetInAnotherMethod' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         * @psalm-allow-private-mutation
                         */
                        public ?string $bar = null;

                        public function setBar(string $s) : void {
                            $this->bar = $s;
                        }
                    }

                    echo (new A)->bar;',
            ],
            'readonlyPublicPropertySetInAnotherMethod' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-readonly-allow-private-mutation
                         */
                        public ?string $bar = null;

                        public function setBar(string $s) : void {
                            $this->bar = $s;
                        }
                    }

                    echo (new A)->bar;',
            ],
            'docblockReadonlyWithPrivateMutationsAllowedConstructorPropertySetInAnotherMethod' => [
                'code' => '<?php
                    class A {
                        public function __construct(
                            /**
                             * @readonly
                             * @psalm-allow-private-mutation
                             */
                            public ?string $bar = null,
                        ) {}

                        public function setBar(string $s) : void {
                            $this->bar = $s;
                        }
                    }

                    echo (new A)->bar;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'readonlyPublicConstructorPropertySetInAnotherMethod' => [
                'code' => '<?php
                    class A {
                        public function __construct(
                            /**
                             * @psalm-readonly-allow-private-mutation
                             */
                            public ?string $bar = null,
                        ) {}

                        public function setBar(string $s) : void {
                            $this->bar = $s;
                        }
                    }

                    echo (new A)->bar;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'readonlyPropertySetChildClass' => [
                'code' => '<?php
                    abstract class A {
                        /**
                         * @readonly
                         */
                        public string $bar;
                    }

                    class B extends A {
                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    echo (new B)->bar;',
            ],
            'readonlyPropertyWithDefaultOnPhp86' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";
                    }

                    echo (new A)->s;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'readonlyPropertyWithDefaultSetInCloneOnPhp86' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";

                        public function __clone() {
                            $this->s = "b";
                        }
                    }

                    echo (clone new A)->s;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'docblockReadonlyPropertyWithDefaultSetInConstructorOnPhp86' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         */
                        public string $s = "a";

                        public function __construct() {
                            $this->s = "b";
                        }
                    }

                    echo (new A)->s;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'computedNameWritesOnMutableProperty' => [
                'code' => '<?php
                    function change(int &$i): void {
                        $i = 2;
                    }

                    final class A {
                        public array $arr = [];
                        public int $n = 1;

                        public function run(): void {
                            $this->{"arr"}[] = 1;
                            change($this->{"n"});
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'computedNameArrayPushOnInterfacePropertyWithSetHook' => [
                'code' => '<?php
                    interface I {
                        public array $items { get; set; }
                    }

                    final class Impl implements I {
                        public array $items = [];
                    }

                    function f(I $i): void {
                        if ($i->items === []) {
                            $i->{"items"}[] = 1;
                        }
                    }

                    f(new Impl());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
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
            'readonlyPropertyRedeclaresANonReadonlyOne' => [ // #7767
                'code' => '<?php
                    class A {
                        public int $prop = 1;
                    }

                    final class B extends A {
                        public readonly int $prop;

                        public function __construct() {
                            $this->prop = 2;
                        }
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:45'
                    . ' - Property B::$prop cannot redeclare the non-readonly property A::$prop as readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nonReadonlyPropertyRedeclaresAReadonlyOne' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly int $prop) {}
                    }

                    final class B extends A {
                        public function __construct(public int $prop) {}
                    }',
                'error_message' => 'OverriddenPropertyAccess - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:64'
                    . ' - Property B::$prop cannot redeclare the readonly property A::$prop as non-readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithOnlyADocblockType' => [
                'code' => '<?php
                    final class A {
                        /** @var string */
                        public readonly $foo;

                        public function __construct() {
                            $this->foo = "";
                        }
                    }',
                'error_message' => 'MissingPropertyType - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:41'
                    . ' - Readonly property A::$foo must have a type',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'docblockReadonlyOnAStaticProperty' => [
                'code' => '<?php
                    final class Writer {
                        /** @psalm-readonly */
                        public static array $map = [];
                    }

                    Writer::$map = ["x"];',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25'
                    . ' - A static property cannot be readonly',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'plainReadonlyTagOnAStaticProperty' => [
                'code' => '<?php
                    final class Writer {
                        /** @readonly */
                        public static array $map = [];
                    }

                    Writer::$map = ["x"];',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25'
                    . ' - A static property cannot be readonly',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'readonlyWithPrivateMutationAllowedOnAStaticProperty' => [
                'code' => '<?php
                    final class Writer {
                        /** @psalm-readonly-allow-private-mutation */
                        public static array $map = [];
                    }

                    Writer::$map = ["x"];',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:25'
                    . ' - A static property cannot be readonly',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'readonlyAttributeOnAStaticProperty' => [
                'code' => '<?php
                    final class Writer {
                        #[\\Psalm\\Readonly]
                        public static array $map = [];
                    }

                    Writer::$map = ["x"];',
                'error_message' => 'InvalidDocblock - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25'
                    . ' - A static property cannot be readonly',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'readonlyAttributeOnAPromotedProperty' => [
                'code' => '<?php
                    final class C {
                        public function __construct(
                            #[\Psalm\Readonly]
                            public int $foo = 0,
                        ) {}
                    }

                    $c = new C();
                    $c->foo = 1;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:21',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unsetOfAReadonlyPropertyAfterAFetch' => [
                'code' => '<?php
                    final class C {
                        public function __construct(public readonly int $foo = 0) {}
                    }

                    function f(C $x): int {
                        $old = $x->foo;
                        unset($x->foo);

                        return $old;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetOfAReadonlyPropertyOfATemplateAfterAFetch' => [
                'code' => '<?php
                    class C {
                        public function __construct(public readonly int $foo = 0) {}
                    }

                    /**
                     * @template T of C
                     * @param T $x
                     */
                    function f(C $x): int {
                        $old = $x->foo;
                        unset($x->foo);

                        return $old;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetOfAReadonlyPropertyOfAnInterfaceGivenByAMixinAfterAFetch' => [
                'code' => '<?php
                    final class Data {
                        public function __construct(public readonly int $foo = 0) {}
                    }

                    /** @mixin Data */
                    interface J {}

                    function f(J $x): int {
                        $old = $x->foo;
                        unset($x->foo);

                        return $old;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetOfAnItemOfAReadonlyPropertyAfterAFetch' => [
                'code' => '<?php
                    final class C {
                        /** @param array<string, int> $items */
                        public function __construct(public readonly array $items) {}
                    }

                    function f(C $c): void {
                        foreach ($c->items as $key => $_) {
                            unset($c->items[$key]);
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsetOfAPrivateSetPropertyAfterANarrowing' => [
                'code' => '<?php
                    final class P {
                        private(set) ?int $q = null;
                    }

                    function f(P $p): void {
                        if ($p->q !== null) {
                            unset($p->q);
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyOfReadonlyClassIsReadonly' => [
                'code' => '<?php
                    readonly class Service
                    {
                        public function __construct(private string $s) {}

                        public function set(string $s): void
                        {
                            $this->s = $s;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Service::$s is marked readonly',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'readonlyPropertySetInConstructorAndAlsoAnotherMethodInsideClass' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }

                        public function setBar() : void {
                            $this->bar = "goodbye";
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'readonlyPropertySetInConstructorAndAlsoAnotherMethodInSubclass' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    class B extends A {
                        public function setBar() : void {
                            $this->bar = "hello";
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
            ],
            'docblockReadonlyPropertySetInConstructorAndAlsoOutsideClass' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    $a = new A();
                    $a->bar = "goodbye";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:21',
            ],
            'readonlyPropertySetInConstructorAndAlsoOutsideClass' => [
                'code' => '<?php
                    class A {
                        public readonly string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }
                    }

                    $a = new A();
                    $a->bar = "goodbye";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:21',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertySetInConstructorAndAlsoOutsideClassWithAllowPrivate' => [
                'code' => '<?php
                    class A {
                        /**
                         * @readonly
                         * @psalm-allow-private-mutation
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }

                        public function setAgain() : void {
                            $this->bar = "hello";
                        }
                    }

                    $a = new A();
                    $a->bar = "goodbye";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:21',
            ],
            'readonlyPublicPropertySetInConstructorAndAlsoOutsideClass' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-readonly-allow-private-mutation
                         */
                        public string $bar;

                        public function __construct() {
                            $this->bar = "hello";
                        }

                        public function setAgain() : void {
                            $this->bar = "hello";
                        }
                    }

                    $a = new A();
                    $a->bar = "goodbye";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:21',
            ],
            'readonlyPropertyAssignOperator' => [
                'code' => '<?php
                    class Test {
                        /** @readonly */
                        public int $prop;

                        public function __construct(int $prop) {
                            // Legal initialization.
                            $this->prop = $prop;
                        }
                    }

                    $test = new Test(5);

                    $test->prop += 1;',
                'error_message' => 'InaccessibleProperty',
            ],
            'readonlyPropertyWithDefault' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";
                    }',
                'error_message' => 'InvalidPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithDefaultOnPhp85' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";
                    }',
                'error_message' => 'InvalidPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'staticReadonlyPropertyWithDefaultOnPhp86' => [
                'code' => '<?php
                    class A {
                        public static readonly int $x = 1;
                    }',
                'error_message' => 'InvalidPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:57'
                    . ' - Readonly property A::$x cannot have a default',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'readonlyPropertyWithDefaultSetInConstructorOnPhp86' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";

                        public function __construct() {
                            $this->s = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29'
                    . ' - A::$s is readonly and already initialised by its default',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'readonlyPropertySetTwiceInConstructor' => [
                'code' => '<?php
                    final class A {
                        public readonly int $p;

                        public function __construct() {
                            $this->p = 1;
                            $this->p = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertySetTwiceByItsNameInConstructor' => [
                'code' => '<?php
                    final class A {
                        public readonly int $p;

                        public function __construct() {
                            $name = "p";
                            $this->$name = 1;
                            $this->{"p"} = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithAPropertyTagSetTwiceInConstructor' => [
                'code' => '<?php
                    /** @property-read int $p */
                    final class A {
                        public readonly int $p;

                        public function __construct() {
                            $this->p = 1;
                            $this->p = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'promotedReadonlyPropertySetInConstructor' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly int $p) {
                            if ($p < 0) {
                                $this->p = 0;
                            }
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:33'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'promotedReadonlyPropertyOfTheParentSetAfterItsConstructor' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly int $p) {}
                    }

                    final class B extends A {
                        public function __construct() {
                            parent::__construct(1);
                            $this->p = 2;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29'
                    . ' - B::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyNamedLikeAPrivateOneOfTheParentSetTwiceInConstructor' => [
                'code' => '<?php
                    abstract class Base {
                        private readonly int $p;

                        public function __construct() {
                            $this->p = 1;
                        }
                    }

                    final class Child extends Base {
                        private readonly int $p;

                        public function __construct() {
                            parent::__construct();
                            $this->p = 2;
                            $this->p = 3;
                        }

                        public function get(): int {
                            return $this->p;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:29'
                    . ' - Child::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyArrayPropertyAppendedToInConstructor' => [
                'code' => '<?php
                    final class A {
                        /** @var list<int> */
                        public readonly array $p;

                        public function __construct() {
                            $this->p = [];
                            $this->p[] = 1;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullableReadonlyPropertyCoalesceAssignedInConstructor' => [
                'code' => '<?php
                    final class A {
                        public readonly ?int $p;

                        public function __construct(?int $i) {
                            $this->p = $i;
                            $this->p ??= 0;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29'
                    . ' - A::$p is readonly and already initialised',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyWithDefaultSetInMethodOnPhp86' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";

                        public function set(): void {
                            $this->s = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'readonlyPropertyWithDefaultSetInChildConstructorOnPhp86' => [
                'code' => '<?php
                    class A {
                        public readonly string $s = "a";
                    }

                    class B extends A {
                        public function __construct() {
                            $this->s = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29'
                    . ' - B::$s is readonly and already initialised by its default',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'readonlyClassPropertyWithDefaultSetInConstructorOnPhp86' => [
                'code' => '<?php
                    readonly class A {
                        public string $s = "a";

                        public function __construct() {
                            $this->s = "b";
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
                'error_levels' => [],
                'php_version' => '8.6',
            ],
            'readonlyPromotedPropertyAssignOperator' => [
                'code' => '<?php
                    class A {
                        public function __construct(public readonly string $bar) {
                        }
                    }

                    $a = new A("hello");
                    $a->bar = "goodbye";',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:21',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPromotedPropertyAccess' => [
                'code' => '<?php
                    class A {
                        public function __construct(private readonly string $bar) {
                        }
                    }

                    $a = new A("hello");
                    $b = $a->bar;',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:26',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPhpDocPromotedPropertyAssignOperator' => [
                'code' => '<?php

                    final class A
                    {
                        public function __construct(
                            /**
                             * @psalm-readonly
                             */
                            private string $string,
                        ) {
                        }

                        private function mutateString(): void
                        {
                            $this->string = "";
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyComputedNameArrayPush' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly array $arr) {}

                        public function add(): void {
                            $this->{"arr"}[] = 1;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29 - A::$arr is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyComputedNameByRefArgument' => [
                'code' => '<?php
                    function change(int &$i): void {
                        $i = 2;
                    }

                    final class A {
                        public function __construct(public readonly int $x) {}

                        public function run(): void {
                            change($this->{"x"});
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:36 - A::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyReferencedInAnArrayLiteral' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly int $x) {}
                    }

                    function f(A $a): void {
                        $r = [&$a->x];
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:32 - A::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyReferencedWithAKeyInAnArrayLiteral' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly int $x) {}
                    }

                    function f(A $a): void {
                        $r = ["k" => &$a->x];
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:39 - A::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyNamedByALiteralReferencedInAnArrayLiteral' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly int $x) {}

                        public function run(): void {
                            $r = [&$this->{"x"}];
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - A::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyOfAnotherClassReferencedInAnArrayLiteralInsideAClass' => [
                'code' => '<?php
                    final class D {
                        public function __construct(public readonly int $x = 1) {}
                    }

                    final class C {
                        public function run(D $d): array {
                            return [&$d->x];
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:38 - D::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'mutablePropertyReferencedInAnArrayLiteralInAMutationFreeMethod' => [
                'code' => '<?php
                    final class A {
                        public int $x = 0;

                        /**
                         * @psalm-mutation-free
                         */
                        public function run(): array {
                            return [&$this->x];
                        }
                    }',
                'error_message' => 'ImpurePropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:38 - The context is read-props but property assignment to A::$x requires write-this-props',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'readonlyPropertyReferencedInAnArrayLiteralOfItsClass' => [
                'code' => '<?php
                    final class A {
                        public function __construct(public readonly int $x) {}

                        public function run(): void {
                            $r = [&$this->x];
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:36 - A::$x is marked readonly',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}

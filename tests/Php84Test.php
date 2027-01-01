<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class Php84Test extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'writeOutsideTheHooksTakesTheTypeOfTheSetHookParameter' => [
                'code' => '<?php
                    final class Tags {
                        public string $value = "" {
                            set(string|array $value) {
                                $this->value = is_array($value) ? implode(",", array_map("strval", $value)) : $value;
                            }
                        }

                        public function reset(): void {
                            $this->value = ["none"];
                        }
                    }

                    function fill(Tags $tags): void {
                        $tags->value = ["a", "b"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.4',
            ],
            'writeInTheConstructorGoesThroughTheSetHook' => [
                'code' => '<?php
                    final class Foo {
                        public string $bar {
                            set(string|int|null $value) {
                                $this->bar = (string) $value;
                            }
                        }

                        public function __construct() {
                            $this->bar = null;
                        }
                    }

                    $foo = new Foo();
                    $foo->bar = 5;
                    $foo->bar = "five";',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'writeToAPromotedPropertyTakesTheTypeOfItsSetHookParameter' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public string $bar {
                                set(string|int $value) {
                                    $this->bar = (string) $value;
                                }
                            },
                        ) {}
                    }

                    $foo = new Foo("one");
                    $foo->bar = 5;',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'parameterWithHooksIsPromotedWithoutAVisibility' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            string $bar {
                                set(string|int $value) {
                                    $this->bar = (string) $value;
                                }
                            },
                        ) {}
                    }

                    $foo = new Foo("one");
                    $foo->bar = 5;
                    $bar = (new Foo("one"))->bar;',
                'assertions' => [
                    '$bar===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyWithASetHookDoesNotKeepTheConstructorArgument' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public string $bar {
                                set(string $value) {
                                    $this->bar = strtoupper($value);
                                }
                            },
                        ) {}
                    }

                    $bar = (new Foo("one"))->bar;',
                'assertions' => [
                    '$bar===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readAfterAWriteThroughTheSetHookHasTheTypeOfTheProperty' => [
                'code' => '<?php
                    final class Tags {
                        public string $value = "" {
                            set(string|array $value) {
                                $this->value = is_array($value) ? implode(",", array_map("strval", $value)) : $value;
                            }
                        }
                    }

                    final class Upper {
                        public string $value = "" {
                            set(string $value) {
                                $this->value = strtoupper($value);
                            }
                        }
                    }

                    final class Plain {
                        public string $value = "";
                    }

                    $tags = new Tags();
                    $tags->value = ["a", "b"];
                    $tags_value = $tags->value;

                    $upper = new Upper();
                    $upper->value = "a";
                    $upper_value = $upper->value;

                    $plain = new Plain();
                    $plain->value = "a";
                    $plain_value = $plain->value;',
                'assertions' => [
                    '$tags_value===' => 'string',
                    '$upper_value===' => 'string',
                    '$plain_value===' => '\'a\'',
                ],
                'ignored_issues' => ['MixedArgument'],
                'php_version' => '8.4',
            ],
            'initializeLazyObject' => [
                'code' => '<?php
                    class Foo {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $lazyProxy = $reflectionClass->newLazyProxy(fn() => new Foo);
                    $realInstance = $reflectionClass->initializeLazyObject($lazyProxy);',
                'assertions' => [
                    '$realInstance' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'markLazyObjectAsInitialized' => [
                'code' => '<?php
                    class Foo {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $lazyProxy = $reflectionClass->newLazyProxy(fn() => new Foo);
                    $lazyProxyReturned = $reflectionClass->markLazyObjectAsInitialized($lazyProxy);',
                'assertions' => [
                    '$lazyProxyReturned' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'newLazyGhost' => [
                'code' => '<?php
                    class Foo {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $lazyGhost = $reflectionClass->newLazyGhost(function (Foo $foo) {});',
                'assertions' => [
                    '$lazyGhost' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'newLazyProxy' => [
                'code' => '<?php
                    class Foo {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $lazyProxy = $reflectionClass->newLazyProxy(fn() => new Foo);',
                'assertions' => [
                    '$lazyProxy' => 'Foo',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'hooksOfAReflectionPropertyAreReflectionMethodsKeyedByGetAndSet' => [
                'code' => '<?php
                    final class User {
                        public string $name = "" {
                            get => ucfirst($this->name);
                        }
                    }
                    $hooks = (new ReflectionProperty(User::class, "name"))->getHooks();
                    $get = $hooks["get"] ?? null;
                    $doc = $get?->getDocComment();',
                'assertions' => [
                    '$hooks===' => 'array{get?: ReflectionMethod, set?: ReflectionMethod}',
                    '$get===' => 'ReflectionMethod|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHook' => [
                'code' => '<?php
                    class Foo {
                        public int|null $test = null{
                            get {
                                return $this->test;
                            }
                            set(int $value) {
                                $this->test = $value;
                            }
                        }
                    }
                    $property_hook = new Foo();
                    $property_hook->test = 5;
                    ',
                'assertions' => [
                    '$property_hook->test' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'readOfAPropertyWithAGetHookIsNotTheValueAssigned' => [
                'code' => '<?php
                    final class User {
                        public string $name = "" {
                            get => ucfirst($this->name);
                        }
                    }

                    $user = new User();
                    $user->name = "bob";
                    if ($user->name === "Bob") {
                        echo "capitalized";
                    }',
                'assertions' => [
                    '$user->name===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'assignmentToAFloatPropertyWithAGetHookIsAFloat' => [
                'code' => '<?php
                    final class A {
                        public float $f = 0.0 {
                            get => $this->f * 2.0;
                        }
                    }

                    $a = new A();
                    $x = $a->f = 1;',
                'assertions' => [
                    '$x===' => 'float(1)',
                    '$a->f===' => 'float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookBodies' => [
                'code' => '<?php
                    final class Foo {
                        private string $first = "a";
                        public string $name {
                            get => $this->name;
                            set { $this->name = $this->normalize($value); }
                        }
                        public string $lower {
                            set => strtolower($value);
                        }
                        public string $wide {
                            set(string|int $value) { $this->wide = (string) $value; }
                        }
                        public string $full {
                            get { return $this->first . $this->name; }
                        }
                        /** @var list<int> */
                        public array $list = [] {
                            &get => $this->list;
                        }
                        public string $ignored {
                            set(string $value) { }
                        }
                        public function __construct() {
                            $this->name = "a";
                            $this->lower = "b";
                            $this->wide = "c";
                        }
                        private function normalize(string $s): string { return trim($s); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'backedPropertyWithSetHookIsReadable' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value = null {
                            set(mixed $v) { $this->value = $v; }
                        }
                    }

                    function readIt(Box $b): mixed {
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'backedPropertySetHookCanReadTheBackingValue' => [
                'code' => '<?php
                    final class Box {
                        public string $value = "" {
                            set(string $v) { $this->value = trim($this->value . $v); }
                        }
                    }

                    function writeIt(Box $b): void {
                        $b->value = "a";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'overriddenGetHookIsReadableInsideSubclass' => [
                'code' => '<?php
                    class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;
                    }

                    final class ReadableBox extends Box {
                        public mixed $value {
                            get => $this->stored;
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;

                        public function inside(): mixed {
                            return $this->value;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyWithGetHookIsReadable' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value {
                            get => $this->stored;
                        }

                        private mixed $stored = null;
                    }

                    function readIt(Box $b): mixed {
                        return $b->value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookIgnoringFalseAndNullInTheReadValue' => [
                'code' => '<?php
                    final class Name {
                        public string|false $first = "" {
                            /** @psalm-ignore-falsable-return */
                            get => $this->first;
                        }

                        public ?string $last = null {
                            /** @psalm-ignore-nullable-return */
                            get => $this->last;
                        }

                        public function length(): int {
                            return strlen($this->first) + strlen($this->last);
                        }
                    }

                    echo strlen((new Name())->first) + strlen((new Name())->last);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyIsWritable' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;
                    }

                    function writeIt(Box $b): void {
                        $b->value = 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertiesThatCanBeWrittenDespiteHooks' => [
                'code' => '<?php
                    interface HasLen {
                        public int $len { get; }
                    }

                    abstract class Base {
                        abstract public int $n { get; }
                    }

                    final class Impl extends Base implements HasLen {
                        public int $backed { get => $this->backed * 2; }
                        public int $both { get => 1; set { echo $value; } }
                        public int $setOnly { set { echo $value; } }
                        public int $len { get => 1; set { echo $value; } }
                        public int $n { get => 3; set { echo $value; } }
                    }

                    function write(Impl $i, Base $b): void {
                        $i->backed = 1;
                        $i->backed++;
                        $i->both = 2;
                        $i->setOnly = 3;
                        $i->len = 4;
                        $i->n = 5;
                        $b->n = 6;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'magicMethodConstantsInAPropertyHook' => [
                'code' => '<?php
                    namespace N;

                    final class H {
                        /** @var \'N\\H::$method::get\' */
                        public string $method {
                            get => __METHOD__;
                        }

                        /** @var \'$function::get\' */
                        public string $function {
                            get => __FUNCTION__;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'getHookOfANullablePropertyMayReturnANonNullValue' => [
                'code' => '<?php
                    interface Logger {}

                    final class H {
                        public function __construct(private Logger $logger) {}

                        public ?Logger $current {
                            get => $this->logger;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookOfTemplatedClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var T */
                        public mixed $value {
                            get => $this->value;
                            set { $this->value = $value; }
                        }
                        /** @param T $value */
                        public function __construct(mixed $value) { $this->value = $value; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookCallsParentHook' => [
                'code' => '<?php
                    class Foo {
                        public string $name {
                            get => "a";
                            set { $this->name = $value; }
                        }
                        public function __construct() { $this->name = "a"; }
                    }
                    final class Bar extends Foo {
                        public string $name {
                            get => strtoupper(parent::$name::get());
                            set { parent::$name::set(trim($value)); }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'parentSetHookTakesWhatItDeclares' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a" {
                            set(string|int $value) { $this->name = (string) $value; }
                        }
                    }
                    final class Bar extends Foo {
                        public string $name {
                            set(string|int $value) { parent::$name::set(12); parent::$name::set(value: $value); }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'parentHooksOfAGenericProperty' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        /** @var T */
                        public mixed $value;
                        /** @var list<T> */
                        public array $values = [];
                        /** @param T $value */
                        public function __construct(mixed $value) { $this->value = $value; }
                    }
                    /** @extends Box<int> */
                    final class IntBox extends Box {
                        public mixed $value {
                            get { return parent::$value::get() + 1; }
                            set { parent::$value::set(5); }
                        }
                        public array $values = [] {
                            set { parent::$values::set([1, 2]); }
                        }
                    }
                    /**
                     * @template U
                     * @extends Box<U>
                     */
                    final class SameBox extends Box {
                        /** @var U */
                        public mixed $value {
                            get { return parent::$value::get(); }
                            set { parent::$value::set($value); }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookBodySuppressedOnProperty' => [
                'code' => '<?php
                    final class Foo {
                        /** @psalm-suppress UndefinedFunction, MixedReturnStatement */
                        public string $name {
                            get => undefined_fn();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookBodySuppressedOnPropertyAndHook' => [
                'code' => '<?php
                    final class Foo {
                        /** @psalm-suppress UndefinedFunction */
                        public string $name {
                            /** @psalm-suppress MixedReturnStatement */
                            get => undefined_fn();
                        }
                        /** @psalm-suppress UndefinedFunction, MixedReturnStatement */
                        public string $other {
                            /** Computed. */
                            get => undefined_fn();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'abstractAndInterfacePropertyHooks' => [
                'code' => '<?php
                    interface HasName {
                        public string $name { get; }
                    }
                    abstract class Foo implements HasName {
                        abstract public string $name { get; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyHookBodies' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public string $name {
                                get => strtoupper($this->name);
                                set => strtolower($value);
                            },
                        ) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookOfTraitCallsParentHook' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    trait UpperName {
                        public string $name {
                            get => strtoupper(parent::$name::get());
                        }
                    }
                    final class Bar extends Foo {
                        use UpperName;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                // before 8.5, PHP refuses a trait redeclaring a property of the parent with hooks
                'php_version' => '8.5',
            ],
            'propertyHookWithMethodAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_METHOD)]
                    final class OnlyMethod {}

                    final class Foo {
                        public string $name {
                            #[OnlyMethod]
                            get => "a";
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'propertyHookUntypedValueOfDocblockTypedProperty' => [
                'code' => '<?php
                    final class Foo {
                        /** @var string */
                        public $name = "a" {
                            set($value) { $this->name = $value; }
                        }
                    }',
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
            'writeInsideTheSetHookTakesTheTypeOfTheProperty' => [
                'code' => '<?php
                    final class Tags {
                        public string $value = "" {
                            set(string|array $value) {
                                $this->value = $value;
                            }
                        }
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeInsideTheSetHookIsRemembered' => [
                'code' => '<?php
                    final class Upper {
                        public string $value = "" {
                            set(string $value) {
                                $this->value = "X";
                                if ($this->value === "Y") {
                                    echo "never";
                                }
                            }
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeInsideTheSetHookOfATraitPropertyIsCheckedAgainstTheProperty' => [
                'code' => '<?php
                    trait T {
                        public string $v = "" {
                            set(string|array $value) {
                                $this->v = $value;
                            }
                        }
                    }

                    final class UsesT {
                        use T;
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeInsideTheSetHookOfATraitPropertyIsRemembered' => [
                'code' => '<?php
                    trait T {
                        public string $value = "" {
                            set(string $value) {
                                $this->value = "X";
                                if ($this->value === "Y") {
                                    echo "never";
                                }
                            }
                        }
                    }

                    final class UsesT {
                        use T;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writeOutsideTheHooksIsCheckedAgainstTheSetHookParameter' => [
                'code' => '<?php
                    final class Tags {
                        public string $value = "" {
                            set(string|array $value) {
                                $this->value = is_string($value) ? $value : "";
                            }
                        }
                    }

                    function fill(Tags $tags): void {
                        $tags->value = 5;
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyIsNotReadable' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;
                    }

                    function readIt(Box $b): mixed {
                        return $b->value;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyIsNotReadableInsideClass' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;

                        public function inside(): mixed {
                            return $this->value;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyIsNotWritable' => [
                'code' => '<?php
                    final class Box {
                        private string $name = "x";

                        public int $len { get => strlen($this->name); }
                    }

                    function writeIt(Box $b): void {
                        $b->len = 3;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Cannot modify read-only virtual property Box::$len',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyIsNotIncrementable' => [
                'code' => '<?php
                    final class Box {
                        private string $name = "x";

                        public int $len { get => strlen($this->name); }
                    }

                    function writeIt(Box $b): void {
                        $b->len++;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Cannot modify read-only virtual property Box::$len',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyIsNotWritableByACompoundAssignment' => [
                'code' => '<?php
                    final class Box {
                        private string $name = "x";

                        public int $len { get => strlen($this->name); }
                    }

                    function writeIt(Box $b): void {
                        $b->len += 2;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Cannot modify read-only virtual property Box::$len',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyIsNotUnsettable' => [
                'code' => '<?php
                    final class Box {
                        private string $name = "x";

                        public int $len { get => strlen($this->name); }
                    }

                    function writeIt(Box $b): void {
                        unset($b->len);
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:31 - Cannot modify read-only virtual property Box::$len',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyIsNotWritableInsideClass' => [
                'code' => '<?php
                    final class Box {
                        private string $name = "x";

                        public int $len { get => strlen($this->name); }

                        public function reset(): void {
                            $this->len = 0;
                        }
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29 - Cannot modify read-only virtual property Box::$len',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualGetOnlyPropertyOfAnImplementationIsNotWritable' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public int $n { get; }
                    }

                    final class Impl extends Base {
                        public int $n { get => 3; }
                    }

                    function writeIt(Impl $i): void {
                        $i->n = 1;
                    }',
                'error_message' => 'InaccessibleProperty - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:25 - Cannot modify read-only virtual property Impl::$n',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyIsNotReadableInsideSubclass' => [
                'code' => '<?php
                    class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;
                    }

                    final class ChildBox extends Box {
                        public function inside(): mixed {
                            return $this->value;
                        }
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'virtualSetOnlyPropertyIsNotReadableInIsset' => [
                'code' => '<?php
                    final class Box {
                        public mixed $value {
                            set(mixed $v) { $this->stored = $v; }
                        }

                        private mixed $stored = null;
                    }

                    function issetIt(Box $b): bool {
                        return isset($b->value);
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writingInsideVirtualSetOnlyPropertyReadsIt' => [
                'code' => '<?php
                    final class Box {
                        public array $value {
                            set(array $v) { $this->stored = $v; }
                        }

                        private array $stored = [];
                    }

                    function appendIt(Box $b): void {
                        $b->value[] = 1;
                    }',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'getLazyInitializerWithBadType' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->getLazyInitializer(new Bar);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:58 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'initializeLazyObjectWithBadType' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->initializeLazyObject(new Bar);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:60 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'isUninitializedLazyObjectWithBadType' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->isUninitializedLazyObject(new Bar);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:65 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'markLazyObjectAsInitializedWithBadType' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->markLazyObjectAsInitialized(new Bar);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:67 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'newLazyGhostWithBadType' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->newLazyGhost(function (Bar $foo) {});',
                'error_message' => 'Argument 1 of ReflectionClass::newLazyGhost expects callable[impure](Foo):void, but Closure[pure](Bar):void provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'newLazyProxyWithBadType_1' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->newLazyProxy(fn(Bar $bar) => new Foo);',
                'error_message' => 'Argument 1 of ReflectionClass::newLazyProxy expects callable[impure](Foo):Foo, but Closure[pure](Bar):Foo provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'newLazyProxyWithBadType_2' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->newLazyProxy(fn(Foo $foo) => new Bar);',
                'error_message' => 'Argument 1 of ReflectionClass::newLazyProxy expects callable[impure](Foo):Foo, but Closure[pure](Foo):Bar provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'resetAsLazyGhostWithBadType_1' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->resetAsLazyGhost(new Bar, function (Foo $foo) {});',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:56 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'resetAsLazyGhostWithBadType_2' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->resetAsLazyGhost(new Foo, function (Bar $foo) {});',
                'error_message' => 'Argument 2 of ReflectionClass::resetAsLazyGhost expects callable[impure](Foo):void, but Closure[pure](Bar):void provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'resetAsLazyProxyWithBadType_1' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->resetAsLazyProxy(new Bar, fn(Foo $foo) => new Foo);',
                'error_message' => 'IncompatibleTypeParameters - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:5:56 - Type Bar should be a subtype of Foo',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'resetAsLazyProxyWithBadType_2' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->resetAsLazyProxy(new Foo, fn(Bar $bar) => new Foo);',
                'error_message' => 'Argument 2 of ReflectionClass::resetAsLazyProxy expects callable[impure](Foo):Foo, but Closure[pure](Bar):Foo provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'resetAsLazyProxyWithBadType_3' => [
                'code' => '<?php
                    class Foo {}
                    class Bar {}
                    $reflectionClass = new ReflectionClass(Foo::class);
                    $reflectionClass->resetAsLazyProxy(new Foo, fn(Foo $foo) => new Bar);',
                'error_message' => 'Argument 2 of ReflectionClass::resetAsLazyProxy expects callable[impure](Foo):Foo, but Closure[pure](Foo):Bar provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookGetBodyIsAnalysed' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            get => strtoupper($this->name) . undefined_fn();
                        }
                        public function __construct() { $this->name = "a"; }
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookSetBodyIsAnalysed' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            set(string $value) {
                                $this->name = $value + [];
                            }
                        }
                        public function __construct() { $this->name = "a"; }
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookGetReturnsThePropertyType' => [
                'code' => '<?php
                    final class Foo {
                        public int $count {
                            get => "not an int";
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:36'
                    . ' - The inferred type \'\'not an int\'\' does not match the declared return type \'int\''
                    . ' for Foo::$count::get',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.4',
            ],
            'propertyHookGetReturnsTheDocblockPropertyType' => [
                'code' => '<?php
                    final class Foo {
                        /** @var non-empty-string */
                        public string $name {
                            get { return ""; }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.4',
            ],
            'propertyHookGetMustReturn' => [
                'code' => '<?php
                    final class Foo {
                        public int $count {
                            get { }
                        }
                    }',
                'error_message' => 'InvalidReturnType',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookSetReturnsNothing' => [
                'code' => '<?php
                    final class Foo {
                        public int $count {
                            set { return 1; }
                        }
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.4',
            ],
            'propertyHookImplicitValueHasThePropertyType' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            set { $this->name = $value; echo $value + 1; }
                        }
                        public function __construct() { $this->name = "a"; }
                    }',
                'error_message' => 'InvalidOperand',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookIgnoringFalseInTheReadValueKeepsNull' => [
                'code' => '<?php
                    final class Name {
                        public string|false|null $value = "" {
                            /** @psalm-ignore-falsable-return */
                            get => $this->value;
                        }
                    }

                    echo strlen((new Name())->value);',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookIgnoringFalseInTheReadValueKeepsItInAPropertyOfTheSameType' => [
                'code' => '<?php
                    final class Name {
                        public string|false $value = "" {
                            /** @psalm-ignore-falsable-return */
                            get => $this->value;
                        }

                        public string|false $other = "";
                    }

                    echo strlen((new Name())->other);',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookIgnoringFalseInTheReadValueKeepsItInTheSetValueOfAPromotedProperty' => [
                'code' => '<?php
                    final class Name {
                        public function __construct(
                            public string|false $value {
                                /** @psalm-ignore-falsable-return */
                                get => $this->value;
                                set {
                                    echo strlen($value);
                                    $this->value = $value;
                                }
                            },
                        ) {
                        }
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookIgnoringFalseInTheReadValueKeepsItInTheSetValue' => [
                'code' => '<?php
                    final class Name {
                        public string|false $value = "" {
                            /** @psalm-ignore-falsable-return */
                            get => $this->value;
                            set {
                                echo strlen($value);
                                $this->value = $value;
                            }
                        }
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookShortSetAssignsTheProperty' => [
                'code' => '<?php
                    final class Foo {
                        public string $name {
                            set => 5;
                        }
                        public function __construct() { $this->name = "a"; }
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookOfTraitIsAnalysed' => [
                'code' => '<?php
                    trait HasCount {
                        public int $count {
                            get => undefined_fn();
                        }
                    }
                    final class Foo {
                        use HasCount;
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookCallsMissingParentHook' => [
                'code' => '<?php
                    class Foo {}
                    final class Bar extends Foo {
                        public string $name {
                            get => parent::$name::get();
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentSetHookGetsAnInvalidType' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name {
                            set { parent::$name::set([$value]); }
                        }
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:54 - Argument 1 of Foo::$name::set expects string, but list{string} provided',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentSetHookWithoutAValue' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name {
                            set { parent::$name::set(); }
                        }
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentGetHookWithAnArgument' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name {
                            get => parent::$name::get(1);
                        }
                    }',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'closureInPropertyHookIsAnalysed' => [
                'code' => '<?php
                    final class Foo {
                        public int $count {
                            get {
                                $f = fn(): int => $this->missing;
                                return $f();
                            }
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyHookBodyIsAnalysed' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public string $name {
                                set => strtolower($value) . undefined_fn();
                            },
                        ) {}
                    }',
                'error_message' => 'UndefinedFunction',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'promotedPropertyHookGetReturnsThePropertyType' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(
                            public int $count {
                                get => "not an int";
                            },
                        ) {}
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => ['InvalidReturnType'],
                'php_version' => '8.4',
            ],
            'propertySuppressionStaysInItsHooks' => [
                'code' => '<?php
                    final class Foo {
                        /** @psalm-suppress UndefinedFunction, MixedReturnStatement */
                        public string $a {
                            get => undefined_fn();
                        }
                        public string $b {
                            get => other_undefined_fn();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:36',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertySuppressionStaysInItsClass' => [
                'code' => '<?php
                    final class Foo {
                        /** @psalm-suppress UndefinedFunction, MixedReturnStatement */
                        public string $a {
                            get => undefined_fn();
                        }
                    }
                    final class Bar {
                        public function f(): void {
                            other_undefined_fn();
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:29',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'propertyHookWithFunctionAttribute' => [
                'code' => '<?php
                    #[Attribute(Attribute::TARGET_FUNCTION)]
                    final class OnlyFunction {}

                    final class Foo {
                        public string $name {
                            #[OnlyFunction]
                            get => "a";
                        }
                    }',
                'error_message' => 'InvalidAttribute',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentHookCallOutsideOfAHook' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public function f(): string {
                            return parent::$name::get();
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentHookCallInAClosureOfAHook' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name {
                            get {
                                $read = fn(): string => parent::$name::get();
                                return $read();
                            }
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'parentGetHookCallInASetHook' => [
                'code' => '<?php
                    class Foo {
                        public string $name = "a";
                    }
                    final class Bar extends Foo {
                        public string $name = "b" {
                            set { $this->name = $value; echo parent::$name::get(); }
                        }
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'readingANativePropertyNewerThanTheAnalysedVersion' => [
                'code' => '<?php
                    function f(Dom\Element $e): string {
                        return $e->outerHTML;
                    }',
                'error_message' => 'UndefinedPropertyFetch - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Dom\Element::$outerHTML is not defined for the analysed PHP version 8.4',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'writingANativePropertyNewerThanTheAnalysedVersion' => [
                'code' => '<?php
                    function f(Dom\Element $e): void {
                        $e->outerHTML = "<p></p>";
                    }',
                'error_message' => 'UndefinedPropertyAssignment - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:25 - Dom\Element::$outerHTML is not defined for the analysed PHP version 8.4',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
        ];
    }

    public function testTheGetHookOfAnInternalStubIgnoresFalseOnlyIfTheConfigSaysSo(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $config = $this->project_analyzer->getCodebase()->config;
        $config->internal_stubs = ['somefile.php'];
        $config->ignore_internal_falsable_issues = false;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Name {
                    public string|false $value = "" {
                        /** @psalm-ignore-falsable-return */
                        get => $this->value;
                    }
                }

                echo strlen((new Name())->value);',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('PossiblyFalseArgument');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInterfacePropertyDocblockTypeMustFitItsNativeType(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                interface I {
                    /** @var string */
                    public int $mismatch { get; }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MismatchingDocblockPropertyType');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInterfacePropertyDocblockIntersectionMustBePossible(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                interface I {
                    public const string S = "a";

                    /** @var self::S&int */
                    public mixed $inter { get; }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('InvalidDocblock');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInterfacePropertyDocblockMissingTypeArgumentsIsReported(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');
        $this->project_analyzer->getConfig()->setCustomErrorLevel('MissingTypeArguments', Config::REPORT_ERROR);

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template TKey of array-key
                 * @template TValue
                 */
                interface Coll {}

                interface I {
                    public Coll $raw { get; }
                }',
        );

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingTypeArguments');

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testInterfacePropertyDocblockIssuesHonourStatementSuppression(): void
    {
        $this->project_analyzer->setPhpVersion('8.4', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                /** @psalm-suppress MismatchingDocblockPropertyType */
                if (rand(0, 1) === 1) {
                    interface I {
                        /** @var string */
                        public int $a { get; }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }
}

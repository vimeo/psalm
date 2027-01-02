<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use Psalm\Tests\TestCase;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

final class PropertiesOfTemplateTest extends TestCase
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
            'propertiesOfTemplateParam' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $a = $objAsArray["a"];
                    $aPlus2 = $a + 2;
                    $b = $objAsArray["b"];
                    if ($b === true) {
                        echo "True!";
                    }
                    $c = $objAsArray["c"];
                    $cConcat = $c . "foo";
                ',
            ],
            'propertiesOfTemplateBoundByAnEarlierArgument' => [
                'code' => '<?php
                    class A { public string $a = ""; }
                    class B { public int $b = 1; }

                    /**
                     * @template T of A|B
                     * @param T $object
                     * @param properties-of<T> $properties
                     */
                    function set(object $object, array $properties): void {}

                    set(new A(), ["a" => "x"]);
                    set(new B(), ["b" => 2]);

                    /** @param A|B $object */
                    function setAny(object $object): void {
                        set($object, ["b" => 2]);
                    }

                    function setMixed(mixed $object): void {
                        /** @psalm-suppress MixedArgument */
                        set($object, ["b" => 2]);
                    }

                    /**
                     * @template T of A|B
                     * @param T $object
                     * @param properties-of<T> $properties
                     */
                    function forward(object $object, array $properties): void {
                        set($object, $properties);
                        set($object, ["b" => 2]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfTemplateBoundByALaterArgument' => [
                'code' => '<?php
                    final class A { public string $a = ""; }

                    /**
                     * @template T of object
                     * @param properties-of<T> $properties
                     * @param T $object
                     */
                    function set(array $properties, object $object): void {}

                    set(["a" => "x"], new A());',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateParam' => [
                'code' => '<?php
                    final class A {
                        public string $foo = "";
                        public int $bar = 1;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     * @return key-of<properties-of<T>>
                     */
                    function check(object $object, string $name): string {
                        return $name;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @return value-of<properties-of<T>>
                     */
                    function anyValue(object $object): mixed {
                        /** @var value-of<properties-of<T>> */
                        return null;
                    }

                    /**
                     * @template T of object
                     * @param key-of<properties-of<T>> $name
                     * @param T $object
                     */
                    function checkFirst(string $name, object $object): void {}

                    $name = check(new A(), "foo");
                    $value = anyValue(new A());
                    checkFirst("foo", new A());',
                'assertions' => [
                    '$name===' => "'bar'|'foo'",
                    '$value===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfATemplateOfPropertiesOfTemplateParam' => [
                'code' => '<?php
                    final class A {
                        public string $foo = "";
                        public int $bar = 1;
                    }

                    /**
                     * @template T of object
                     * @template P of properties-of<T>
                     * @param T $object
                     * @param key-of<P> $name
                     */
                    function check(object $object, string $name): void {}

                    check(new A(), "foo");',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOrValueOfPropertiesOfTemplateParamIsNarrowedInTheGenericFunction' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     * @param value-of<properties-of<T>> $value
                     */
                    function check(object $object, string $name, mixed $value): void {
                        if ($name === "id") {}
                        switch ($name) {
                            case "a":
                                break;
                        }
                        if (in_array($name, ["a", "b"], true)) {}
                        if (is_int($value)) {}
                        if ($value !== null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateParamNarrowedToAUnionIsAcceptedAsIt' => [
                'code' => '<?php
                    /** @param "a"|"b" $s */
                    function aOrB(string $s): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     * @return "a"|"b"|null
                     */
                    function check(object $object, string $name): ?string {
                        $map = ["a" => 1, "b" => 2];
                        if (in_array($name, ["a", "b"], true)) {
                            aOrB($name);
                        }
                        if ($name === "a" || $name === "b") {
                            echo $map[$name];

                            return $name;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamNarrowedToAUnionOrACallableIsAcceptedAsIt' => [
                'code' => '<?php
                    function intOrString(int|string $v): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     */
                    function check(object $object, mixed $value): void {
                        if (is_int($value) || is_string($value)) {
                            intOrString($value);
                        }
                        if ($value instanceof Closure) {
                            $value();
                        }
                        if (is_callable($value)) {
                            $value();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamNarrowedToAStringOrAnIntIsAnArrayKey' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     * @param array<string, int> $map
                     */
                    function f(object $object, mixed $value, array $map): void {
                        if (is_string($value)) {
                            echo $map[$value] ?? 0;
                            $out = [$value => 1];
                            $out[$value] = 2;
                        }

                        if (is_int($value) || is_string($value)) {
                            $any = [];
                            $any[$value] = 1;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamIsAnArrayKeyAsItMayBeOne' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     * @param array<array-key, int> $map
                     */
                    function f(object $object, mixed $value, array $map): void {
                        echo $map[$value] ?? 0;
                        $out = [$value => 1];
                        $out[$value] = 2;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArrayTypeCoercion'],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamMayBeNullInANullsafeComparison' => [
                'code' => '<?php
                    final class Box {
                        public ?string $s = null;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     */
                    function f(object $object, mixed $value, ?Box $box): void {
                        if ($box?->s === $value) {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }

                        if (is_string($value) && $box?->s === $value) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamReturnedByAGenericCallIsNarrowed' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @return value-of<properties-of<T>>
                     */
                    function get(object $object): mixed {
                        /** @var value-of<properties-of<T>> */
                        return $object;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     */
                    function check(object $object): void {
                        $v = get($object);
                        if ($v === null) {}
                        if (is_string($v)) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateParamNarrowedInTheGenericFunctionIsStillOfTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function target(object $object, string $name): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     * @return key-of<properties-of<T>>
                     */
                    function check(object $object, string $name): string {
                        if ($name === "id") {
                            target($object, $name);
                            return $name;
                        }
                        if (in_array($name, ["a", "b"], true)) {
                            target($object, $name);
                        }
                        target($object, $name);
                        return $name;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamNarrowedInTheGenericFunctionIsStillOfTheTemplate' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     */
                    function target(object $object, mixed $value): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     * @return value-of<properties-of<T>>
                     */
                    function check(object $object, mixed $value): mixed {
                        if (is_int($value)) {
                            target($object, $value);
                            echo $value + 1;
                            return $value;
                        }
                        if ($value) {
                            target($object, $value);
                        }
                        target($object, $value);
                        return $value;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'keyOfAndValueOfPropertiesOfTemplateParamComparedWithAnotherVariableAreNoContradiction' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     */
                    function target(object $object, mixed $value): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     * @param value-of<properties-of<T>> $value
                     * @param "a"|"b" $ab
                     */
                    function f(object $object, string $name, mixed $value, string $ab, int $i, ?string $s): void {
                        if ($ab === $name) {}
                        if (in_array($ab, [$name], true)) {}
                        if ($i === $value) {
                            target($object, $value);
                        }
                        if ($value === $i) {}
                        if (in_array($i, [$value], true)) {}
                        if ($i == $value) {}
                        if ($s === $value) {}
                        if ($name === $value) {}
                    }',
                'assertions' => [],
                'ignored_issues' => ['LooseEqualityComparison'],
                'php_version' => '8.0',
            ],
            'propertiesOfTemplateParamWithTemplate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    /** @template T */
                    class A {
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";

                        /** @param T $a */
                        public function __construct(public $a) {}
                    }

                    $obj = new A(42);
                    $objAsArray = asArray($obj);
                ',
                'assertions' => [
                    // `new A(42)` mints a type variable for T (constrainable via the
                    // public $a property); the exact form reveals it in the `a` field.
                    '$objAsArray===' => 'array{a: `_0:42, b: bool, c: string, ...<string, mixed>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'privatePropertiesPicksPrivate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return private-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var private-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["b"];
                ',
            ],
            'protectedPropertiesPicksProtected' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return protected-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var protected-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["c"];
                ',
            ],
            'publicPropertiesPicksPublic' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return public-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var public-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $a = $objAsArray["a"];
                ',
            ],
            'propertiesOfNestedTemplates' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TArray of array<array-key, T>
                     * @param TArray $array
                     * @return properties-of<T>
                     */
                    function asArray($array) {
                        /** @var properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray([$obj]);
                    $b = $objAsArray["c"];
                ',
            ],
            'overrideOfAMethodWithThePropertiesOfATemplateTheClassBinds' => [
                'code' => '<?php
                    final class User {
                        public string $name = "n";
                        public int $age = 1;
                    }

                    /** @template T of object */
                    abstract class Repo {
                        /** @return list<properties-of<T>> */
                        abstract public function rows(): array;

                        /** @param properties-of<T> $row */
                        public function save(array $row): void { print_r($row); }
                    }

                    /** @extends Repo<User> */
                    final class UserRepo extends Repo {
                        public function rows(): array { return [["name" => "n", "age" => 1]]; }

                        public function save(array $row): void { print_r($row); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfATemplateAreWithinTheNativeArrayReturnType' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @return properties-of<T>
                     */
                    function vars(object $object): array {
                        /** @var properties-of<T> */
                        return get_object_vars($object);
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @return public-properties-of<T>
                     */
                    function publicVars(object $object): iterable {
                        /** @var public-properties-of<T> */
                        return get_object_vars($object);
                    }
                ',
            ],
            'propertiesOfATemplateAreAnArrayInTheGenericClass' => [
                'code' => '<?php
                    /** @template T of object */
                    abstract class Holder {
                        /** @var array<array-key, mixed> */
                        public array $all = [];

                        /** @param properties-of<T> $row */
                        public function set(array $row): void {
                            if (isset($row["name"])) {
                                echo "x";
                            }
                            $this->all = [...$row];
                        }
                    }

                    class Row {
                        public int $id = 0;
                    }

                    /** @template T of Row */
                    abstract class RowHolder {
                        /** @var array<array-key, mixed> */
                        public array $all = [];

                        /** @param properties-of<T> $row */
                        public function set(array $row): void {
                            $id = $row["id"];
                            /** @psalm-check-type-exact $id = int */;
                            $this->all = [...$row];
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertiesOfATemplateGivenATemplate' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @return properties-of<T>
                     */
                    function propertiesOf(object $object): array {
                        /** @var properties-of<T> */
                        return get_object_vars($object);
                    }

                    /** @template T of object */
                    final class Box {
                        /** @param T $object */
                        public function __construct(public object $object) {}

                        /** @return properties-of<T> */
                        public function properties(): array {
                            return propertiesOf($this->object);
                        }
                    }

                    /**
                     * @template U of A
                     * @param U $a
                     * @return properties-of<U>
                     */
                    function propertiesOfA(A $a): array {
                        return propertiesOf($a);
                    }

                    /**
                     * @template U of A
                     * @param Box<U> $box
                     * @return properties-of<U>
                     */
                    function propertiesOfBox(Box $box): array {
                        return $box->properties();
                    }

                    /** @param object{a: int} $shape */
                    function objects(object $object, object $shape): void {
                        $_object = propertiesOf($object);
                        /** @psalm-check-type-exact $_object = array<string, mixed> */
                        $_shape = propertiesOf($shape);
                        /** @psalm-check-type-exact $_shape = array<string, mixed> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedPropertiesOfAreThoseOfTheTemplateTheClassGives' => [
                'code' => '<?php
                    class Point {
                        public int $x = 1;
                    }

                    /** @template T of object */
                    interface Hydrator {
                        /** @param properties-of<T> $properties */
                        public function hydrate(array $properties): void;
                    }

                    /**
                     * @template U of Point
                     * @implements Hydrator<U>
                     */
                    abstract class PointHydrator implements Hydrator {
                        public function hydrate(array $properties): void {
                            self::takesX($properties);
                        }

                        /** @param array{x: int, ...} $properties */
                        private static function takesX(array $properties): void {
                            echo $properties["x"];
                        }
                    }',
            ],
            'inheritedPropertiesOfTwoTemplatesOfTheSameNameKeepBoth' => [
                'code' => '<?php
                    class Point {
                        public int $x = 1;
                    }

                    class Name {
                        public string $first = "";
                    }

                    /** @template TObject of object */
                    interface Hydrator {
                        /**
                         * @template T of Name
                         * @param T $other
                         * @param properties-of<T>|properties-of<TObject> $properties
                         */
                        public function hydrate(object $other, array $properties): void;
                    }

                    /**
                     * @template T of Point
                     * @implements Hydrator<T>
                     */
                    abstract class PointHydrator implements Hydrator {
                        public function hydrate(object $other, array $properties): void {
                            self::takesBoth($properties);
                        }

                        /** @param array{x: int, ...}|array{first: string, ...} $properties */
                        private static function takesBoth(array $properties): void {
                            echo count($properties);
                        }
                    }

                    /** @param PointHydrator<Point> $hydrator */
                    function f(PointHydrator $hydrator): void {
                        $hydrator->hydrate(new Name(), ["x" => 1]);
                        $hydrator->hydrate(new Name(), ["first" => "a"]);
                    }',
            ],
            'propertiesOfATemplateReadAndWrittenBack' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @return properties-of<T>
                     */
                    function read(object $object): array {
                        /** @var properties-of<T> */
                        return get_object_vars($object);
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @param properties-of<T> $properties
                     */
                    function write(object $object, array $properties): void {}

                    /** @template T of object */
                    final class Box {
                        /** @param T $object */
                        public function __construct(public object $object) {}

                        /** @return properties-of<T> */
                        public function get(): array {
                            return read($this->object);
                        }

                        /** @param properties-of<T> $properties */
                        public function set(array $properties): void {}
                    }

                    /**
                     * @template U of A
                     * @param U $a
                     * @param Box<U> $box
                     */
                    function copyA(A $a, Box $box): void {
                        write($a, read($a));
                        $box->set($box->get());

                        $new = new Box($a);
                        $new->set($new->get());
                    }

                    function copyObject(object $object): void {
                        write($object, read($object));

                        $new = new Box($object);
                        $new->set($new->get());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertiesOfATemplateOfAFinalClassAreWithinAShapeOfItsProperties' => [
                'code' => '<?php
                    final class A {
                        public int $a = 1;
                        protected string $c = "c";
                    }

                    /**
                     * @template T of A
                     * @param T $object
                     * @return array{a: int, c: string}
                     */
                    function vars(object $object): array {
                        /** @var properties-of<T> */
                        $vars = get_object_vars($object);
                        return $vars;
                    }

                    /**
                     * @template T of A
                     * @param T $object
                     * @return array<string, int>
                     */
                    function publicVars(object $object): array {
                        /** @var public-properties-of<T> */
                        $vars = get_object_vars($object);
                        return $vars;
                    }
                ',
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
            'propertiesOfAllowsOnlyDefinedProperties' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $d = $objAsArray["d"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'propertiesOfTheOtherClassOfTheBound' => [
                'code' => '<?php
                    class A { public string $a = ""; }
                    class B { public int $b = 1; }

                    /**
                     * @template T of A|B
                     * @param T $object
                     * @param properties-of<T> $properties
                     */
                    function set(object $object, array $properties): void {}

                    set(new B(), ["a" => "x"]);',
                'error_message' => 'InvalidArgument',
            ],
            'keyOfPropertiesOfTemplateAllowsOnlyDefinedProperties' => [
                'code' => '<?php
                    final class A {
                        public string $foo = "";
                    }

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function check(object $object, string $name): void {}

                    check(new A(), "bar");',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfAClassTemplateBoundByAClassString' => [
                'code' => '<?php
                    final class User {
                        private string $name = "test";
                    }

                    /** @template T of object */
                    final class QueryBuilder {
                        /** @param class-string<T> $entityClass */
                        public function __construct(private string $entityClass) {}

                        /** @param key-of<properties-of<T>> $property */
                        public function where(string $property): void {}
                    }

                    $qb = new QueryBuilder(User::class);
                    $qb->where("name");
                    $qb->where("incorrectProperty");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfATemplateOfTheCallerIsNoString' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function check(object $object, string $name): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     */
                    function forward(object $object, string $name): void {
                        check($object, $name);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateParamIsNoLongerNarrowedAfterTheCondition' => [
                'code' => '<?php
                    /**
                     * @param "id" $name
                     */
                    function onlyId(string $name): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function check(object $object, string $name): void {
                        if ($name === "id") {
                            onlyId($name);
                        }
                        onlyId($name);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:16:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateParamJoinedFromBothBranchesIsNoLongerNarrowed' => [
                'code' => '<?php
                    /**
                     * @param "id" $name
                     */
                    function onlyId(string $name): void {}

                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function check(object $object, string $name): void {
                        if ($name !== "id") {
                            $x = $name;
                        } else {
                            $x = $name;
                        }
                        onlyId($x);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:32',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'valueOfPropertiesOfTemplateParamNarrowedToAnObjectIsNoArrayKey' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param value-of<properties-of<T>> $value
                     * @param array<string, int> $map
                     */
                    function f(object $object, mixed $value, array $map): void {
                        if ($value instanceof stdClass) {
                            echo $map[$value] ?? 0;
                        }
                    }',
                'error_message' => 'InvalidArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'keyOfPropertiesOfTemplateIsNoInt' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     * @param key-of<properties-of<T>> $name
                     */
                    function check(object $object, int $name): void {}',
                'error_message' => 'MismatchingDocblockParamType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'privatePropertiesPicksNoPublic' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return private-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var private-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["a"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'privatePropertiesPicksNoProtected' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return private-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var private-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["c"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'protectedPropertiesPicksNoPublic' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return protected-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var protected-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["a"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'protectedPropertiesPicksNoPrivate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return protected-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var protected-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $b = $objAsArray["b"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'publicPropertiesPicksNoPrivate' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return public-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var public-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $a = $objAsArray["b"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'publicPropertiesPicksNoProtected' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $obj
                     * @return public-properties-of<T>
                     */
                    function asArray($obj) {
                        /** @var public-properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray($obj);
                    $a = $objAsArray["c"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'propertiesOfNestedTemplatesPickPublic' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @template TArray of array<array-key, T>
                     * @param TArray $array
                     * @return properties-of<T>
                     */
                    function asArray($array) {
                        /** @var properties-of<T> */
                        $properties = [];
                        return $properties;
                    }

                    final class A {
                        /** @var int */
                        public $a = 42;
                        /** @var bool */
                        private $b = true;
                        /** @var string */
                        protected $c = "c";
                    }

                    $obj = new A();
                    $objAsArray = asArray([$obj]);
                    $b = $objAsArray["d"];
                ',
                'error_message' => 'InvalidArrayOffset',
            ],
            'propertiesOfATemplateOfANonFinalClassMayBeThoseOfASubclass' => [
                'code' => '<?php
                    class A {
                        public int $a = 1;
                    }

                    /**
                     * @template T of A
                     * @param T $object
                     * @return array<string, int>
                     */
                    function vars(object $object): array {
                        /** @var properties-of<T> */
                        $vars = get_object_vars($object);
                        return $vars;
                    }
                ',
                'error_message' => 'MixedReturnTypeCoercion',
            ],
            'propertiesOfATemplateAreNoList' => [
                'code' => '<?php
                    final class A {
                        public int $a = 1;
                    }

                    /**
                     * @template T of A
                     * @param T $object
                     * @return list<int>
                     */
                    function vars(object $object): array {
                        /** @var properties-of<T> */
                        $vars = get_object_vars($object);
                        return $vars;
                    }
                ',
                'error_message' => 'InvalidReturnStatement',
            ],
        ];
    }
}

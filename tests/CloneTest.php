<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

final class CloneTest extends TestCase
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
            'cloneCorrect' => [
                'code' => '<?php
                    class A {}
                    function foo(A $a) : A {
                        return clone $a;
                    }
                    $a = foo(new A());',
            ],
            'cloneCorrectWithPublicMethod' => [
                'code' => '<?php
                    class A {
                        public function __clone() {}
                    }
                    function foo(A $a) : A {
                        return clone $a;
                    }
                    foo(new A());',
            ],
            'clonePrivateInternally' => [
                'code' => '<?php
                    class A {
                        private function __clone() {}
                        public function foo(): self {
                            return clone $this;
                        }
                    }',
            ],
            'cloneProtectedMethodDeclaredInCommonParent' => [
                'code' => '<?php
                    class A {
                        protected function __clone() {}
                    }

                    class B extends A {
                        protected function __clone() {}
                    }

                    class C extends A {
                        public function copy(B $b): B {
                            return clone $b;
                        }
                    }',
            ],
            'cloneSubclassWhoseTraitOverridesTheProtectedCloneOfTheClass' => [
                'code' => '<?php
                    trait T {
                        protected function __clone() {}
                    }

                    class A {
                        protected function __clone() {}

                        public function copy(B $b): B {
                            return clone $b;
                        }
                    }

                    class B extends A {
                        use T;
                    }',
            ],
            'cloneWithPropertiesPreservesType' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone($o, ["x" => 2]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesIsStillValidOnPhp86' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone($o, ["x" => 2]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'cloneWithReadonlyPropertyAllowed' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(
                            public int $x,
                            public readonly string $y,
                        ) {}

                        public function withY(string $y): self {
                            return clone($this, ["y" => $y]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithReadonlyPropertyOfAParentAllowed' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public readonly int $x) {}
                    }
                    final class Bar extends Foo {
                        public function withX(int $x): static {
                            return clone($this, ["x" => $x]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPublicSetReadonlyPropertyFromOutside' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(public public(set) readonly int $x) {}
                    }
                    $b = clone(new Foo(1), ["x" => 2]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithReadonlyPropertyWithADefaultAllowed' => [
                'code' => '<?php
                    final class Foo {
                        public readonly int $x = 1;

                        public function withX(int $x): static {
                            return clone($this, ["x" => $x]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.6',
            ],
            'cloneWithPropertyOfAnImmutableObjectIsPure' => [
                'code' => '<?php
                    /** @psalm-immutable */
                    final class Foo {
                        public function __construct(public int $x) {}

                        public function withX(int $x): static {
                            return clone($this, ["x" => $x]);
                        }
                    }
                    /** @psalm-pure */
                    function withX(Foo $foo): Foo {
                        return clone($foo, ["x" => 5]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithDoesNotChangeTheCopiedObject' => [
                'code' => '<?php
                    final class Foo {
                        public int $x = 0;

                        public function copy(): int {
                            $this->x = 3;
                            $copy = clone($this, ["x" => 5]);
                            $copy->x = 6;
                            return $this->x;
                        }
                    }
                    $o = new Foo();
                    $o->x = 3;
                    $copy = clone($o, ["x" => 5]);
                    $x = $o->x;',
                'assertions' => ['$x===' => '3'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithNamedArguments' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone(object: $o, withProperties: ["x" => 2]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneFuncCallWithSingleNamedObjectArg' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone(object: $o);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithDynamicPropertiesArrayNoFalsePositive' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    /** @param array<string, mixed> $props */
                    function withProps(Foo $o, array $props): Foo {
                        return clone($o, $props);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithMagicSetterUnknownKeyAllowed' => [
                'code' => '<?php
                    /** @psalm-no-seal-properties */
                    class Foo {
                        public function __construct(public int $x) {}
                        public function __set(string $name, mixed $value): void {}
                    }
                    $o = new Foo(1);
                    $b = clone($o, ["dynamic" => "anything"]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertyWriteAnnotationAllowed' => [
                'code' => '<?php
                    /** @property-write string $dynamic */
                    #[AllowDynamicProperties]
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone($o, ["dynamic" => "anything"]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithDynamicPropertiesOfAnObjectThatTakesAny' => [
                'code' => '<?php
                    $a = clone(new stdClass(), ["dynamic" => 1]);',
                'assertions' => ['$a===' => 'stdClass'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithMultipleProperties' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x, public string $y) {}
                    }
                    $o = new Foo(1, "a");
                    $b = clone($o, ["x" => 2, "y" => "b"]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithNonLiteralKeyNoFalsePositive' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    function withDynamicKey(Foo $o, string $k): Foo {
                        return clone($o, [$k => 2]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnGenericClass' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    /** @param Box<int> $o */
                    function withValue(Box $o): Box {
                        return clone($o, ["value" => 2]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnValueOfTemplate' => [
                'code' => '<?php
                    final class Foo {
                        public int $x = 0;
                    }
                    /**
                     * @template T of array<string, Foo>
                     * @param value-of<T> $foo
                     */
                    function withX($foo): object {
                        return clone($foo, ["x" => 1]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnGenericClassNestedTemplate' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var list<T> */
                        public array $items = [];
                    }
                    /** @param Box<int> $o */
                    function withItems(Box $o): Box {
                        return clone($o, ["items" => [1, 2, 3]]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnIntersectionType' => [
                'code' => '<?php
                    class A {
                        public int $a = 0;
                    }
                    class B {
                        public int $b = 0;
                    }
                    /** @param A&B $o */
                    function withMember($o): object {
                        return clone($o, ["b" => 5]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneFuncCallCaseInsensitive' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = Clone($o, ["x" => 2]);',
                'assertions' => ['$b===' => 'Foo'],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithSpreadArgsFallsBackGracefully' => [
                // Unpacked first arg skips the clone-with intercept; must not crash.
                'code' => '<?php
                    class Foo {}
                    /** @param array{0: Foo} $args */
                    function cloneSpread(array $args): object {
                        return clone(...$args);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgument', 'TooFewArguments'],
                'php_version' => '8.5',
            ],
            'cloneFirstClassCallableDoesNotCrash' => [
                // Guards the getArgs() assertion in the CallLike node (isPartialFunctionApplication)
                // that a naive intercept could trip; the first-class-callable check must run first.
                'code' => '<?php
                    $f = clone(...);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneCalledThroughVariableFunctionNotIntercepted' => [
                // The intercept only matches a literal `clone` Name node, so calling it
                // indirectly through a variable falls back to the normal CallMap path.
                'code' => '<?php
                    class Foo {}
                    $o = new Foo();
                    $fn = "clone";
                    $fn($o, []);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPrivateSetPropertyInsideClass' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(public private(set) int $x) {}

                        public function withX(int $x): static {
                            return clone($this, ["x" => $x]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
            ],
            'cloneWithProtectedSetPropertyFromSubclass' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public protected(set) int $x) {}
                    }
                    final class Bar extends Foo {
                        public function withX(int $x): static {
                            return clone($this, ["x" => $x]);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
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
            'invalidIntClone' => [
                'code' => '<?php
                    $a = 5;
                    clone $a;',
                'error_message' => 'InvalidClone',
            ],
            'possiblyInvalidIntClone' => [
                'code' => '<?php
                    $a = rand(0, 1) ? 5 : new Exception();
                    clone $a;',
                'error_message' => 'PossiblyInvalidClone',
            ],
            'possiblyInvalidMixedOrFalseClone' => [
                'code' => '<?php
                    function copyOf(mixed $user, bool $forbidden): void {
                        if ($forbidden) {
                            $user = false;
                        }

                        clone $user;
                    }',
                'error_message' => 'PossiblyInvalidClone',
                'error_levels' => ['MixedClone'],
                'php_version' => '8.0',
            ],
            'possiblyInvalidUnboundedTemplateOrFalseClone' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|false $a
                     */
                    function foo($a): void {
                        clone $a;
                    }',
                'error_message' => 'PossiblyInvalidClone',
                'error_levels' => ['MixedClone'],
            ],
            'invalidMixedClone' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 5;
                    clone $a;',
                'error_message' => 'MixedClone',
            ],
            'notVisibleCloneMethod' => [
                'code' => '<?php
                    class A {
                        private function __clone() {}
                    }
                    $a = new A();
                    clone $a;',
                'error_message' => 'InvalidClone',
            ],
            'notVisibleCloneMethodSubClass' => [
                'code' => '<?php
                    class a {
                        private function __clone() {}
                    }
                    class b extends a {}

                    clone new b;',
                'error_message' => 'InvalidClone',
            ],
            'notVisibleCloneMethodTrait' => [
                'code' => '<?php
                    trait a {
                        private function __clone() {}
                    }
                    class b {
                        use a;
                    }

                    clone new b;',
                'error_message' => 'InvalidClone',
            ],
            'invalidGenericClone' => [
                'code' => '<?php
                    /**
                     * @template T as int|string
                     * @param T $a
                     */
                    function foo($a): void {
                        clone $a;
                    }',
                'error_message' => 'InvalidClone',
            ],
            'possiblyInvalidGenericClone' => [
                'code' => '<?php
                    /**
                     * @template T as int|Exception
                     * @param T $a
                     */
                    function foo($a): void {
                        clone $a;
                    }',
                'error_message' => 'PossiblyInvalidClone',
            ],
            'mixedGenericClone' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T $a
                     */
                    function foo($a): void {
                        clone $a;
                    }',
                'error_message' => 'MixedClone',
            ],
            'mixedTypeInferredIfErrors' => [
                'code' => '<?php
                    class A {}
                    /**
                     * @param A|string $a
                     */
                    function foo($a): void {
                        /**
                         * @psalm-suppress PossiblyInvalidClone
                         */
                        $cloned = clone $a;
                    }',
                'error_message' => 'MixedAssignment',
            ],
            'missingClass' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedDocblockClass
                     * @psalm-suppress InvalidReturnType
                     * @return Editable
                     */
                    function get() {}

                    /** @psalm-suppress UndefinedDocblockClass */
                    clone get();',
                'error_message' => 'InvalidClone',
            ],
            'cloneWithFunctionFormRequiresPhp85' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $b = clone($o, ["x" => 2]);',
                'error_message' => 'ParseError',
                'error_levels' => [],
                'php_version' => '8.4',
            ],
            'cloneWithUnknownProperty' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["nope" => 1]);',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithEmptyPropertyName' => [
                'code' => '<?php
                    class Foo {}
                    clone(new Foo(), ["" => 1]);',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithConvertsStringablesInAStrictFile' => [
                'code' => '<?php
                    declare(strict_types=1);

                    final class Name {
                        public function __toString(): string {
                            return "a";
                        }
                    }
                    final class Foo {
                        public string $name = "";
                    }
                    clone(new Foo(), ["name" => new Name()]);',
                'error_message' => 'ImplicitToStringCast',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithInvalidValueType' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["x" => "str"]);',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithAShapeThatDoesNotFitNamesItsKeys' => [
                'code' => '<?php
                    final class Foo {
                        /** @param array{id: int, name: string} $shape */
                        public function __construct(public array $shape) {}
                    }
                    $o = new Foo(["id" => 1, "name" => "x"]);
                    clone($o, ["shape" => ["id" => "bad"]]);',
                'error_message' => 'cannot be assigned type \'array{id: \'bad\'}\'' . "\n"
                    . '  key \'name\' is missing' . "\n"
                    . '  offset \'id\' expects int, \'bad\' provided',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithInaccessiblePrivateProperty' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(private int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["x" => 2]);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithNonArrayProperties' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, 5);',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnInt' => [
                'code' => '<?php
                    $a = 5;
                    clone($a, ["x" => 1]);',
                'error_message' => 'InvalidClone',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesOnMixed' => [
                'code' => '<?php
                    /** @var mixed $a */
                    $a = 5;
                    clone($a, ["x" => 1]);',
                'error_message' => 'MixedClone',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPossiblyInvalidValue' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    /** @param int|string $v */
                    function make(Foo $o, $v): void {
                        clone($o, ["x" => $v]);
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithParentTypeAndInvalidTypeValue' => [
                'code' => '<?php
                    final class Bar {}
                    class Foo {
                        public function __construct(public Bar $x) {}
                    }
                    function make(Foo $o, object|int $v): void {
                        clone($o, ["x" => $v]);
                    }',
                'error_message' => 'PossiblyInvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithNullForNonNullableProperty' => [
                'code' => '<?php
                    class Foo {
                        public int $x = 0;
                    }
                    clone(new Foo(), ["x" => null]);',
                'error_message' => 'PossiblyNullPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithInvalidValueForPropertyOfGenericClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    /** @param Box<int> $box */
                    function withValue(Box $box): object {
                        return clone($box, ["value" => "str"]);
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithInvalidValueForPropertyOfTemplate' => [
                'code' => '<?php
                    class Foo {
                        public int $x = 0;
                    }
                    /**
                     * @template T of Foo
                     * @param T $foo
                     */
                    function withX(Foo $foo): object {
                        return clone($foo, ["x" => "str"]);
                    }',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithUnknownPropertyOfAUnion' => [
                'code' => '<?php
                    final class A {}
                    final class B {}
                    function withX(A|B $foo): object {
                        return clone($foo, ["x" => 1]);
                    }',
                'error_message' => 'UndefinedPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithMultiplePropertiesSecondInvalid' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x, public string $y) {}
                    }
                    $o = new Foo(1, "a");
                    clone($o, ["x" => 2, "y" => 5]);',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesAndInaccessibleCloneMethod' => [
                'code' => '<?php
                    class Foo {
                        public int $x = 0;
                        private function __clone() {}
                    }
                    $o = new Foo();
                    clone($o, ["x" => 2]);',
                'error_message' => 'InvalidClone',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithInaccessibleProtectedProperty' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(protected int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["x" => 2]);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPrivateSetPropertyFromOutside' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(public private(set) int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["x" => 2]);',
                'error_message' => 'Cannot modify private(set) property Foo::$x',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithProtectedSetPropertyFromOutside' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public protected(set) int $x) {}
                    }
                    $o = new Foo(1);
                    clone($o, ["x" => 2]);',
                'error_message' => 'Cannot modify protected(set) property Foo::$x',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithReadonlyPropertyFromOutside' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(public readonly int $x) {}
                    }
                    clone(new Foo(1), ["x" => 2]);',
                'error_message' => 'Cannot modify protected(set) readonly property Foo::$x',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithReadonlyPropertyFromAnotherClass' => [
                'code' => '<?php
                    final class Foo {
                        public function __construct(public readonly int $x) {}
                    }
                    final class Bar {
                        public function withX(Foo $foo): Foo {
                            return clone($foo, ["x" => 2]);
                        }
                    }',
                'error_message' => 'Cannot modify protected(set) readonly property Foo::$x from context Bar',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithReadOnlyVirtualProperty' => [
                'code' => '<?php
                    final class Foo {
                        public int $x { get => 1; }
                    }
                    clone(new Foo(), ["x" => 2]);',
                'error_message' => 'InaccessibleProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithDeprecatedProperty' => [
                'code' => '<?php
                    final class Foo {
                        /** @deprecated */
                        public int $x = 0;
                    }
                    clone(new Foo(), ["x" => 2]);',
                'error_message' => 'DeprecatedProperty',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithImpureMagicSetter' => [
                'code' => '<?php
                    final class Foo {
                        public function __set(string $name, mixed $value): void {
                            echo $name;
                        }
                    }
                    /** @psalm-pure */
                    function withX(Foo $foo): Foo {
                        return clone($foo, ["x" => 2]);
                    }',
                'error_message' => 'ImpureMethodCall',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithUnknownNamedArgument' => [
                'code' => '<?php
                    class Foo {}
                    $o = new Foo();
                    clone(foo: $o);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithUnknownKeyOfSealedMagicSetter' => [
                'code' => '<?php
                    final class Foo {
                        public function __set(string $name, mixed $value): void {}
                    }
                    clone(new Foo(), ["dynamic" => 1]);',
                'error_message' => 'UndefinedMagicPropertyAssignment',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithExtraPositionalArgument' => [
                'code' => '<?php
                    class Foo {}
                    $o = new Foo();
                    clone($o, [], []);',
                'error_message' => 'TooManyArguments',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertyWriteAnnotationInvalidValue' => [
                'code' => '<?php
                    /** @property-write string $dynamic */
                    #[AllowDynamicProperties]
                    class Foo {}
                    $o = new Foo();
                    clone($o, ["dynamic" => 1]);',
                'error_message' => 'InvalidPropertyAssignmentValue',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithObjectPassedByPositionAndName' => [
                'code' => '<?php
                    class Foo {}
                    $o = new Foo();
                    clone($o, object: $o);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPositionalArgumentAfterNamed' => [
                'code' => '<?php
                    class Foo {
                        public function __construct(public int $x) {}
                    }
                    $o = new Foo(1);
                    $x = ["x" => 2];
                    clone(object: $o, $x);',
                'error_message' => 'InvalidNamedArgument',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithPropertiesNamedButNoObject' => [
                'code' => '<?php
                    clone(withProperties: 5);',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
            'cloneWithEmptyPropertiesNamedButNoObject' => [
                'code' => '<?php
                    clone(withProperties: []);',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.5',
            ],
        ];
    }
}

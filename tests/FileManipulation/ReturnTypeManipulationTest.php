<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

use function str_replace;

final class ReturnTypeManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'addMissingClosureStringReturnType56' => [
                'input' => '<?php
                    $a = function() {
                        return "hello";
                    };',
                'output' => '<?php
                    $a = /**
                     * @return string
                     *
                     * @psalm-return \'hello\'
                     */
                    function() {
                        return "hello";
                    };',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
            ],
            'dontAddMissingClosureReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    $a = function() {
                        return "hello";
                    };',
                'output' => '<?php
                    $a = function() {
                        return "hello";
                    };',
                'php_version' => '5.6',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MissingClosureReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'addMissingVoidReturnTypeClosureUse71' => [
                'input' => '<?php
                    $a = "foo";
                    $b = function() use ($a) {};',
                'output' => '<?php
                    $a = "foo";
                    $b = function() use ($a): void {};',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
            ],
            'dontAddMissingClosureReturnTypeVoidOrNeverToAClosureReturningAValue' => [
                'input' => '<?php
                    function log_it(): void {}
                    $a = fn() => log_it();
                    $b = function () { return log_it(); };
                    $c = fn() => throw new Exception();
                    $d = function () { throw new Exception(); return 1; };',
                'output' => '<?php
                    function log_it(): void {}
                    $a = fn() => log_it();
                    $b = function () { return log_it(); };
                    $c = fn(): never => throw new Exception();
                    $d = function () { throw new Exception(); return 1; };',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidIntReturnType56' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @return string
                     *
                     * @psalm-return \'hello\'
                     */
                    function foo() {
                        return "hello";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'dontFixInvalidReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @return int
                     */
                    function foo() {
                        return "hello";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('InvalidReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixInvalidNativeReturnTypeToNever81' => [
                'input' => '<?php
                    function foo(): string {
                        exit;
                    }',
                'output' => '<?php
                    function foo(): never {
                        exit;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'dontFixInvalidReturnTypeToNeverWithAnUnreachableReturnOfAValue' => [
                'input' => '<?php
                    final class Field
                    {
                        public string $name = "a";

                        /** @var Field */
                        public $parent = null;

                        /** @return string */
                        public function getId()
                        {
                            $el = $this;
                            $slugs = [];

                            while ($el) {
                                $slugs[] = $el->name;
                                $el = $el->parent;
                            }

                            return implode("-", $slugs);
                        }
                    }',
                'output' => '<?php
                    final class Field
                    {
                        public string $name = "a";

                        /** @var Field */
                        public $parent = null;

                        /** @return string */
                        public function getId()
                        {
                            $el = $this;
                            $slugs = [];

                            while ($el) {
                                $slugs[] = $el->name;
                                $el = $el->parent;
                            }

                            return implode("-", $slugs);
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'dontFixInvalidReturnTypeToVoidWithAnUnreachableReturnOfAValue' => [
                'input' => '<?php
                    final class Parser
                    {
                        /** @return string */
                        public function getHandle()
                        {
                            $handle = $this->find();

                            if ($handle === null) {
                                throw new Exception("none");
                            }

                            return $handle;
                        }

                        /** @return null */
                        protected function find()
                        {
                            return null;
                        }
                    }',
                'output' => '<?php
                    final class Parser
                    {
                        /** @return string */
                        public function getHandle()
                        {
                            $handle = $this->find();

                            if ($handle === null) {
                                throw new Exception("none");
                            }

                            return $handle;
                        }

                        /** @return null */
                        protected function find()
                        {
                            return null;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'dontFixInvalidReturnTypeToVoidWithTheReturnOfAVoidCall' => [
                'input' => '<?php
                    function log_it(): void {}

                    /** @return string */
                    function foo() {
                        return log_it();
                    }',
                'output' => '<?php
                    function log_it(): void {}

                    /** @return string */
                    function foo() {
                        return log_it();
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeToNeverInDocblockOnlyWithAnUnreachableReturnWithoutValue' => [
                'input' => '<?php
                    /** @return string */
                    function foo() {
                        exit;
                        return;
                    }',
                'output' => '<?php
                    /**
                     * @return never
                     */
                    function foo() {
                        exit;
                        return;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeToNeverWithTheReturnsOfAClosureAndAClass' => [
                'input' => '<?php
                    /** @return string */
                    function foo() {
                        array_map(function (int $i) { return $i; }, [1]);
                        new class { public function bar(): int { return 1; } };
                        exit;
                    }',
                'output' => '<?php
                    function foo(): never {
                        array_map(function (int $i) { return $i; }, [1]);
                        new class { public function bar(): int { return 1; } };
                        exit;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'dontFixInvalidReturnTypeToNeverSuppressedByTheConfig' => [
                'input' => '<?php
                    function foo(): string {
                        exit;
                    }',
                'output' => '<?php
                    function foo(): string {
                        exit;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('InvalidReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'dontFixInvalidNativeReturnTypeToNeverInTrait81' => [
                'input' => '<?php
                    trait T {
                        public function foo(): string {
                            exit;
                        }
                    }

                    final class A {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function foo(): string {
                            exit;
                        }
                    }

                    final class A {
                        use T;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidIntReturnType70' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo(): int {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return \'hello\'
                     */
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidIntReturnTypeJustInTypehint70' => [
                'input' => '<?php
                    function foo(): int {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidStringReturnTypeThatIsNotPhpCompatible70' => [
                'input' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : false;
                    }',
                'output' => '<?php
                    /**
                     * @return false|string
                     *
                     * @psalm-return \'hello\'|false
                     */
                    function foo() {
                        return rand(0, 1) ? "hello" : false;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => true,
            ],
            'dontFixInvalidFalsableReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : false;
                    }',
                'output' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : false;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('InvalidFalsableReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixInvalidFalsableReturnTypeOfAUnionReturnType80' => [
                'input' => '<?php
                    class Foo {}
                    class Bar {}
                    function foo(): Foo|Bar {
                        return rand(0, 1) ? new Foo() : false;
                    }',
                'output' => '<?php
                    class Foo {}
                    class Bar {}
                    function foo(): Foo|false {
                        return rand(0, 1) ? new Foo() : false;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidFalsableReturnTypeOfDebugInfo' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return array */
                        public function __debugInfo()
                        {
                            return rand(0, 1) ? get_defined_vars() : false;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return array|false
                         */
                        public function __debugInfo()
                        {
                            return rand(0, 1) ? get_defined_vars() : false;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidFalsableReturnTypeOfAUnionReturnTypeThatIsNotPhpCompatible74' => [
                'input' => '<?php
                    class Foo {}
                    class Bar {}
                    function foo(): Foo|Bar {
                        return rand(0, 1) ? new Foo() : false;
                    }',
                'output' => '<?php
                    class Foo {}
                    class Bar {}
                    /**
                     * @return Foo|false
                     */
                    function foo() {
                        return rand(0, 1) ? new Foo() : false;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidIntReturnTypeThatIsNotPhpCompatible70' => [
                'input' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    /**
                     * @return null|string
                     *
                     * @psalm-return \'hello\'|null
                     */
                    function foo() {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'returnTypeOfAnOverrideDoesNotNameATemplateOfTheDocblockItInherits' => [
                'input' => '<?php
                    interface Call {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call): Call;
                    }

                    final class DefinitionCall implements Call {}

                    final class Transformer implements CallFilter
                    {
                        public function filter(Call $call): Call
                        {
                            if (!$call instanceof DefinitionCall) {
                                return $call;
                            }

                            return new DefinitionCall();
                        }
                    }',
                'output' => '<?php
                    interface Call {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call): Call;
                    }

                    final class DefinitionCall implements Call {}

                    final class Transformer implements CallFilter
                    {
                        /**
                         * @return Call
                         */
                        public function filter(Call $call): Call
                        {
                            if (!$call instanceof DefinitionCall) {
                                return $call;
                            }

                            return new DefinitionCall();
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'returnTypeOfAnOverrideIsTheBoundOfATemplateOfTheDocblockItInherits' => [
                'input' => '<?php
                    interface Call {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call): object;
                    }

                    final class DefinitionCall implements Call {}

                    final class Transformer implements CallFilter
                    {
                        public function filter(Call $call): object
                        {
                            if (!$call instanceof DefinitionCall) {
                                return $call;
                            }

                            return new DefinitionCall();
                        }
                    }',
                'output' => '<?php
                    interface Call {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call): object;
                    }

                    final class DefinitionCall implements Call {}

                    final class Transformer implements CallFilter
                    {
                        public function filter(Call $call): Call
                        {
                            if (!$call instanceof DefinitionCall) {
                                return $call;
                            }

                            return new DefinitionCall();
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'returnTypeOfAnOverrideNamesATemplateItDeclaresAgain' => [
                'input' => '<?php
                    interface Call {}

                    interface Other {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call, Other $other): object;
                    }

                    final class Transformer implements CallFilter
                    {
                        /**
                         * @template T of Other
                         * @param T $other
                         */
                        public function filter(Call $call, Other $other): object
                        {
                            return $other;
                        }
                    }',
                'output' => '<?php
                    interface Call {}

                    interface Other {}

                    interface CallFilter
                    {
                        /**
                         * @template T of Call
                         * @param T $call
                         * @return T
                         */
                        public function filter(Call $call, Other $other): object;
                    }

                    final class Transformer implements CallFilter
                    {
                        /**
                         * @template T of Other
                         *
                         * @param T $other
                         *
                         * @return Other
                         *
                         * @psalm-return T
                         */
                        public function filter(Call $call, Other $other): object
                        {
                            return $other;
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'returnTypeOfAnOverrideIsTheBoundOfAnInheritedTemplateWhoseBoundNamesAnother' => [
                'input' => '<?php
                    interface Call {}

                    /** @template K */
                    final class Box {}

                    interface BoxFilter
                    {
                        /**
                         * @template K of Call
                         * @template T of Box<K>
                         * @param T $box
                         * @return T
                         */
                        public function filter(Box $box): object;
                    }

                    final class BoxTransformer implements BoxFilter
                    {
                        /**
                         * @return \ArrayObject<int, int>
                         */
                        public function filter(Box $box): object
                        {
                            return $box;
                        }
                    }',
                'output' => '<?php
                    interface Call {}

                    /** @template K */
                    final class Box {}

                    interface BoxFilter
                    {
                        /**
                         * @template K of Call
                         * @template T of Box<K>
                         * @param T $box
                         * @return T
                         */
                        public function filter(Box $box): object;
                    }

                    final class BoxTransformer implements BoxFilter
                    {
                        /**
                         * @return Box
                         *
                         * @psalm-return Box<Call>
                         */
                        public function filter(Box $box): object
                        {
                            return $box;
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'returnTypeOfAnOverrideIsTheKeyOfTheBoundOfAnInheritedTemplate' => [
                'input' => '<?php
                    interface Keyed
                    {
                        /**
                         * @template T of array{a: int, b: int}
                         * @param T $row
                         * @return key-of<T>
                         */
                        public function key(array $row): int|string;
                    }

                    final class RowKeys implements Keyed
                    {
                        /**
                         * @return int
                         */
                        public function key(array $row): int|string
                        {
                            /** @var key-of<T> $key */
                            $key = array_key_first($row);

                            return $key;
                        }
                    }',
                'output' => '<?php
                    interface Keyed
                    {
                        /**
                         * @template T of array{a: int, b: int}
                         * @param T $row
                         * @return key-of<T>
                         */
                        public function key(array $row): int|string;
                    }

                    final class RowKeys implements Keyed
                    {
                        /**
                         * @return string
                         *
                         * @psalm-return \'a\'|\'b\'
                         */
                        public function key(array $row): int|string
                        {
                            /** @var key-of<T> $key */
                            $key = array_key_first($row);

                            return $key;
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'returnTypeOfAnOverrideDoesNotNameTheInheritedTemplateOfTheNameOfOneItDeclares' => [
                'input' => '<?php
                    class Pair {
                        /**
                         * @template T of object
                         * @param T $a
                         * @param T $b
                         * @return T
                         */
                        public function pick(object $a, object $b): object { return $a; }
                    }

                    final class SecondOfPair extends Pair {
                        /**
                         * @template T of int
                         * @param T $x
                         */
                        #[Override]
                        public function pick(object $a, object $b, int $x = 0): object { return $b; }
                    }',
                'output' => '<?php
                    class Pair {
                        /**
                         * @template T of object
                         * @param T $a
                         * @param T $b
                         * @return T
                         */
                        public function pick(object $a, object $b): object { return $a; }
                    }

                    final class SecondOfPair extends Pair {
                        /**
                         * @template T of int
                         *
                         * @param T $x
                         *
                         * @return object
                         */
                        #[Override]
                        public function pick(object $a, object $b, int $x = 0): object { return $b; }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidNullableReturnTypeOfIsset' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return bool */
                        public function __isset(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|true
                         */
                        public function __isset(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidNullableReturnTypeOfSleep' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return array */
                        public function __sleep()
                        {
                            return rand(0, 1) ? ["key"] : null;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|string[]
                         *
                         * @psalm-return list{\'key\'}|null
                         */
                        public function __sleep()
                        {
                            return rand(0, 1) ? ["key"] : null;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidNullableReturnTypeOfIssetKeepsNativeType' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return bool */
                        public function __isset(string $key): bool
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|true
                         */
                        public function __isset(string $key): bool
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'guardIssetGetsNullableNativeTypeBeforePhp80' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return bool */
                        public function __isset(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|true
                         */
                        public function __isset(string $key): ?bool
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'guardOrdinaryMethodGetsNullableNativeType' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return bool */
                        public function has(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        public function has(string $key): true|null
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'guardFunctionAndNestedClosureGetNullableNativeType' => [
                'input' => '<?php
                    /** @return bool */
                    function __isset()
                    {
                        return rand(0, 1) ? true : null;
                    }

                    final class Request
                    {
                        public function __isset(string $key)
                        {
                            $check = /** @return bool */ function () {
                                return rand(0, 1) ? true : null;
                            };

                            return $check();
                        }
                    }',
                'output' => '<?php
                    function __isset(): true|null
                    {
                        return rand(0, 1) ? true : null;
                    }

                    final class Request
                    {
                        public function __isset(string $key)
                        {
                            $check = function (): true|null {
                                return rand(0, 1) ? true : null;
                            };

                            return $check();
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidNullableReturnTypeOfSetState' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return object */
                        public static function __set_state(array $properties)
                        {
                            return rand(0, 1) ? new self() : null;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|self
                         */
                        public static function __set_state(array $properties)
                        {
                            return rand(0, 1) ? new self() : null;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
            ],
            'dontFixInvalidNullableReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(): string {
                        return rand(0, 1) ? "hello" : null;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('InvalidNullableReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixInvalidIntReturnTypeJustInTypehintWithComment70' => [
                'input' => '<?php
                    function foo() /** cool : beans */ : int /** cool : beans */ {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo() /** cool : beans */ : string /** cool : beans */ {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidIntReturnTypeJustInTypehintWithSingleLineComment70' => [
                'input' => '<?php
                    function foo() // hello
                    : int {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo() // hello
                    : string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'keepNativeReturnTypeWhenTheReturnedTypeNamesAMissingClass80' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $id = 5;

                        /** @var The accepted types */
                        private $accepted = ["a"];

                        /** @var private */
                        private $loaded = true;

                        public function getId(): ?int
                        {
                            return $this->id;
                        }

                        public function getAccepted(): array
                        {
                            return $this->accepted;
                        }

                        public function load(): int
                        {
                            return rand(0, 1) ? $this->loaded : false;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $id = 5;

                        /** @var The accepted types */
                        private $accepted = ["a"];

                        /** @var private */
                        private $loaded = true;

                        public function getId(): ?int
                        {
                            return $this->id;
                        }

                        public function getAccepted(): array
                        {
                            return $this->accepted;
                        }

                        public function load(): int
                        {
                            return rand(0, 1) ? $this->loaded : false;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'keepNativeReturnTypeWhenTheReturnedIntersectionNamesAMissingClass81' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Countable&Missing */
                        private $value;

                        public function getValue(): int
                        {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Countable&Missing */
                        private $value;

                        public function getValue(): int
                        {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixOnlyTheDocblockWhenTheReturnedTypeNamesAMissingClass80' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $id = 5;

                        /** @return string */
                        public function getId()
                        {
                            return $this->id;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $id = 5;

                        /**
                         * @return Missing
                         */
                        public function getId()
                        {
                            return $this->id;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeToClassesOfEachKind81' => [
                'input' => '<?php
                    interface Shape {}
                    enum Suit { case Hearts; }
                    class Square {}
                    class_alias(Square::class, "Tile");

                    final class Form
                    {
                        /** @var Shape */
                        private $shape;

                        /** @var Suit */
                        private $suit;

                        /** @var Tile */
                        private $tile;

                        /** @var Shape&Countable */
                        private $shapes;

                        public function getShape(): int
                        {
                            return $this->shape;
                        }

                        public function getSuit(): int
                        {
                            return $this->suit;
                        }

                        public function getTile(): int
                        {
                            return $this->tile;
                        }

                        public function getShapes(): int
                        {
                            return $this->shapes;
                        }

                        public function getSelf(): int
                        {
                            return $this;
                        }

                        public function getNumbers(): int
                        {
                            yield 1;
                        }
                    }',
                'output' => '<?php
                    interface Shape {}
                    enum Suit { case Hearts; }
                    class Square {}
                    class_alias(Square::class, "Tile");

                    final class Form
                    {
                        /** @var Shape */
                        private $shape;

                        /** @var Suit */
                        private $suit;

                        /** @var Tile */
                        private $tile;

                        /** @var Shape&Countable */
                        private $shapes;

                        public function getShape(): Shape
                        {
                            return $this->shape;
                        }

                        public function getSuit(): Suit
                        {
                            return $this->suit;
                        }

                        public function getTile(): Square
                        {
                            return $this->tile;
                        }

                        public function getShapes(): Shape&Countable
                        {
                            return $this->shapes;
                        }

                        public function getSelf(): self
                        {
                            return $this;
                        }

                        /**
                         * @psalm-return Generator<int, 1, mixed, null>
                         */
                        public function getNumbers(): Generator
                        {
                            yield 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidNullableReturnTypeThatAlreadyNamesAMissingClass80' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        public function getValue(): Missing
                        {
                            return rand(0, 1) ? $this->value : null;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        public function getValue(): Missing|null
                        {
                            return rand(0, 1) ? $this->value : null;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
            ],
            'addOnlyTheDocblockOfAMoreSpecificMissingClass80' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        public function getValue(): object
                        {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        /**
                         * @return Missing
                         */
                        public function getValue(): object
                        {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'addOnlyTheDocblockOfAMissingClassToAMethodWithoutReturnType80' => [
                'input' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        public function getValue()
                        {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    final class Form
                    {
                        /** @var Missing */
                        private $value;

                        /**
                         * @return Missing
                         */
                        public function getValue()
                        {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeDeclaredAsAnIntersectionOrNull82' => [
                'input' => '<?php
                    function foo(): (Countable&Traversable)|null {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'removeInvalidReturnTypeAfterAComment70' => [
                'input' => '<?php
                    function foo() /* cool : beans */ : int {
                        return rand(0, 1) ? "hello" : 5;
                    }',
                'output' => '<?php
                    /**
                     * @return int|string
                     *
                     * @psalm-return \'hello\'|5
                     */
                    function foo() /* cool : beans */  {
                        return rand(0, 1) ? "hello" : 5;
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'removeInvalidReturnTypeAfterACommentWithAParenthesis74' => [
                'input' => '<?php
                    function foo(
                        string $s // the name (or the id)
                    ): int {
                        return rand(0, 1) ? $s : 5;
                    }

                    function bar(/* the (old) name */): int {
                        return rand(0, 1) ? "hello" : 5;
                    }',
                'output' => '<?php
                    /**
                     * @return int|string
                     *
                     * @psalm-return 5|string
                     */
                    function foo(
                        string $s // the name (or the id)
                    ) {
                        return rand(0, 1) ? $s : 5;
                    }

                    /**
                     * @return int|string
                     *
                     * @psalm-return \'hello\'|5
                     */
                    function bar(/* the (old) name */) {
                        return rand(0, 1) ? "hello" : 5;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixMismatchingDocblockReturnType70' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo(): string {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockReturnType'],
                'safe_types' => true,
            ],
            'dontFixMismatchingDocblockReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo(): string {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * @return int
                     */
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('MismatchingDocblockReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'preserveFormat' => [
                'input' => '<?php
                    /**
                     * Here is a paragraph
                     *
                     * And another one
                     *
                     * @other is
                     *    a friend of mine
                     *       + Members
                     *          - `google`
                     * @return int
                     */
                    function foo(): int {
                      return "hello";
                    }',
                'output' => '<?php
                    /**
                     * Here is a paragraph
                     *
                     * And another one
                     *
                     * @other is
                     *    a friend of mine
                     *       + Members
                     *          - `google`
                     *
                     * @psalm-return \'hello\'
                     */
                    function foo(): string {
                      return "hello";
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'keepTheBulletsAndTheIndentationOfADescription' => [
                'input' => '<?php
                    /**
                     * Counts:
                     * * the users
                     *   * and their groups
                     *
                     *     if ($users) {
                     *         count($users);
                     *     }
                     *
                     * @return int
                     */
                    function foo() {
                        return "hello";
                    }',
                'output' => '<?php
                    /**
                     * Counts:
                     * * the users
                     *   * and their groups
                     *
                     *     if ($users) {
                     *         count($users);
                     *     }
                     *
                     * @return string
                     *
                     * @psalm-return \'hello\'
                     */
                    function foo() {
                        return "hello";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'keepADescriptionThatIsZero' => [
                'input' => '<?php
                    /**
                     * 0
                     *
                     * @return int
                     */
                    function foo(): string {
                        return (string) rand();
                    }',
                'output' => '<?php
                    /**
                     * 0
                     */
                    function foo(): string {
                        return (string) rand();
                    }',
                'php_version' => '7.0',
                'issues_to_fix' => ['MismatchingDocblockReturnType'],
                'safe_types' => true,
            ],
            'addLessSpecificArrayReturnType71' => [
                'input' => '<?php
                    namespace A\B {
                        class C {}
                    }

                    namespace C {
                        use A\B;

                        class D {
                            public function getArrayOfC(): array {
                                return [new \A\B\C];
                            }
                        }
                    }',
                'output' => '<?php
                    namespace A\B {
                        class C {}
                    }

                    namespace C {
                        use A\B;

                        class D {
                            /**
                             * @return B\C[]
                             *
                             * @psalm-return list{B\C}
                             */
                            public function getArrayOfC(): array {
                                return [new \A\B\C];
                            }
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'addMissingReturnTypeHoldingARecursiveTypeAlias' => [
                'input' => '<?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Query {
                        /** @param Input $input */
                        public function get(array $input) {
                            return $input;
                        }
                    }',
                'output' => '<?php
                    /** @psalm-type Input = array<string, string|Input> */
                    final class Query {
                        /**
                         * @param Input $input
                         *
                         * @return mixed[]
                         *
                         * @psalm-return array<string, mixed>
                         */
                        public function get(array $input): array {
                            return $input;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'dontFixLessSpecificReturnTypeSuppressedByTheConfig' => [
                'input' => '<?php
                    namespace A\B {
                        class C {}
                    }

                    namespace C {
                        use A\B;

                        class D {
                            public function getArrayOfC(): array {
                                return [new \A\B\C];
                            }
                        }
                    }',
                'output' => '<?php
                    namespace A\B {
                        class C {}
                    }

                    namespace C {
                        use A\B;

                        class D {
                            public function getArrayOfC(): array {
                                return [new \A\B\C];
                            }
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('LessSpecificReturnType', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixLessSpecificClosureReturnType' => [
                'input' => '<?php
                    function foo(string $name) : string {
                        return $name . " hello";
                    }

                    function bar() : callable {
                        return function(string $name) {
                            return foo($name);
                        };
                    }',
                'output' => '<?php
                    /**
                     * @psalm-return non-falsy-string
                     */
                    function foo(string $name) : string {
                        return $name . " hello";
                    }

                    /**
                     * @psalm-return Closure[impure](string):string
                     */
                    function bar() : Closure {
                        return function(string $name) {
                            return foo($name);
                        };
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'dontAddAReturnTypeToAPropertyHook' => [
                'input' => '<?php
                    function resolve(string $class): string
                    {
                        return $class;
                    }

                    final class Thumb
                    {
                        public string $id = "a";

                        public ?string $url {
                            get => strtoupper(resolve($this->id));
                        }
                    }

                    echo (new Thumb())->url;',
                'output' => '<?php
                    function resolve(string $class): string
                    {
                        return $class;
                    }

                    final class Thumb
                    {
                        public string $id = "a";

                        public ?string $url {
                            get => strtoupper(resolve($this->id));
                        }
                    }

                    echo (new Thumb())->url;',
                'php_version' => '8.4',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'dontAddAReturnTypeToAPropertyHookWithABlock' => [
                'input' => '<?php
                    final class Thumb
                    {
                        public ?string $url {
                            get {
                                return "a";
                            }
                        }
                    }

                    echo (new Thumb())->url;',
                'output' => '<?php
                    final class Thumb
                    {
                        public ?string $url {
                            get {
                                return "a";
                            }
                        }
                    }

                    echo (new Thumb())->url;',
                'php_version' => '8.4',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'dontAddAReturnTypeToTheHookOfAPromotedProperty' => [
                'input' => '<?php
                    final class Thumb
                    {
                        public function __construct(
                            public ?string $url {
                                get => strtoupper("a");
                            },
                        ) {}
                    }

                    echo (new Thumb("b"))->url;',
                'output' => '<?php
                    final class Thumb
                    {
                        public function __construct(
                            public ?string $url {
                                get => strtoupper("a");
                            },
                        ) {}
                    }

                    echo (new Thumb("b"))->url;',
                'php_version' => '8.4',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'dontFixTheInvalidReturnTypesOfPropertyHooks' => [
                'input' => '<?php
                    final class Thumb
                    {
                        public string $invalid {
                            get => strlen("a");
                        }

                        public string $nullable {
                            get => rand(0, 1) ? "a" : null;
                        }

                        public string $falsable {
                            get => rand(0, 1) ? "a" : false;
                        }
                    }

                    echo (new Thumb())->invalid;',
                'output' => '<?php
                    final class Thumb
                    {
                        public string $invalid {
                            get => strlen("a");
                        }

                        public string $nullable {
                            get => rand(0, 1) ? "a" : null;
                        }

                        public string $falsable {
                            get => rand(0, 1) ? "a" : false;
                        }
                    }

                    echo (new Thumb())->invalid;',
                'php_version' => '8.4',
                'issues_to_fix' => ['InvalidReturnType', 'InvalidNullableReturnType', 'InvalidFalsableReturnType'],
                'safe_types' => false,
            ],
            'fixTheReturnTypeOfAClosureInAPropertyHook' => [
                'input' => '<?php
                    final class Thumb
                    {
                        public ?string $url {
                            get => (fn(): ?string => "a")();
                        }
                    }',
                'output' => '<?php
                    final class Thumb
                    {
                        public ?string $url {
                            get => (fn(): string => "a")();
                        }
                    }',
                'php_version' => '8.4',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeKeepsOneLineDocblock' => [
                'input' => '<?php
                    /** @param list<int> $items */
                    function first(array $items): ?int {
                        return $items[0];
                    }',
                'output' => '<?php
                    /** @param list<int> $items */
                    function first(array $items): int {
                        return $items[0];
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeOfMixedCaseIsset' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return ?bool */
                        public function __IsSeT(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return null|true
                         */
                        public function __IsSeT(string $key)
                        {
                            return rand(0, 1) ? true : null;
                        }
                    }

                    var_dump(isset((new Request())->foo));',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificReturnTypeOfUnset' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return bool */
                        public function __unset(string $key)
                        {
                            return true;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return true
                         */
                        public function __unset(string $key)
                        {
                            return true;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificReturnTypeOfClone' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return object */
                        public function __clone()
                        {
                            return new self();
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return self
                         */
                        public function __clone()
                        {
                            return new self();
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'guardIssetKeepsLegalTrueNativeType' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return ?bool */
                        public function __isset(string $key)
                        {
                            return true;
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        public function __isset(string $key): true
                        {
                            return true;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificReturnTypeOfSetStateUsesRequiredObjectType' => [
                'input' => '<?php
                    final class Request
                    {
                        /**
                         * @param array{value: iterable<int, int>&Countable} $properties
                         * @return object|null
                         */
                        public static function __set_state(array $properties)
                        {
                            return $properties["value"];
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @param array{value: iterable<int, int>&Countable} $properties
                         *
                         * @return iterable&Countable
                         *
                         * @psalm-return iterable<int, int>&Countable
                         */
                        public static function __set_state(array $properties): object
                        {
                            return $properties["value"];
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'guardDebugInfoKeepsLegalArrayNativeType' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return ?array */
                        public function __debugInfo()
                        {
                            return get_defined_vars();
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        public function __debugInfo(): array
                        {
                            return get_defined_vars();
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'guardSetStateKeepsLegalClassUnionAndIntersection' => [
                'input' => '<?php
                    final class Request
                    {
                        /**
                         * @param array{value: (Countable&Traversable)|self} $properties
                         * @return object
                         */
                        public static function __set_state(array $properties)
                        {
                            return $properties["value"];
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @param array{value: (Countable&Traversable)|self} $properties
                         *
                         * @return Countable&Traversable|self
                         *
                         * @psalm-return Countable&Traversable[impure]|self
                         */
                        public static function __set_state(array $properties): (Countable&Traversable)|self
                        {
                            return $properties["value"];
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'addMissingReturnTypeKeepsOneLineDocblock' => [
                'input' => '<?php
                    /** @param list<int> $items */
                    function first(array $items) {
                        return $items[0];
                    }',
                'output' => '<?php
                    /** @param list<int> $items */
                    function first(array $items): int {
                        return $items[0];
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificUnionReturnType' => [
                'input' => '<?php
                    function foo(bool $c): int|string|float {
                        return $c ? 1 : "a";
                    }',
                'output' => '<?php
                    function foo(bool $c): string|int {
                        return $c ? 1 : "a";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificSpacedUnionReturnType' => [
                'input' => '<?php
                    function foo(bool $c): int | string | float {
                        return $c ? 1 : "a";
                    }',
                'output' => '<?php
                    function foo(bool $c): string|int {
                        return $c ? 1 : "a";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepNullableSyntaxOfAnEquivalentReturnType80' => [
                'input' => '<?php
                    function foo(bool $b): ?string {
                        return $b ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(bool $b): ?string {
                        return $b ? "hello" : null;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepOrderOfAnEquivalentUnionReturnType80' => [
                'input' => '<?php
                    function foo(int $i): null|int|string {
                        return $i === 0 ? null : ($i === 1 ? 1 : "a");
                    }',
                'output' => '<?php
                    function foo(int $i): null|int|string {
                        return $i === 0 ? null : ($i === 1 ? 1 : "a");
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepNameOfAnEquivalentReturnType80' => [
                'input' => '<?php
                    namespace Foo {
                        class Bar {}
                    }

                    namespace Baz {
                        use Foo\\Bar;

                        function qualified(bool $b): \\Foo\\Bar|string {
                            return $b ? new Bar() : "a";
                        }
                    }',
                'output' => '<?php
                    namespace Foo {
                        class Bar {}
                    }

                    namespace Baz {
                        use Foo\\Bar;

                        function qualified(bool $b): \\Foo\\Bar|string {
                            return $b ? new Bar() : "a";
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepCaseOfTheNameOfAnEquivalentReturnType80' => [
                'input' => '<?php
                    class Bar {}

                    function foo(bool $b): bar|string {
                        return $b ? new Bar() : "a";
                    }',
                'output' => '<?php
                    class Bar {}

                    function foo(bool $b): bar|string {
                        return $b ? new Bar() : "a";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepOrderOfAnEquivalentIntersectionReturnType82' => [
                'input' => '<?php
                    interface A {}
                    interface B {}

                    function foo(A&B $x, bool $b): string|(B&A) {
                        return $b ? $x : "a";
                    }',
                'output' => '<?php
                    interface A {}
                    interface B {}

                    function foo(A&B $x, bool $b): string|(B&A) {
                        return $b ? $x : "a";
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepEquivalentReturnTypeOfAMethodAndAClosure80' => [
                'input' => '<?php
                    final class A {
                        public function foo(bool $b): ?string {
                            return $b ? "hello" : null;
                        }
                    }

                    $a = function (bool $b): ?string {
                        return $b ? "hello" : null;
                    };',
                'output' => '<?php
                    final class A {
                        public function foo(bool $b): ?string {
                            return $b ? "hello" : null;
                        }
                    }

                    $a = function (bool $b): ?string {
                        return $b ? "hello" : null;
                    };',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepEquivalentReturnTypeWhenAddingADocblock80' => [
                'input' => '<?php
                    function foo(bool $b): ?array {
                        return $b ? ["a"] : null;
                    }',
                'output' => '<?php
                    /**
                     * @return null|string[]
                     *
                     * @psalm-return list{\'a\'}|null
                     */
                    function foo(bool $b): ?array {
                        return $b ? ["a"] : null;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepEquivalentIntersectionReturnType82' => [
                'input' => '<?php
                    interface A {}
                    interface B {}

                    /**
                     * @return int
                     */
                    function foo(): null|(B&A) {
                        return null;
                    }',
                'output' => '<?php
                    interface A {}
                    interface B {}

                    function foo(): null|(B&A) {
                        return null;
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MismatchingDocblockReturnType'],
                'safe_types' => true,
            ],
            'keepReturnTypeWhenFixingItsMismatchingDocblock80' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo(bool $b): ?string {
                        return $b ? "hello" : null;
                    }',
                'output' => '<?php
                    function foo(bool $b): ?string {
                        return $b ? "hello" : null;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MismatchingDocblockReturnType'],
                'safe_types' => true,
            ],
            'replaceNullableReturnTypeThatIsNeverNull80' => [
                'input' => '<?php
                    function foo(): ?string {
                        return "hello";
                    }',
                'output' => '<?php
                    function foo(): string {
                        return "hello";
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificIntersectionReturnType' => [
                'input' => '<?php
                    interface A {}
                    interface B {}
                    interface C {}
                    class D implements A, B, C {}

                    function foo(): A&B&C {
                        return new D();
                    }',
                'output' => '<?php
                    interface A {}
                    interface B {}
                    interface C {}
                    class D implements A, B, C {}

                    function foo(): D {
                        return new D();
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificReturnTypePreserveNotes' => [
                'input' => '<?php
                    namespace Foo;

                    /**
                     * @return object some description
                     */
                    function foo() {
                        return new \stdClass();
                    }',
                'output' => '<?php
                    namespace Foo;

                    /**
                     * @return \stdClass some description
                     */
                    function foo() {
                        return new \stdClass();
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'addMissingGetClassReturnTypeInNamespace' => [
                'input' => '<?php
                    namespace App\Mail;

                    class Composer
                    {
                        public function getName()
                        {
                            return get_class($this);
                        }
                    }

                    echo (new Composer())->getName();',
                'output' => '<?php
                    namespace App\Mail;

                    class Composer
                    {
                        /**
                         * @return class-string<static>
                         */
                        public function getName(): string
                        {
                            return get_class($this);
                        }
                    }

                    echo (new Composer())->getName();',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeForForeignClass' => [
                'input' => '<?php
                    namespace External {
                        class Foreign {}
                    }

                    namespace App\Mail {
                        function foreignName(\External\Foreign $a) {
                            return get_class($a);
                        }
                    }',
                'output' => '<?php
                    namespace External {
                        class Foreign {}
                    }

                    namespace App\Mail {
                        /**
                         * @return class-string<\External\Foreign>
                         */
                        function foreignName(\External\Foreign $a): string {
                            return get_class($a);
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeForUnion' => [
                'input' => '<?php
                    namespace App\Mail;

                    class Foo {}
                    class Bar {}

                    function unionName() {
                        $a = rand(0, 1) ? new Foo() : new Bar();

                        return get_class($a);
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    class Foo {}
                    class Bar {}

                    /**
                     * @return class-string<Bar|Foo>
                     */
                    function unionName(): string {
                        $a = rand(0, 1) ? new Foo() : new Bar();

                        return get_class($a);
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeForCallableObject' => [
                'input' => '<?php
                    namespace App\Mail;

                    /**
                     * @param callable-object $a
                     */
                    function callableName(object $a) {
                        return get_class($a);
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    /**
                     * @param callable-object $a
                     *
                     * @return class-string<callable-object>
                     */
                    function callableName(object $a): string {
                        return get_class($a);
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeInAnonymousClass' => [
                'input' => '<?php
                    namespace App\Mail;

                    function create(): object {
                        return new class {
                            public function getName() {
                                return get_class($this);
                            }
                        };
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    function create(): object {
                        return new class {
                            /**
                             * @return class-string<static>
                             */
                            public function getName(): string {
                                return get_class($this);
                            }
                        };
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeInGenericClass' => [
                'input' => '<?php
                    namespace App\Mail;

                    /** @template T */
                    class Box
                    {
                        public function getName()
                        {
                            return get_class($this);
                        }
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    /** @template T */
                    class Box
                    {
                        /**
                         * @return class-string<static>
                         *
                         * @psalm-return class-string<static<T>>
                         */
                        public function getName(): string
                        {
                            return get_class($this);
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeForGenericParameter' => [
                'input' => '<?php
                    namespace App\Mail;

                    /** @template T */
                    class Box {}

                    /**
                     * @param Box<int> $box
                     */
                    function boxName(Box $box) {
                        return get_class($box);
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    /** @template T */
                    class Box {}

                    /**
                     * @param Box<int> $box
                     *
                     * @return class-string<Box>
                     *
                     * @psalm-return class-string<Box<int>>
                     */
                    function boxName(Box $box): string {
                        return get_class($box);
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'addMissingGetClassReturnTypeForIntersection' => [
                'input' => '<?php
                    namespace App\Mail;

                    interface A {}
                    interface B {}

                    function intersectionName(A&B $a) {
                        return get_class($a);
                    }',
                'output' => '<?php
                    namespace App\Mail;

                    interface A {}
                    interface B {}

                    /**
                     * @return class-string<A&B>
                     */
                    function intersectionName(A&B $a): string {
                        return get_class($a);
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidReturnTypePreserveNotes' => [
                'input' => '<?php
                    namespace Foo;

                    class A {
                        /**
                         * @return string some description
                         */
                        function foo() {
                            return new \stdClass();
                        }
                    }',
                'output' => '<?php
                    namespace Foo;

                    class A {
                        /**
                         * @return \stdClass some description
                         */
                        function foo() {
                            return new \stdClass();
                        }
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypePreserveNotesOnSeveralLines' => [
                'input' => '<?php
                    /**
                     * @return string some
                     *                description
                     *
                     * after the tags
                     */
                    function foo() {
                        return new stdClass();
                    }',
                'output' => '<?php
                    /**
                     * @return stdClass some
                     *                description
                     *
                     * after the tags
                     */
                    function foo() {
                        return new stdClass();
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidVoidReturnTypePreserveNotes' => [
                'input' => '<?php
                    /**
                     * @return string some description
                     */
                    function foo() {
                        echo "a";
                    }',
                'output' => '<?php
                    /**
                     * @return void some description
                     */
                    function foo() {
                        echo "a";
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidReturnTypeOfDestructor' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return int */
                        public function __destruct()
                        {
                            echo "cleanup";
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return void
                         */
                        public function __destruct()
                        {
                            echo "cleanup";
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidReturnTypeOfCloneBeforePhp80' => [
                'input' => '<?php
                    final class Request
                    {
                        /** @return int */
                        public function __clone()
                        {
                            echo "cleanup";
                        }
                    }',
                'output' => '<?php
                    final class Request
                    {
                        /**
                         * @return void
                         */
                        public function __clone()
                        {
                            echo "cleanup";
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidPrefixedReturnType' => [
                'input' => '<?php
                    /**
                     * @return string
                     * @psalm-return non-empty-string some description
                     */
                    function foo() {
                        return new stdClass();
                    }

                    /**
                     * @phpstan-return non-empty-string
                     */
                    function bar() {
                        return new stdClass();
                    }',
                'output' => '<?php
                    /**
                     * @return stdClass some description
                     */
                    function foo() {
                        return new stdClass();
                    }

                    /**
                     * @return stdClass
                     */
                    function bar() {
                        return new stdClass();
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'keepTheDescriptionOfAPrefixedReturnType' => [
                'input' => '<?php
                    /**
                     * @return stdClass
                     * @psalm-return ArrayObject the created object
                     */
                    function foo() {
                        return new stdClass();
                    }',
                'output' => '<?php
                    /**
                     * @return stdClass the created object
                     */
                    function foo() {
                        return new stdClass();
                    }',
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidReturnTypeWithWindowsLineEndings' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    /**
                     * Foo
                     *
                     * bar
                     *
                     * @return string
                     */
                    function foo() {
                        return new stdClass();
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    /**
                     * Foo
                     *
                     * bar
                     *
                     * @return stdClass
                     */
                    function foo() {
                        return new stdClass();
                    }'),
                'php_version' => '5.6',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidNullableReturnTypePreserveNotes' => [
                'input' => '<?php
                    namespace Foo;

                    class A {
                        /**
                         * @return string|null some notes
                         */
                        function foo() : ?string {
                            return "hello";
                        }
                    }',
                'output' => '<?php
                    namespace Foo;

                    class A {
                        /**
                         * @return string some notes
                         *
                         * @psalm-return \'hello\'
                         */
                        function foo() : string {
                            return "hello";
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnType' => [
                'input' => '<?php
                    class A {}
                    class B extends A {}

                    class C extends B {
                        public function getB(): ?\A {
                            return new B;
                        }
                        public function getC(): ?\A {
                            return new C;
                        }
                    }',
                'output' => '<?php
                    class A {}
                    class B extends A {}

                    class C extends B {
                        public function getB(): B {
                            return new B;
                        }
                        public function getC(): self {
                            return new C;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'dontNarrowReturnTypeOfTraitMethodToOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait Renames {
                        public string $name = "";

                        /** @return static */
                        public function withName(string $name): self {
                            $clone = clone $this;
                            $clone->name = $name;
                            return $clone;
                        }
                    }

                    final class A {
                        use Renames;
                    }

                    final class B {
                        use Renames;
                    }',
                'output' => '<?php
                    trait Renames {
                        public string $name = "";

                        /** @return static */
                        public function withName(string $name): self {
                            $clone = clone $this;
                            $clone->name = $name;
                            return $clone;
                        }
                    }

                    final class A {
                        use Renames;
                    }

                    final class B {
                        use Renames;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontNarrowReturnTypeOfPrivateTraitMethodToTheOneOfOneClass' => [
                'input' => '<?php
                    trait T {
                        private function get(): string|int {
                            return $this->value;
                        }
                    }

                    final class A {
                        use T;

                        private int $value = 0;
                    }

                    final class B {
                        use T;

                        private string $value = "";
                    }',
                'output' => '<?php
                    trait T {
                        private function get(): string|int {
                            return $this->value;
                        }
                    }

                    final class A {
                        use T;

                        private int $value = 0;
                    }

                    final class B {
                        use T;

                        private string $value = "";
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontNarrowReturnTypeOfClosureInTraitToOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function run(): void {
                            $f = function (): object {
                                return $this;
                            };
                            $g = fn(): object => $this;
                            $f();
                            $g();
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function run(): void {
                            $f = function (): object {
                                return $this;
                            };
                            $g = fn(): object => $this;
                            $f();
                            $g();
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'narrowReturnTypeOfAnonymousClassMethodInTrait' => [
                'input' => '<?php
                    trait T {
                        public function run(): object {
                            return new class {
                                public function get(): ?int {
                                    return random_int(0, 5);
                                }
                            };
                        }
                    }

                    final class A {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function run(): object {
                            return new class {
                                /**
                                 * @psalm-return int<0, 5>
                                 */
                                public function get(): int {
                                    return random_int(0, 5);
                                }
                            };
                        }
                    }

                    final class A {
                        use T;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'narrowReturnTypeOfMethodOfClassUsingTrait' => [
                'input' => '<?php
                    trait T {
                        public function get(): ?int {
                            return null;
                        }
                    }

                    final class A {
                        use T;

                        public function own(): ?A {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    trait T {
                        public function get(): ?int {
                            return null;
                        }
                    }

                    final class A {
                        use T;

                        public function own(): self {
                            return $this;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontNarrowTheReturnTypeOfAnOverriddenMethod' => [
                'input' => '<?php
                    abstract class Node {
                        public function getId(): string {
                            throw new LogicException("must override getId()");
                        }

                        public function isNegation(): bool {
                            return false;
                        }
                    }

                    final class Not extends Node {
                        private string $id = "not";

                        public function getId(): string {
                            return $this->id;
                        }

                        public function isNegation(): bool {
                            return (bool) rand(0, 1);
                        }
                    }',
                'output' => '<?php
                    abstract class Node {
                        public function getId(): string {
                            throw new LogicException("must override getId()");
                        }

                        public function isNegation(): bool {
                            return false;
                        }
                    }

                    final class Not extends Node {
                        private string $id = "not";

                        public function getId(): string {
                            return $this->id;
                        }

                        public function isNegation(): bool {
                            return (bool) rand(0, 1);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontNarrowTheReturnTypeOfAMethodOverriddenInAGrandchild' => [
                'input' => '<?php
                    class A {
                        /** @return ?int */
                        public function get() {
                            return 1;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        private ?int $value = null;

                        public function get() {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @return ?int */
                        public function get() {
                            return 1;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        private ?int $value = null;

                        public function get() {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontNarrowTheReturnTypeOfAMethodOverriddenInAnAnonymousClass' => [
                'input' => '<?php
                    class A {
                        public function get(): ?int {
                            return 1;
                        }
                    }

                    function f(): A {
                        return new class extends A {
                            private ?int $value = null;

                            public function get(): ?int {
                                return $this->value;
                            }
                        };
                    }',
                'output' => '<?php
                    class A {
                        public function get(): ?int {
                            return 1;
                        }
                    }

                    function f(): A {
                        return new class extends A {
                            private ?int $value = null;

                            public function get(): ?int {
                                return $this->value;
                            }
                        };
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontNarrowTheReturnTypeOfAMethodOverriddenByATraitOfTheChild' => [
                'input' => '<?php
                    trait T {
                        private ?int $value = null;

                        public function get(): ?int {
                            return $this->value;
                        }
                    }

                    class A {
                        public function get(): ?int {
                            return 1;
                        }
                    }

                    class B extends A {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        private ?int $value = null;

                        public function get(): ?int {
                            return $this->value;
                        }
                    }

                    class A {
                        public function get(): ?int {
                            return 1;
                        }
                    }

                    class B extends A {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontAddTheReturnTypeOfAnOverriddenMethodItsBodyReturns' => [
                'input' => '<?php
                    class A {
                        public function isNegation() {
                            return false;
                        }
                    }

                    class B extends A {
                        /** @return bool */
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function isNegation() {
                            return false;
                        }
                    }

                    class B extends A {
                        /** @return bool */
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'addTheReturnTypeOfAnOverriddenMethodContainingTheOneItsOverrideDeclares' => [
                'input' => '<?php
                    class A {
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }

                    class B extends A {
                        /** @return false */
                        public function isNegation() {
                            return false;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return bool
                         */
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }

                    class B extends A {
                        /** @return false */
                        public function isNegation() {
                            return false;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAddTheReturnTypeOfAMethodItsBodyReturnsOverriddenByATraitOfTheChild' => [
                'input' => '<?php
                    trait T {
                        /** @return bool */
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }

                    class A {
                        public function isNegation() {
                            return false;
                        }
                    }

                    class B extends A {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        /** @return bool */
                        public function isNegation() {
                            return (bool) rand(0, 1);
                        }
                    }

                    class A {
                        public function isNegation() {
                            return false;
                        }
                    }

                    class B extends A {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'addTheStaticReturnTypeOfAnOverriddenMethodWhoseOverrideDeclaresStatic' => [
                'input' => '<?php
                    class A {
                        public function self() {
                            return $this;
                        }
                    }

                    class B extends A {
                        /** @return static */
                        public function self() {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return static
                         */
                        public function self() {
                            return $this;
                        }
                    }

                    class B extends A {
                        /** @return static */
                        public function self() {
                            return $this;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfAnOverriddenMethodToTheOneItsBodyReturns' => [
                'input' => '<?php
                    class A {
                        public function name(): int {
                            return "a";
                        }
                    }

                    class B extends A {
                        public function name(): int {
                            return 1;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function name(): int {
                            return "a";
                        }
                    }

                    class B extends A {
                        public function name(): int {
                            return 1;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfAnOverriddenMethodToVoid' => [
                'input' => '<?php
                    class A {
                        /** @return int */
                        public function id() {
                        }
                    }

                    class B extends A {
                        public function id(): int {
                            return 1;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @return int */
                        public function id() {
                        }
                    }

                    class B extends A {
                        public function id(): int {
                            return 1;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfAnOverriddenMethodToTheNullableOneItsBodyReturns' => [
                'input' => '<?php
                    class A {
                        public function get(): object {
                            return rand(0, 1) ? new ArrayObject() : null;
                        }
                    }

                    class B extends A {
                        public function get(): object {
                            return new stdClass();
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function get(): object {
                            return rand(0, 1) ? new ArrayObject() : null;
                        }
                    }

                    class B extends A {
                        public function get(): object {
                            return new stdClass();
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfAnOverriddenMethodToTheFalsableOneItsBodyReturns' => [
                'input' => '<?php
                    class A {
                        public function get(): object {
                            return rand(0, 1) ? new ArrayObject() : false;
                        }
                    }

                    class B extends A {
                        public function get(): object {
                            return new stdClass();
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function get(): object {
                            return rand(0, 1) ? new ArrayObject() : false;
                        }
                    }

                    class B extends A {
                        public function get(): object {
                            return new stdClass();
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToANullableOneTheInterfaceDoesNotAllow' => [
                'input' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    final class User implements HasName {
                        public function name(): string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }',
                'output' => '<?php
                    interface HasName {
                        public function name(): string;
                    }

                    final class User implements HasName {
                        public function name(): string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToAFalsableOneTheParentDoesNotAllow' => [
                'input' => '<?php
                    abstract class Named {
                        abstract public function name(): string;
                    }

                    class User extends Named {
                        public function name(): string {
                            return rand(0, 1) ? "a" : false;
                        }
                    }',
                'output' => '<?php
                    abstract class Named {
                        abstract public function name(): string;
                    }

                    class User extends Named {
                        public function name(): string {
                            return rand(0, 1) ? "a" : false;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToOneTheGrandparentDoesNotAllow' => [
                'input' => '<?php
                    class A {
                        public function id(): int {
                            return 1;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        public function id(): int {
                            return "a";
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function id(): int {
                            return 1;
                        }
                    }

                    class B extends A {}

                    class C extends B {
                        public function id(): int {
                            return "a";
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToOneANativeInterfaceDoesNotAllow81' => [
                'input' => '<?php
                    final class C implements Countable {
                        public function count(): int {
                            return "a";
                        }
                    }',
                'output' => '<?php
                    final class C implements Countable {
                        public function count(): int {
                            return "a";
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'fixTheReturnTypeOfAMethodWithReturnTypeWillChange81' => [
                'input' => '<?php
                    final class C implements Countable {
                        #[ReturnTypeWillChange]
                        public function count(): int {
                            return "a";
                        }
                    }',
                'output' => '<?php
                    final class C implements Countable {
                        #[ReturnTypeWillChange]
                        public function count(): string {
                            return "a";
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'fixTheReturnTypeToANullableOneTheInterfaceAllows' => [
                'input' => '<?php
                    interface HasParent {
                        public function parent(): ?self;
                    }

                    final class Node implements HasParent {
                        public function parent(): Node {
                            return rand(0, 1) ? new Node() : null;
                        }
                    }',
                'output' => '<?php
                    interface HasParent {
                        public function parent(): ?self;
                    }

                    final class Node implements HasParent {
                        public function parent(): self|null {
                            return rand(0, 1) ? new Node() : null;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontRemoveTheReturnTypeTheInterfaceRequires74' => [
                'input' => '<?php
                    interface A {}
                    final class B implements A {}
                    final class C implements A {}

                    interface Maker {
                        public function make(): A;
                    }

                    final class BMaker implements Maker {
                        public function make(): B {
                            return rand(0, 1) ? new B() : new C();
                        }
                    }',
                'output' => '<?php
                    interface A {}
                    final class B implements A {}
                    final class C implements A {}

                    interface Maker {
                        public function make(): A;
                    }

                    final class BMaker implements Maker {
                        public function make(): B {
                            return rand(0, 1) ? new B() : new C();
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToOneTheInterfaceOfAChildDoesNotAllow' => [
                'input' => '<?php
                    interface HasId {
                        public function id(): int;
                    }

                    class A {
                        public function id(): int {
                            return "a";
                        }
                    }

                    class B extends A implements HasId {}',
                'output' => '<?php
                    interface HasId {
                        public function id(): int;
                    }

                    class A {
                        public function id(): int {
                            return "a";
                        }
                    }

                    class B extends A implements HasId {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToVoidTheInterfaceOfAChildDoesNotAllow' => [
                'input' => '<?php
                    interface HasId {
                        public function id(): int;
                    }

                    class A {
                        /** @return positive-int */
                        public function id(): int {
                            echo 1;
                        }
                    }

                    class B extends A implements HasId {}',
                'output' => '<?php
                    interface HasId {
                        public function id(): int;
                    }

                    class A {
                        /** @return positive-int */
                        public function id(): int {
                            echo 1;
                        }
                    }

                    class B extends A implements HasId {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAddAReturnTypeTheInterfaceOfAChildDoesNotAllow' => [
                'input' => '<?php
                    interface HasId {
                        public function id(string $s): int;
                    }

                    class A {
                        public function id(string $s) {
                            return $s;
                        }
                    }

                    class B extends A implements HasId {}',
                'output' => '<?php
                    interface HasId {
                        public function id(string $s): int;
                    }

                    class A {
                        public function id(string $s) {
                            return $s;
                        }
                    }

                    class B extends A implements HasId {}',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToOneTheFixOfAnOverrideMayNotRespect' => [
                'input' => '<?php
                    class A {
                        public function id(int $i, bool $b): int|string {
                            return rand(0, 1) ? $i : $b;
                        }
                    }

                    class B extends A {
                        public function id(int $i, bool $b): int {
                            return (string) $i;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function id(int $i, bool $b): int|string {
                            return rand(0, 1) ? $i : $b;
                        }
                    }

                    class B extends A {
                        /**
                         * @psalm-return decimal-int-string
                         */
                        public function id(int $i, bool $b): string {
                            return (string) $i;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeToOneTheAbstractMethodOfATraitDoesNotAllow' => [
                'input' => '<?php
                    trait T {
                        abstract public function id(): int;
                    }

                    class A {
                        use T;

                        public function id(): int {
                            return "a";
                        }
                    }',
                'output' => '<?php
                    trait T {
                        abstract public function id(): int;
                    }

                    class A {
                        use T;

                        public function id(): int {
                            return "a";
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAddANativeReturnTypeAnOverrideDoesNotDeclare' => [
                'input' => '<?php
                    class A {
                        /** @return int */
                        public function id() {
                            return "a";
                        }
                    }

                    class B extends A {
                        /** @return \'a\' */
                        public function id() {
                            return "a";
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @return int */
                        public function id() {
                            return "a";
                        }
                    }

                    class B extends A {
                        /** @return \'a\' */
                        public function id() {
                            return "a";
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'fixTheReturnTypeOfAPrivateMethodNamedAsTheOneOfTheParent' => [
                'input' => '<?php
                    class A {
                        private function id(): int {
                            return 1;
                        }

                        public function get(): int {
                            return $this->id();
                        }
                    }

                    class B extends A {
                        private function id(): int {
                            return "a";
                        }

                        public function name(): string {
                            return (string) $this->id();
                        }
                    }',
                'output' => '<?php
                    class A {
                        private function id(): int {
                            return 1;
                        }

                        public function get(): int {
                            return $this->id();
                        }
                    }

                    class B extends A {
                        private function id(): string {
                            return "a";
                        }

                        public function name(): string {
                            return (string) $this->id();
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAddTheReturnTypeOfATraitMethodOfOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function self() {
                            return $this;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function self() {
                            return $this;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfATraitMethodToTheOneOfOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function self(): int {
                            return $this;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function self(): int {
                            return $this;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfATraitMethodToTheNullableOneOfOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function self(): object {
                            return rand(0, 1) ? $this : null;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function self(): object {
                            return rand(0, 1) ? $this : null;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontFixTheReturnTypeOfATraitMethodToTheFalsableOneOfOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function self(): object {
                            return rand(0, 1) ? $this : false;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function self(): object {
                            return rand(0, 1) ? $this : false;
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAddTheReturnTypeOfAClosureInATraitOfOneOfTheClassesUsingIt' => [
                'input' => '<?php
                    trait T {
                        public function run(): void {
                            $f = function () {
                                return $this;
                            };
                            $f();
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function run(): void {
                            $f = function () {
                                return $this;
                            };
                            $f();
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'fixTheReturnTypeOfATraitMethodWithoutAReturnToVoid' => [
                'input' => '<?php
                    trait T {
                        /** @return int */
                        public function run() {
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'output' => '<?php
                    trait T {
                        public function run(): void {
                        }
                    }

                    final class A {
                        use T;
                    }

                    final class B {
                        use T;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'narrowTheReturnTypeOfMethodsThatTheChildClassDoesNotOverride' => [
                'input' => '<?php
                    class A {
                        private function get(): ?int {
                            return 1;
                        }

                        public function name(): ?string {
                            return "a";
                        }

                        public function call(): void {
                            echo $this->get();
                        }
                    }

                    class B extends A {
                        private ?int $value = null;

                        public function get(): ?int {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return int
                         *
                         * @psalm-return 1
                         */
                        private function get(): ?int {
                            return 1;
                        }

                        /**
                         * @return string
                         *
                         * @psalm-return \'a\'
                         */
                        public function name(): ?string {
                            return "a";
                        }

                        public function call(): void {
                            echo $this->get();
                        }
                    }

                    class B extends A {
                        private ?int $value = null;

                        public function get(): ?int {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontReplaceConditionalReturnTypeWithTheBoundOfItsParameter' => [
                'input' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function fill(array $values): array
                    {
                        if (rand(0, 1)) {
                            return $values;
                        }

                        return [1, 2];
                    }',
                'output' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function fill(array $values): array
                    {
                        if (rand(0, 1)) {
                            return $values;
                        }

                        return [1, 2];
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificConditionalReturnTypeWithTheBoundOfItsParameter' => [
                'input' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? array<int> : array<string>)
                     */
                    function fill(array $values): array
                    {
                        return $values;
                    }',
                'output' => '<?php
                    /**
                     * @param list<int> $values
                     *
                     * @return int[]
                     *
                     * @psalm-return list<int>
                     */
                    function fill(array $values): array
                    {
                        return $values;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    /**
                     * @param iterable[_]<int> $numbers
                     * @return Generator<int, int>
                     * @psalm-pure
                     */
                    function each(iterable $numbers): Generator
                    {
                        foreach ($numbers as $number) {
                            yield $number;
                        }
                    }

                    /**
                     * @param Closure[_](): int $f
                     * @return Closure
                     * @psalm-pure
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'output' => '<?php
                    /**
                     * @param iterable[_]<int> $numbers
                     *
                     * @psalm-pure
                     *
                     * @psalm-return Generator[impure]<int, int, mixed, null>
                     */
                    function each(iterable $numbers): Generator
                    {
                        foreach ($numbers as $number) {
                            yield $number;
                        }
                    }

                    /**
                     * @param Closure[_](): int $f
                     *
                     * @return Closure
                     *
                     * @psalm-pure
                     *
                     * @psalm-return Closure[impure]():int
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'keepReturnTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     * @return Closure(): int
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'output' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     * @return Closure(): int
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'keepReturnTypeWhenTheUnderscorePurityIsThatOfAClosureParam' => [
                'input' => '<?php
                    /**
                     * @param Closure(Closure[_](): int): int $f
                     * @return Closure
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'output' => '<?php
                    /**
                     * @param Closure(Closure[_](): int): int $f
                     * @return Closure
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     */
                    function same(Closure $f): string
                    {
                        return $f;
                    }',
                'output' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     *
                     * @psalm-return Closure[impure]():int
                     */
                    function same(Closure $f): Closure
                    {
                        return $f;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'addMissingClosureReturnTypeWithTheBoundOfTheUnderscorePurity' => [
                'input' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     */
                    function foo(Closure $f): void {
                        $g = function () use ($f) {
                            return $f;
                        };
                        $g();
                    }',
                'output' => '<?php
                    /**
                     * @param Closure[_](): int $f
                     */
                    function foo(Closure $f): void {
                        $g = /**
                         * @psalm-return Closure[impure]():int
                         */
                        function () use ($f): Closure {
                            return $f;
                        };
                        $g();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeKeepsNativeTypeOfTemplate' => [
                'input' => '<?php
                    class A {}
                    class B extends A {}

                    /**
                     * @template T of B
                     * @param T $b
                     * @return A
                     */
                    function foo(A $b): A {
                        return $b;
                    }',
                'output' => '<?php
                    class A {}
                    class B extends A {}

                    /**
                     * @template T of B
                     *
                     * @param T $b
                     *
                     * @return B
                     *
                     * @psalm-return T
                     */
                    function foo(A $b): A {
                        return $b;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeKeepsNativeTypeOfUnion74' => [
                'input' => '<?php
                    interface I {}
                    class A implements I {}
                    class B implements I {}

                    function foo(bool $a): I {
                        return $a ? new A() : new B();
                    }',
                'output' => '<?php
                    interface I {}
                    class A implements I {}
                    class B implements I {}

                    /**
                     * @return A|B
                     */
                    function foo(bool $a): I {
                        return $a ? new A() : new B();
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeKeepsNativeSelfOfTemplate' => [
                'input' => '<?php
                    class A {
                        /**
                         * @template T of self
                         * @param T $a
                         * @return self
                         */
                        public static function foo(self $a): self {
                            return $a;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @template T of self
                         *
                         * @param T $a
                         *
                         * @return self
                         *
                         * @psalm-return T
                         */
                        public static function foo(self $a): self {
                            return $a;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeRemovesNativeTypeThatRejectsTemplate' => [
                'input' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     */
                    function foo(int $i): array {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @template T of int
                     *
                     * @param T $i
                     *
                     * @return int
                     *
                     * @psalm-return T
                     */
                    function foo(int $i) {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificClosureReturnTypeWithTheBoundOfAnOuterParameter' => [
                'input' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function foo(array $values): array {
                        $f = function () use ($values): array {
                            return $values;
                        };
                        return $f();
                    }',
                'output' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function foo(array $values): array {
                        $f = /**
                         * @return int[]
                         *
                         * @psalm-return list<int>
                         */
                        function () use ($values): array {
                            return $values;
                        };
                        return $f();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'addMissingClosureReturnTypeWithTheBoundOfAnOuterParameter' => [
                'input' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function foo(array $values): array {
                        $f = fn() => $values;
                        return $f();
                    }',
                'output' => '<?php
                    /**
                     * @param list<int> $values
                     * @return ($values is non-empty-list ? non-empty-list<int> : list<int>)
                     */
                    function foo(array $values): array {
                        $f = /**
                         * @return int[]
                         *
                         * @psalm-return list<int>
                         */
                        fn(): array => $values;
                        return $f();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
            ],
            'keepNativeFloatThatConvertsTemplate' => [
                'input' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     */
                    function foo(int $i): float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @template T of int
                     * @param T $i
                     */
                    function foo(int $i): float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'keepNativeFloatThatConvertsTemplateOfIntOrFloat' => [
                'input' => '<?php
                    /**
                     * @template T of int|float
                     * @param T $i
                     */
                    function foo(int|float $i): float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @template T of int|float
                     * @param T $i
                     */
                    function foo(int|float $i): float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'keepNativeFloatThatConvertsInt' => [
                'input' => '<?php
                    declare(strict_types=1);

                    final class Backup
                    {
                        private ?int $size = null;

                        public function size(): float
                        {
                            return $this->size ?? 13;
                        }
                    }',
                'output' => '<?php
                    declare(strict_types=1);

                    final class Backup
                    {
                        private ?int $size = null;

                        public function size(): float
                        {
                            return $this->size ?? 13;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'keepNativeFloatThatConvertsIntWithSafeTypes' => [
                'input' => '<?php
                    declare(strict_types=1);

                    final class Backup
                    {
                        private ?int $size = null;

                        public function size(): float
                        {
                            return $this->size ?? 13;
                        }
                    }',
                'output' => '<?php
                    declare(strict_types=1);

                    final class Backup
                    {
                        private ?int $size = null;

                        public function size(): float
                        {
                            return $this->size ?? 13;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'keepNativeFloatOfClosureThatConvertsInt' => [
                'input' => '<?php
                    $f = function (int $i): float {
                        return $i;
                    };
                    $g = fn(int $i): float => $i;',
                'output' => '<?php
                    $f = function (int $i): float {
                        return $i;
                    };
                    $g = fn(int $i): float => $i;',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificNullableFloatThatConvertsInt' => [
                'input' => '<?php
                    function foo(int $i): ?float {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i): float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixOnlyDocblockOfNullableFloatThatConvertsDocblockIntWithSafeTypes' => [
                'input' => '<?php
                    /** @param int $i */
                    function foo($i): ?float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @param int $i
                     *
                     * @return float
                     */
                    function foo($i): ?float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => true,
            ],
            'fixLessSpecificUnionWithFloatThatConvertsInt' => [
                'input' => '<?php
                    function foo(int $i): float|string {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i): float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificIntOrFloatThatConvertsNothing' => [
                'input' => '<?php
                    function foo(int $i): int|float {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i): int {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificDocblockFloatThatConvertsNothing' => [
                'input' => '<?php
                    /** @return float */
                    function foo(int $i) {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int $i): int {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidNullableReturnTypeOfFloatThatConvertsInt' => [
                'input' => '<?php
                    function foo(?int $i): float {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(?int $i): float|null {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidNullableReturnTypeOfFloatThatConvertsIntWithAnOverride' => [
                'input' => '<?php
                    class A {
                        public function foo(?int $i): float {
                            return $i;
                        }
                    }

                    class B extends A {
                        public function foo(?int $i): float {
                            return 1.5;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(?int $i): float|null {
                            return $i;
                        }
                    }

                    class B extends A {
                        public function foo(?int $i): float {
                            return 1.5;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidNullableReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidFalsableReturnTypeOfFloatThatConvertsInt' => [
                'input' => '<?php
                    function foo(int|false $i): float {
                        return $i;
                    }',
                'output' => '<?php
                    function foo(int|false $i): float|false {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeOfFloatThatConvertsInt' => [
                'input' => '<?php
                    declare(strict_types=1);

                    /** @param int|list<int> $i */
                    function foo(int|array $i): float {
                        return $i;
                    }',
                'output' => '<?php
                    declare(strict_types=1);

                    /**
                     * @param int|list<int> $i
                     *
                     * @return float|int[]
                     *
                     * @psalm-return float|list<int>
                     */
                    function foo(int|array $i): array|float {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidFalsableReturnTypeRemovesNativeFloatThatConvertsInt74' => [
                'input' => '<?php
                    /** @param int|false $i */
                    function foo($i): float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @param int|false $i
                     *
                     * @return false|int
                     */
                    function foo($i) {
                        return $i;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
            ],
            'dontRemoveNativeFloatThatConvertsIntWhenAnOverrideReturnsAFloat74' => [
                'input' => '<?php
                    class A {
                        /** @param int|false $i */
                        public function foo($i): float {
                            return $i;
                        }
                    }

                    class B extends A {
                        /** @param int|false $i */
                        public function foo($i): float {
                            return 1.5;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @param int|false $i */
                        public function foo($i): float {
                            return $i;
                        }
                    }

                    class B extends A {
                        /** @param int|false $i */
                        public function foo($i): float {
                            return 1.5;
                        }
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidFalsableReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeRemovesNativeFloatThatConvertsInt74' => [
                'input' => '<?php
                    /** @param int|list<int> $i */
                    function foo($i): float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @param int|list<int> $i
                     *
                     * @return int|int[]
                     *
                     * @psalm-return int|list<int>
                     */
                    function foo($i) {
                        return $i;
                    }',
                'php_version' => '7.4',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeRemovesNativeFloatThatConvertsIntForAResource' => [
                'input' => '<?php
                    /** @param int|resource $i */
                    function foo($i): float {
                        return $i;
                    }',
                'output' => '<?php
                    /**
                     * @param int|resource $i
                     *
                     * @return int|resource
                     */
                    function foo($i) {
                        return $i;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidReturnTypeRemovesNativeStringThatRejectsStringableTemplate' => [
                'input' => '<?php
                    declare(strict_types=1);

                    /**
                     * @template T of Stringable
                     * @param T $s
                     */
                    function foo(Stringable $s): string {
                        return $s;
                    }',
                'output' => '<?php
                    declare(strict_types=1);

                    /**
                     * @template T of Stringable
                     *
                     * @param T $s
                     *
                     * @return Stringable
                     *
                     * @psalm-return T
                     */
                    function foo(Stringable $s) {
                        return $s;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
            ],
            'fixLessSpecificReturnTypeWithTheBoundsOfAParamNarrowedInBetween' => [
                'input' => '<?php
                    /**
                     * @param int|string $x
                     * @return ($x is int ? array<scalar> : array<scalar>)
                     */
                    function foo(int|string $x): array {
                        $original = $x;
                        if (is_int($x)) {
                            return [$original, $x];
                        }
                        exit;
                    }',
                'output' => '<?php
                    /**
                     * @param int|string $x
                     *
                     * @return (int|string)[]
                     *
                     * @psalm-return list{int|string, int|string}
                     */
                    function foo(int|string $x): array {
                        $original = $x;
                        if (is_int($x)) {
                            return [$original, $x];
                        }
                        exit;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
            ],
            'dontAddMixedClosureReturnTypeOfAnOuterParameter' => [
                'input' => '<?php
                    /**
                     * @return ($x is int ? int : mixed)
                     */
                    function foo(mixed $x): mixed {
                        $f = fn() => $x;
                        return $f();
                    }',
                'output' => '<?php
                    /**
                     * @return ($x is int ? int : mixed)
                     */
                    function foo(mixed $x): mixed {
                        $f = fn() => $x;
                        return $f();
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
            ],
            'fixInvalidIntReturnTypeJustInPhpDoc' => [
                'input' => '<?php
                    class A {
                        /**
                         * @return int
                         * @psalm-suppress InvalidReturnType
                         */
                        protected function foo() {}
                    }

                    class B extends A {
                        /**
                         * @return int
                         */
                        protected function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return int
                         * @psalm-suppress InvalidReturnType
                         */
                        protected function foo() {}
                    }

                    class B extends A {
                        /**
                         * @return void
                         */
                        protected function foo() {}
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => true,
            ],
            'fixInvalidIntReturnTypeJustInPhpDocWhenDisallowingBackwardsIncompatibleChanges' => [
                'input' => '<?php
                    class A {
                        /**
                         * @return int
                         */
                        protected function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return void
                         */
                        protected function foo() {}
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'fixInvalidIntReturnTypeInFinalMethodWhenDisallowingBackwardsIncompatibleChanges' => [
                'input' => '<?php
                    class A {
                        /**
                         * @return int
                         */
                        protected final function foo() {}
                    }',
                'output' => '<?php
                    class A {
                        protected final function foo(): void {}
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'fixInvalidIntReturnTypeInFinalClassWhenDisallowingBackwardsIncompatibleChanges' => [
                'input' => '<?php
                    final class A {
                        /**
                         * @return int
                         */
                        protected function foo() {}
                    }',
                'output' => '<?php
                    final class A {
                        protected function foo(): void {}
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'fixInvalidIntReturnTypeInFunctionWhenDisallowingBackwardsIncompatibleChanges' => [
                'input' => '<?php
                    /**
                     * @return int
                     */
                    function foo() {}',
                'output' => '<?php
                    function foo(): void {}',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontReplaceValidReturnTypePreventingBackwardsIncompatibility' => [
                'input' => '<?php
                    class A {
                        /**
                         * @return int[]|null
                         */
                        public function foo(): ?array {
                            return ["hello"];
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return string[]
                         *
                         * @psalm-return list{\'hello\'}
                         */
                        public function foo(): ?array {
                            return ["hello"];
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => false,
            ],
            'dontReplaceValidReturnTypeAllowBackwardsIncompatibility' => [
                'input' => '<?php
                    class A {
                        /**
                         * @return int[]|null
                         */
                        public function foo(): ?array {
                            return ["hello"];
                        }
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @return string[]
                         *
                         * @psalm-return list{\'hello\'}
                         */
                        public function foo(): array {
                            return ["hello"];
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontAlterForLessSpecificReturnTypeWhenInheritDocPresent' => [
                'input' => '<?php
                    class A {
                        /** @return A */
                        public function getMe() {
                            return $this;
                        }
                    }

                    class B extends A {
                        /** @inheritdoc */
                        public function getMe() {
                            return $this;
                        }
                    }',
                'output' => '<?php
                    class A {
                        /** @return A */
                        public function getMe() {
                            return $this;
                        }
                    }

                    class B extends A {
                        /** @inheritdoc */
                        public function getMe() {
                            return $this;
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['LessSpecificReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'dontOOM' => [
                'input' => '<?php
                    class FC {
                        public function __invoke() : void {}
                    }

                    function foo(): string {
                        if (rand(0, 1)) {
                            $cb = new FC();
                        } else {
                            $cb = function() {};
                        }
                        $cb();
                    }',
                'output' => '<?php
                    class FC {
                        public function __invoke() : void {}
                    }

                    function foo(): string {
                        if (rand(0, 1)) {
                            $cb = new FC();
                        } else {
                            $cb = function() {};
                        }
                        $cb();
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['InvalidReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'tryCatchReturn' => [
                'input' => '<?php
                    function scope(){
                        try{
                            return func();
                        }
                        catch(Exception $e){
                            return null;
                        }
                    }

                    function func(): stdClass{
                        return new stdClass();
                    }',
                'output' => '<?php
                    function scope(): ?stdClass{
                        try{
                            return func();
                        }
                        catch(Exception $e){
                            return null;
                        }
                    }

                    function func(): stdClass{
                        return new stdClass();
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'switchReturn' => [
                'input' => '<?php
                    /**
                     * @param string $a
                     */
                    function get_form_fields(string $a) {
                        switch($a){
                            default:
                                return [];
                        }
                    }',
                'output' => '<?php
                    /**
                     * @param string $a
                     *
                     * @psalm-return array<never, never>
                     */
                    function get_form_fields(string $a): array {
                        switch($a){
                            default:
                                return [];
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'GenericObjectInSignature' => [
                'input' => '<?php
                    /**
                     * @template T
                     */
                    class container {
                        /**
                         * @var T
                         */
                        private $c;
                        /**
                         * @param T $c
                         */
                        public function __construct($c) { $this->c = $c; }
                    }
                    class a {
                        public function test()
                        {
                            $a = new container(1);
                            return $a;
                        }
                    }',
                'output' => '<?php
                    /**
                     * @template T
                     */
                    class container {
                        /**
                         * @var T
                         */
                        private $c;
                        /**
                         * @param T $c
                         */
                        public function __construct($c) { $this->c = $c; }
                    }
                    class a {
                        /**
                         * @psalm-return container<1>
                         */
                        public function test(): container
                        {
                            $a = new container(1);
                            return $a;
                        }
                    }',
                'php_version' => '7.3',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'OrFalseInReturn' => [
                'input' => '<?php
                    function a() {
                        /** @var false|array $a */
                        $a = false;
                        return $a;
                    }',
                'output' => '<?php
                    function a(): array|false {
                        /** @var false|array $a */
                        $a = false;
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'OrFalseNullInReturn' => [
                'input' => '<?php
                    function a() {
                        /** @var array|false|null $a */
                        $a = false;
                        return $a;
                    }',
                'output' => '<?php
                    function a(): array|false|null {
                        /** @var array|false|null $a */
                        $a = false;
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'NullUnionReturn8' => [
                'input' => '<?php
                    function a() {
                        /** @var int|string|null $a */
                        $a = 0;
                        return $a;
                    }',
                'output' => '<?php
                    function a(): int|string|null {
                        /** @var int|string|null $a */
                        $a = 0;
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'NullableReturn8' => [
                'input' => '<?php
                    function a() {
                        /** @var int|null $a */
                        $a = 0;
                        return $a;
                    }',
                'output' => '<?php
                    function a(): int|null {
                        /** @var int|null $a */
                        $a = 0;
                        return $a;
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'NullableReturn7' => [
                'input' => '<?php
                    function a() {
                        /** @var int|null $a */
                        $a = 0;
                        return $a;
                    }',
                'output' => '<?php
                    function a(): ?int {
                        /** @var int|null $a */
                        $a = 0;
                        return $a;
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'ForeignStatic' => [
                'input' => '<?php
                    class a {
                        public function g(): static { return $this; }
                    }
                    class b extends a {}

                    class c {
                        public function a() { return (new a)->g(); }
                        public function b() { return (new b)->g(); }
                    }
                ',
                'output' => '<?php
                    class a {
                        public function g(): static { return $this; }
                    }
                    class b extends a {}

                    class c {
                        public function a(): a { return (new a)->g(); }
                        public function b(): b { return (new b)->g(); }
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'ForeignStaticIntersection' => [
                'input' => '<?php
                    class a {
                        public function g(): static { return $this; }
                    }
                    class b extends a {}

                    class c {
                        public function a() { return (new a)->g(); }
                        public function b() { return (new b)->g(); }
                    }
                ',
                'output' => '<?php
                    class a {
                        public function g(): static { return $this; }
                    }
                    class b extends a {}

                    class c {
                        public function a(): a { return (new a)->g(); }
                        public function b(): b { return (new b)->g(); }
                    }
                ',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'ArrowFunction' => [
                'input' => '<?php
                    fn () => 0;
                ',
                'output' => '<?php
                    fn (): int => 0;
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingClosureReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'Intersection80' => [
                'input' => '<?php
                    /**
                     * @template T
                     */
                    class container1 {}
                    /**
                     * @template TT
                     * @extends container1<TT>
                     */
                    class container2 extends container1 {}

                    function ret() {
                        /** @var container1<int>&container2<int> $a */
                        $a = new container1;
                        return $a;
                    }
                ',
                'output' => '<?php
                    /**
                     * @template T
                     */
                    class container1 {}
                    /**
                     * @template TT
                     * @extends container1<TT>
                     */
                    class container2 extends container1 {}

                    /**
                     * @return container1&container2
                     *
                     * @psalm-return container1<int>&container2<int>
                     */
                    function ret(): container2 {
                        /** @var container1<int>&container2<int> $a */
                        $a = new container1;
                        return $a;
                    }
                ',
                'php_version' => '8.0',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
            'Intersection81' => [
                'input' => '<?php
                    /**
                     * @template T
                     */
                    class container1 {}
                    /**
                     * @template TT
                     * @extends container1<TT>
                     */
                    class container2 extends container1 {}

                    function ret() {
                        /** @var container1<int>&container2<int> $a */
                        $a = new container1;
                        return $a;
                    }
                ',
                'output' => '<?php
                    /**
                     * @template T
                     */
                    class container1 {}
                    /**
                     * @template TT
                     * @extends container1<TT>
                     */
                    class container2 extends container1 {}

                    /**
                     * @psalm-return container1<int>&container2<int>
                     */
                    function ret(): container1&container2 {
                        /** @var container1<int>&container2<int> $a */
                        $a = new container1;
                        return $a;
                    }
                ',
                'php_version' => '8.1',
                'issues_to_fix' => ['MissingReturnType'],
                'safe_types' => false,
                'allow_backwards_incompatible_changes' => true,
            ],
        ];
    }
}

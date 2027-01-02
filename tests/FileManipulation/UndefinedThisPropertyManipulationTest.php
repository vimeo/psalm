<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

final class UndefinedThisPropertyManipulationTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        $ensure_override = static function (TestConfig $config): void {
            $config->ensure_override_attribute = true;
        };
        $suppress = static function (TestConfig $config): void {
            $config->setAdvancedErrorLevel('UndefinedThisPropertyAssignment', [
                ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
            ]);
        };

        return [
            'declareAssignedProperties' => [
                'input' => '<?php
                    class Test {
                        const LIMIT = 10;

                        function fun1(): void {
                            $this->intProps = 123;
                            $this->objectProps = new Test();
                            $this->intProps = 456;
                        }
                    }',
                'output' => '<?php
                    class Test {
                        const LIMIT = 10;

                        public $intProps;

                        public $objectProps;

                        function fun1(): void {
                            $this->intProps = 123;
                            $this->objectProps = new Test();
                            $this->intProps = 456;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'declareReadPropertyBeforeTheDocblockAndAttributesOfTheFirstMember' => [
                'input' => '<?php
                    final class Test {
                        use T;

                        private int $declared = 0;

                        /** @return mixed */
                        #[\Deprecated]
                        function get() {
                            return fn() => $this->value;
                        }
                    }

                    trait T {}',
                'output' => '<?php
                    final class Test {
                        use T;

                        public $value;

                        private int $declared = 0;

                        /** @return mixed */
                        #[\Deprecated]
                        function get() {
                            return fn() => $this->value;
                        }
                    }

                    trait T {}',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'leaveAFileWithAPromotedPropertyThePhpVersionRejects' => [
                'input' => '<?php
                    final class Promoted {
                        public function __construct(private readonly string $name) {}

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'output' => '<?php
                    final class Promoted {
                        public function __construct(private readonly string $name) {}

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'leaveAFileWithAReadonlyPropertyThePhpVersionRejects' => [
                'input' => '<?php
                    final class Test {
                        private readonly string $name;

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'output' => '<?php
                    final class Test {
                        private readonly string $name;

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'leaveAFileWithAnAsymmetricVisibilityThePhpVersionRejects' => [
                'input' => '<?php
                    final class Test {
                        public private(set) string $name;

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'output' => '<?php
                    final class Test {
                        public private(set) string $name;

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'leaveAFileWhoseParseErrorIsFoundByTheAnalysis' => [
                'input' => '<?php
                    final class Test {
                        public function __construct(array $options = [], ArrayObject $items = new ArrayObject()) {}

                        public function get(): int {
                            return $this->value;
                        }
                    }',
                'output' => '<?php
                    final class Test {
                        public function __construct(array $options = [], ArrayObject $items = new ArrayObject()) {}

                        public function get(): int {
                            return $this->value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'leaveAFileWhoseParseErrorIsSuppressed' => [
                'input' => '<?php
                    final class Promoted {
                        public function __construct(private readonly string $name) {}

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'output' => '<?php
                    final class Promoted {
                        public function __construct(private readonly string $name) {}

                        public function get(): string {
                            return $this->name;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setCustomErrorLevel('ParseError', TestConfig::REPORT_SUPPRESS);
                },
            ],
            'changeAFileUsingAClassOfAFileWithAParseError' => [
                'input' => '<?php
                    final class Test {
                        public function get(Promoted $promoted): string {
                            return $this->name . $promoted->get();
                        }
                    }',
                'output' => '<?php
                    final class Test {
                        public $name;

                        public function get(Promoted $promoted): string {
                            return $this->name . $promoted->get();
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => ['promoted.php' => '<?php
                    final class Promoted {
                        public function __construct(private readonly string $name) {}

                        public function get(): string {
                            return $this->name;
                        }
                    }'],
            ],
            'declareThePropertyOfAnAnonymousClass' => [
                'input' => '<?php
                    $o = new class {
                        public function set(): void {
                            $this->value = 1;
                        }
                    };',
                'output' => '<?php
                    $o = new class {
                        public $value;

                        public function set(): void {
                            $this->value = 1;
                        }
                    };',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'declareThePropertyApartFromTheOverrideAttributeOfTheFirstMethod' => [
                'input' => '<?php
                    interface Job { public function run(): void; }

                    final class Import implements Job
                    {
                        public function run(): void
                        {
                            $this->done = true;
                        }
                    }',
                'output' => '<?php
                    interface Job { public function run(): void; }

                    final class Import implements Job
                    {
                        public $done;

                        #[\Override]
                        public function run(): void
                        {
                            $this->done = true;
                        }
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['MissingOverrideAttribute', 'UndefinedThisPropertyAssignment'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $ensure_override,
            ],
            'declareThePropertyAfterTheTrailingCommentOfTheMemberBeforeIt' => [
                'input' => '<?php
                    class Test {
                        const LIMIT = 10; // the limit

                        function fun1(): void {
                            $this->value = 1;
                        }
                    }',
                'output' => '<?php
                    class Test {
                        const LIMIT = 10; // the limit

                        public $value;

                        function fun1(): void {
                            $this->value = 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'declareThePropertyAfterTheCommentOnTheLineOfTheBrace' => [
                'input' => '<?php
                    class Test { // a comment
                        function fun1(): void {
                            $this->value = 1;
                        }
                    }',
                'output' => '<?php
                    class Test { // a comment
                        public $value;

                        function fun1(): void {
                            $this->value = 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'declareThePropertyOfAClassWrittenOnOneLine' => [
                'input' => '<?php
                    final class Test { const A = 1; function fun1(): void { $this->value = 1; } }',
                'output' => '<?php
                    final class Test { const A = 1; public $value; function fun1(): void { $this->value = 1; } }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'onlyDeclareThePropertiesOfTheIssuesToFix' => [
                'input' => '<?php
                    class Test {
                        function fun1(): int {
                            $this->written = 1;
                            return $this->read;
                        }
                    }',
                'output' => '<?php
                    class Test {
                        public $written;

                        function fun1(): int {
                            $this->written = 1;
                            return $this->read;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareThePropertyOfATrait' => [
                'input' => '<?php
                    trait T {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }

                    final class A {
                        use T;

                        public function get(): int {
                            return 1;
                        }
                    }',
                'output' => '<?php
                    trait T {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }

                    final class A {
                        use T;

                        public function get(): int {
                            return 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareThePropertyOfATraitConstructorOfAClassWithAnUninitializedProperty' => [
                'input' => '<?php
                    trait Setup
                    {
                        public function __construct()
                        {
                            $this->title = "a";
                        }
                    }

                    final class Child
                    {
                        use Setup;

                        public int $size;
                    }',
                'output' => '<?php
                    trait Setup
                    {
                        public function __construct()
                        {
                            $this->title = "a";
                        }
                    }

                    final class Child
                    {
                        use Setup;

                        public int $size;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareThePropertyReadByAClosureOfTheConstructorOfANestedTrait' => [
                'input' => '<?php
                    trait Inner
                    {
                        public function __construct()
                        {
                            (fn() => $this->title)();
                        }
                    }

                    trait Outer { use Inner; }

                    final class Child
                    {
                        use Outer;

                        public int $size;
                    }',
                'output' => '<?php
                    trait Inner
                    {
                        public function __construct()
                        {
                            (fn() => $this->title)();
                        }
                    }

                    trait Outer { use Inner; }

                    final class Child
                    {
                        use Outer;

                        public int $size;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'dontDeclareThePropertyOfAReadonlyClass' => [
                'input' => '<?php
                    final readonly class A {
                        public function __construct() {
                            $this->value = 1;
                        }
                    }',
                'output' => '<?php
                    final readonly class A {
                        public function __construct() {
                            $this->value = 1;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyTheClassOrItsParentDeclaresStatic' => [
                'input' => '<?php
                    class P {
                        protected static int $inherited = 0;
                    }

                    final class Test extends P {
                        public static int $own = 0;

                        public function set(): void {
                            $this->own = 1;
                            $this->inherited = 2;
                        }
                    }',
                'output' => '<?php
                    class P {
                        protected static int $inherited = 0;
                    }

                    final class Test extends P {
                        public static int $own = 0;

                        public function set(): void {
                            $this->own = 1;
                            $this->inherited = 2;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyASubclassDeclares' => [
                'input' => '<?php
                    abstract class Base {
                        public function reset(): void {
                            $this->value = 0;
                        }
                    }

                    final class Counter extends Base {
                        protected int $value = 1;
                    }',
                'output' => '<?php
                    abstract class Base {
                        public function reset(): void {
                            $this->value = 0;
                        }
                    }

                    final class Counter extends Base {
                        protected int $value = 1;
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyASubclassGetsFromATrait' => [
                'input' => '<?php
                    trait HasValue { protected int $value = 1; }

                    abstract class Base
                    {
                        public function reset(): void { $this->value = 0; }
                    }

                    final class Counter extends Base { use HasValue; }',
                'output' => '<?php
                    trait HasValue { protected int $value = 1; }

                    abstract class Base
                    {
                        public function reset(): void { $this->value = 0; }
                    }

                    final class Counter extends Base { use HasValue; }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyOfAClassThatAllowsDynamicProperties' => [
                'input' => '<?php
                    #[\AllowDynamicProperties]
                    final class Node
                    {
                        public function mark(): void { $this->marked = true; }
                    }',
                'output' => '<?php
                    #[\AllowDynamicProperties]
                    final class Node
                    {
                        public function mark(): void { $this->marked = true; }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyOfAClassWithOnlyAMagicGetter' => [
                'input' => '<?php
                    final class Lazy
                    {
                        public function __get(string $name): mixed
                        {
                            return $name === "config" ? $this->config = ["a" => 1] : null;
                        }
                    }',
                'output' => '<?php
                    final class Lazy
                    {
                        public function __get(string $name): mixed
                        {
                            return $name === "config" ? $this->config = ["a" => 1] : null;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyOfAClassWithOnlyAMagicSetter' => [
                'input' => '<?php
                    final class Store
                    {
                        public function __set(string $name, mixed $value): void {}

                        public function get(): mixed
                        {
                            return $this->config;
                        }
                    }',
                'output' => '<?php
                    final class Store
                    {
                        public function __set(string $name, mixed $value): void {}

                        public function get(): mixed
                        {
                            return $this->config;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyOfAClassWhoseSubclassHasAMagicGetter' => [
                'input' => '<?php
                    abstract class Base
                    {
                        public function read(): mixed
                        {
                            return $this->config;
                        }
                    }

                    final class Child extends Base
                    {
                        public function __get(string $name): mixed
                        {
                            return $name;
                        }
                    }',
                'output' => '<?php
                    abstract class Base
                    {
                        public function read(): mixed
                        {
                            return $this->config;
                        }
                    }

                    final class Child extends Base
                    {
                        public function __get(string $name): mixed
                        {
                            return $name;
                        }
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyFetch'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyOfAClassWhoseSubclassHasAMagicSetter' => [
                'input' => '<?php
                    abstract class Base
                    {
                        public function write(): void
                        {
                            $this->value = 1;
                        }
                    }

                    final class Child extends Base
                    {
                        public function __set(string $name, mixed $value): void {}
                    }',
                'output' => '<?php
                    abstract class Base
                    {
                        public function write(): void
                        {
                            $this->value = 1;
                        }
                    }

                    final class Child extends Base
                    {
                        public function __set(string $name, mixed $value): void {}
                    }',
                'php_version' => '8.2',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyTheDocblockOfTheClassDeclares' => [
                'input' => '<?php
                    /** @property-read int $value */
                    final class A {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }',
                'output' => '<?php
                    /** @property-read int $value */
                    final class A {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
            ],
            'dontDeclareAPropertyWhoseIssueIsSuppressedByTheConfig' => [
                'input' => '<?php
                    final class A {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }',
                'output' => '<?php
                    final class A {
                        public function set(): void {
                            $this->value = 1;
                        }
                    }',
                'php_version' => '8.1',
                'issues_to_fix' => ['UndefinedThisPropertyAssignment'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $suppress,
            ],
        ];
    }
}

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

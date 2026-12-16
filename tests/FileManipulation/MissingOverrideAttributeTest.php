<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

final class MissingOverrideAttributeTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        $ensure = static function (TestConfig $config): void {
            $config->ensure_override_attribute = true;
        };
        $suppress = static function (TestConfig $config): void {
            $config->ensure_override_attribute = true;
            $config->setAdvancedErrorLevel('MissingOverrideAttribute', [
                ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
            ]);
        };

        return [
            'addOverrideAttributeToMethod' => [
                'input' => '<?php
                    class A {
                        public function foo(): void {}
                    }

                    final class B extends A {
                        public function foo(): void {}
                    }',
                'output' => '<?php
                    class A {
                        public function foo(): void {}
                    }

                    final class B extends A {
                        #[\Override]
                        public function foo(): void {}
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $ensure,
            ],
            'dontAddOverrideAttributeToMethodSuppressedByTheConfig' => [
                'input' => '<?php
                    class A {
                        public function foo(): void {}
                    }

                    final class B extends A {
                        public function foo(): void {}
                    }',
                'output' => '<?php
                    class A {
                        public function foo(): void {}
                    }

                    final class B extends A {
                        public function foo(): void {}
                    }',
                'php_version' => '8.3',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $suppress,
            ],
            'addOverrideAttributeToProperty' => [
                'input' => '<?php
                    class A {
                        public int $foo = 0;
                    }

                    final class B extends A {
                        public int $foo = 1;
                    }',
                'output' => '<?php
                    class A {
                        public int $foo = 0;
                    }

                    final class B extends A {
                        #[\Override]
                        public int $foo = 1;
                    }',
                'php_version' => '8.5',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $ensure,
            ],
            'dontAddOverrideAttributeToPropertySuppressedByTheConfig' => [
                'input' => '<?php
                    class A {
                        public int $foo = 0;
                    }

                    final class B extends A {
                        public int $foo = 1;
                    }',
                'output' => '<?php
                    class A {
                        public int $foo = 0;
                    }

                    final class B extends A {
                        public int $foo = 1;
                    }',
                'php_version' => '8.5',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $suppress,
            ],
            'addOverrideAttributeToEnumCase' => [
                'input' => '<?php
                    interface HasA {
                        public const int A = 1;
                    }

                    enum E: int implements HasA {
                        case A = 1;
                    }',
                'output' => '<?php
                    interface HasA {
                        public const int A = 1;
                    }

                    enum E: int implements HasA {
                        #[\Override]
                        case A = 1;
                    }',
                'php_version' => '8.6',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $ensure,
            ],
            'dontAddOverrideAttributeToEnumCaseSuppressedByTheConfig' => [
                'input' => '<?php
                    interface HasA {
                        public const int A = 1;
                    }

                    enum E: int implements HasA {
                        case A = 1;
                    }',
                'output' => '<?php
                    interface HasA {
                        public const int A = 1;
                    }

                    enum E: int implements HasA {
                        case A = 1;
                    }',
                'php_version' => '8.6',
                'issues_to_fix' => ['MissingOverrideAttribute'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => $suppress,
            ],
        ];
    }
}

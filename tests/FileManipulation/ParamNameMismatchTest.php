<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use Override;
use Psalm\Tests\TestConfig;

use function str_replace;

/**
 * @psalm-immutable
 */
final class ParamNameMismatchTest extends FileManipulationTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): array
    {
        return [
            'fixMismatchingParamName74' => [
                'input' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str = $string;
                            $string = $string === "hello" ? "foo" : "bar";
                            echo $string;
                            echo $str;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $str, bool $b = false) : void {
                            $str_new = $str;
                            $str = $str === "hello" ? "foo" : "bar";
                            echo $str;
                            echo $str_new;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameInADocblockWithAMalformedParam' => [
                'input' => str_replace("\n", "\r\n", '<?php
                    class A {
                        public function foo(string &$str): void {}
                    }

                    class B extends A {
                        /**
                         * @param int> $a
                         * @param string &$string the $string, not $strings
                         */
                        public function foo(string &$string): void {}
                    }'),
                'output' => str_replace("\n", "\r\n", '<?php
                    class A {
                        public function foo(string &$str): void {}
                    }

                    class B extends A {
                        /**
                         * @param int> $a
                         * @param string &$str the $str, not $strings
                         */
                        public function foo(string &$str): void {}
                    }'),
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'dontFixMismatchingParamNameSuppressedByTheConfig' => [
                'input' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str = $string;
                            $string = $string === "hello" ? "foo" : "bar";
                            echo $string;
                            echo $str;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str = $string;
                            $string = $string === "hello" ? "foo" : "bar";
                            echo $string;
                            echo $str;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
                'allow_backwards_incompatible_changes' => true,
                'other_files' => [],
                'configure' => static function (TestConfig $config): void {
                    $config->setAdvancedErrorLevel('ParamNameMismatch', [
                        ['type' => TestConfig::REPORT_SUPPRESS, 'directory' => [['name' => 'src']]],
                    ]);
                },
            ],
            'fixIfNewNameAlreadyExists74' => [
                'input' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str_new = $string;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $str, bool $b = false) : void {
                            $str_new = $str;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'noFixIfNewNameAndOldNameAlreadyExists74' => [
                'input' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str = $string;
                            $str_new = $string;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        public function foo(string $string, bool $b = false) : void {
                            $str = $string;
                            $str_new = $string;
                        }
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameWithDocblockType74' => [
                'input' => '<?php
                    class A {
                        /**
                         * @param string $str
                         */
                        public function foo($str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $string
                         */
                        public function foo($string, bool $b = false) : void {}
                    }',
                'output' => '<?php
                    class A {
                        /**
                         * @param string $str
                         */
                        public function foo($str, bool $b = false) : void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $str
                         */
                        public function foo($str, bool $b = false) : void {}
                    }',
                'php_version' => '7.1',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
        ];
    }
}

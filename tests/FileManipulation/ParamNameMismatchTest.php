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
            'fixTwoMismatchingParamNamesInADocblock' => [
                'input' => '<?php
                    class A {
                        public function foo(string $str, int $i): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $string the text
                         * @param int $int the number
                         */
                        public function foo(string $string, int $int): void {}
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $str, int $i): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $str the text
                         * @param int $i the number
                         */
                        public function foo(string $str, int $i): void {}
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameInTheDocblocksOfTheMethod' => [
                'input' => '<?php
                    class A {
                        public function foo(mixed $value, int $i): void {}
                    }

                    class AChild extends A {
                        public static int $v = 1;

                        /**
                         * Two  spaces, {@see AChild::$v}:
                         *  * $v is a string, not $vv
                         *
                         *     indented($v);
                         *
                         * @psalm-assert string $v
                         * @param  mixed   $v    aligned
                         */
                        public function foo(mixed $v, int $i): void {
                            if (!is_string($v)) {
                                throw new Exception();
                            }

                            /** @var non-empty-string $v */
                            echo $v;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(mixed $value, int $i): void {}
                    }

                    class AChild extends A {
                        public static int $v = 1;

                        /**
                         * Two  spaces, {@see AChild::$v}:
                         *  * $value is a string, not $vv
                         *
                         *     indented($value);
                         *
                         * @psalm-assert string $value
                         * @param  mixed   $value    aligned
                         */
                        public function foo(mixed $value, int $i): void {
                            if (!is_string($value)) {
                                throw new Exception();
                            }

                            /** @var non-empty-string $value */
                            echo $value;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameTheDocblockAlreadyHas' => [
                'input' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $a copied from the parent
                         * @param int $b
                         */
                        public function foo(string $text, int $b): void {
                            echo $text;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $a copied from the parent
                         * @param int $b
                         */
                        public function foo(string $a, int $b): void {
                            echo $a;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameOfAPropertyDocblock' => [
                'input' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        public function foo(string $text, int $b): void {
                            new class {
                                /** @var int $text the property */
                                public int $text = 1;
                            };
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        public function foo(string $a, int $b): void {
                            new class {
                                /** @var int $text the property */
                                public int $text = 1;
                            };
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixSwappedParamNames' => [
                'input' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $b
                         * @param int $a
                         */
                        public function foo(string $b, int $a): void {
                            echo $b;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $a, int $b): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $b_new
                         * @param int $b
                         */
                        public function foo(string $b_new, int $b): void {
                            echo $b_new;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
            'fixMismatchingParamNameTakenByTheNextOne' => [
                'input' => '<?php
                    class A {
                        public function foo(string $first, int $second): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $second
                         * @param int $third
                         */
                        public function foo(string $second, int $third): void {
                            echo $second . $third;
                        }
                    }',
                'output' => '<?php
                    class A {
                        public function foo(string $first, int $second): void {}
                    }

                    class AChild extends A {
                        /**
                         * @param string $second_new
                         * @param int $second
                         */
                        public function foo(string $second_new, int $second): void {
                            echo $second_new . $second;
                        }
                    }',
                'php_version' => '8.0',
                'issues_to_fix' => ['ParamNameMismatch'],
                'safe_types' => true,
            ],
        ];
    }
}

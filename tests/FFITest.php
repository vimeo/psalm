<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use const DIRECTORY_SEPARATOR;

/**
 * tests for the handling of code using the PHP FFI extension
 *
 * https://www.php.net/manual/en/book.ffi.php
 */
final class FFITest extends TestCase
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
            'cdataPropertiesAreReadAndWritten' => [
                'code' => '<?php
                    function getCData(): FFI\CData {
                        return new FFI\CData;
                    }

                    $scalar = getCData();
                    $scalar->cdata = 5;
                    $struct = getCData();
                    $struct->field = $scalar;

                    $value = getCData()->cdata;',
                'assertions' => [
                    '$value===' => 'FFI\CData|null|scalar',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'cdataOfAFunctionPointerIsCalled' => [
                'code' => '<?php
                    function call(FFI $ffi, FFI\CData $pointer): mixed {
                        $function = $ffi->cast("int (*)(int)", $pointer);
                        if ($function === null) {
                            return null;
                        }
                        array_map($function, [1, 2]);

                        return $function(2);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'cdataMayBeCallableOrNot' => [
                'code' => '<?php
                    function call(FFI\CData $pointer): mixed {
                        if (is_callable($pointer)) {
                            return $pointer();
                        }

                        return FFI::isNull($pointer);
                    }

                    function release(Closure|FFI\CData $handler): mixed {
                        if (!is_callable($handler)) {
                            return FFI::isNull($handler);
                        }

                        return $handler();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memcmpAcceptsValuesAndVariables' => [
                'code' => '<?php
                    function getCData(): FFI\CData {
                        return new FFI\CData;
                    }

                    function cmp(): int {
                        $var = new FFI\CData;

                        return FFI::memcmp(getCData(), $var, 0) + FFI::memcmp($var, "abc", 3);
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'memcmpAcceptsReferencedExpressionsAndValues' => [
                'code' => '<?php
                    final class Holder {
                        public \\FFI\\CData $data;
                        public static \\FFI\\CData $shared;

                        /** @param array<int, \\FFI\\CData> $list */
                        public function cmp(array $list): int {
                            return FFI::memcmp($this->data, self::$shared, 1)
                                + FFI::memcmp($list[0], $list[1], 1)
                                + FFI::memcmp(new FFI\\CData, "abc", 3);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '7.4',
            ],
            'memcmpAcceptsNamedArgumentsInAnyOrder' => [
                'code' => '<?php
                    function getCData(): FFI\\CData {
                        return new FFI\\CData;
                    }

                    function cmp(): int {
                        $var = new FFI\\CData;

                        return FFI::memcmp(size: 1, ptr2: $var, ptr1: getCData())
                            + FFI::memcmp(ptr2: "abc", ptr1: $var, size: 3);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memcmpKeepsTheTypeOfItsVariableArguments' => [
                'code' => '<?php
                    $ptr = new FFI\\CData;
                    $name = "abc";

                    $result = FFI::memcmp($ptr, $name, 3);
                ',
                'assertions' => [
                    '$ptr===' => 'FFI\\CData',
                    '$name===' => "'abc'",
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'castAcceptsATypeStringAndANestedCall' => [
                'code' => '<?php
                    function ffi(\\FFI\\CData $data): ?\\FFI\\CData {
                        $ffi = \\FFI::cdef("size_t zend_get_page_size(void);");

                        return $ffi->cast("uintptr_t", $ffi->cast("char*", $data));
                    }
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'castAcceptsValuesAndReferencedExpressions' => [
                'code' => '<?php
                    final class Holder {
                        public \\FFI\\CData $data;
                        public static \\FFI\\CData $shared;

                        /** @param array<int, \\FFI\\CData> $list */
                        public function cast(FFI $ffi, \\FFI\\CType $type, array $list): void {
                            $ffi->cast($type, $this->data);
                            $ffi->cast($type, self::$shared);
                            $ffi->cast("int", $list[0]);
                            $ffi->cast("int", 5);
                            $ffi->cast("int", null);
                            $ffi->cast("char*", new FFI\\CData);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingConstructor'],
                'php_version' => '7.4',
            ],
            'castAcceptsNamedArgumentsInAnyOrder' => [
                'code' => '<?php
                    function cast(FFI $ffi, \\FFI\\CData $data): void {
                        $ffi->cast(ptr: $data, type: "char*");
                        $ffi->cast(ptr: $ffi->new("int"), type: "char*");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'castCalledStaticallyKeepsTheTypeOfItsVariableArgument' => [
                'code' => '<?php
                    $number = 3;

                    $value = FFI::cast("int", 5);
                    $result = FFI::cast("long", $number);
                ',
                'assertions' => [
                    '$number===' => '3',
                ],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '7.4',
            ],
            'castKeepsTheTypeOfItsVariableArgument' => [
                'code' => '<?php
                    $ffi = FFI::cdef();
                    $ptr = $ffi->new("int");
                    $number = 5;

                    $result = $ffi->cast("char*", $ptr);
                    $other = $ffi->cast("long", $number);
                ',
                'assertions' => [
                    '$ptr===' => 'FFI\\CData',
                    '$number===' => '5',
                    '$result===' => 'FFI\\CData|null',
                ],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            // Examples are from https://www.php.net/manual/en/ffi.examples-basic.php
            // Some of them needed tweaks, e.g. due to unsafe use of var_dump().
            'Example #1 Calling a function from shared library' => [
                'code' => '<?php
                    $ffi = FFI::cdef(
                        "int printf(const char *format, ...);", // this is a regular C declaration
                        "libc.so.6"
                    );
                    $ffi->printf("Hello %s!\n", "world");
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'Example #3 Accessing existing C variables' => [
                'code' => '<?php
                    $ffi = FFI::cdef(
                        "int errno;", // this is a regular C declaration
                        "libc.so.6"
                    );
                    $errno = $ffi->errno;
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'Example #5 Working with C arrays' => [
                'code' => '<?php
                    // create C data structure
                    $a = FFI::new("long[1024]");
                    // work with it like with a regular PHP array
                    $size = count($a);
                    for ($i = 0; $i < $size; $i++) {
                        $a[$i] = $i;
                    }
                    $sum = 0;
                    /** @psalm-suppress MixedAssignment */
                    foreach ($a as $n) {
                        /** @psalm-suppress MixedOperand */
                        $sum += $n;
                    }
                ',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '7.4',
            ],
            'Example #6 Working with C enums' => [
                'code' => '<?php
                    $a = FFI::cdef(
                       "typedef enum _zend_ffi_symbol_kind {
                            ZEND_FFI_SYM_TYPE,
                            ZEND_FFI_SYM_CONST = 2,
                            ZEND_FFI_SYM_VAR,
                            ZEND_FFI_SYM_FUNC
                        } zend_ffi_symbol_kind;"
                    );
                    $type = $a->ZEND_FFI_SYM_TYPE;
                    $const = $a->ZEND_FFI_SYM_CONST;
                    $var = $a->ZEND_FFI_SYM_VAR;
                ',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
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
            'echoOfAnUntypedFfiVariableIsPossiblyInvalid' => [
                'code' => '<?php
                    $ffi = FFI::cdef(
                        "int errno;",
                        "libc.so.6"
                    );
                    echo $ffi->errno;
                ',
                'error_message' => 'PossiblyInvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'memcmpRejectsAnIntVariable' => [
                'code' => '<?php
                    function cmp(int $number): int {
                        return FFI::memcmp($number, "abc", 3);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'memcmpRejectsAnIntValue' => [
                'code' => '<?php
                    function number(): int {
                        return 1;
                    }

                    function cmp(): int {
                        return FFI::memcmp(number(), "abc", 3);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'castRejectsAnArrayVariable' => [
                'code' => '<?php
                    /** @param list<int> $list */
                    function cast(FFI $ffi, array $list): ?FFI\CData {
                        return $ffi->cast("int", $list);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'castRejectsAStringPointer' => [
                'code' => '<?php
                    function cast(FFI $ffi, string $data): ?FFI\CData {
                        return $ffi->cast("int", $data);
                    }
                ',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
            'castRejectsAPossiblyStringPointer' => [
                'code' => '<?php
                    function cast(FFI $ffi, FFI\CData|string $data): ?FFI\CData {
                        return $ffi->cast("int", $data);
                    }
                ',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'castRejectsAnIntType' => [
                'code' => '<?php
                    function cast(FFI $ffi, FFI\CData $data): ?FFI\CData {
                        return $ffi->cast(1, $data);
                    }
                ',
                'error_message' => 'InvalidScalarArgument',
                'error_levels' => [],
                'php_version' => '7.4',
            ],
        ];
    }
}
